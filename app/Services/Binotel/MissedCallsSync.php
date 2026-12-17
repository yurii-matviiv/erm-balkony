<?php

namespace App\Services\Binotel;

use App\Models\BinotelCall;
use App\Models\BinotelMissedNumber;
use App\Models\Lead;
use App\Models\Order;
use Carbon\CarbonImmutable;

/**
 * Сторінка «Не прийняті» (docs/modules/missed-calls.md). Лише читання з Binotel.
 *
 * 1) Усі вхідні й вихідні дзвінки періоду записуються в binotel_calls (SMS не беремо; зберігаємо ~62 дні).
 * 2) Для кожного номера, по якому були дзвінки, список «лишився без розмови» перераховується з binotel_calls:
 *    розмова = дзвінок ANSWER тривалістю не менше missed_calls.min_talk_seconds (60 с), будь-який напрямок;
 *    пропущений = вхідний без ANSWER після останньої розмови (або будь-коли, якщо розмов не було).
 *    Є хоч один пропущений після останньої розмови → номер у списку (один рядок на номер), немає → рядок прибирається.
 * Відповідальний менеджер: із останнього замовлення клієнта, інакше з останньої заявки, інакше порожньо (спільний).
 */
class MissedCallsSync
{
    private const KEEP_DAYS = 62;

    public function __construct(private MissedCallsService $calls) {}

    /** @return array{calls:int,numbers:int,listed:int} */
    public function run(CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$incoming, $outgoing] = $this->calls->rawCalls($from, $to);

        $rows = [];
        $keys = [];
        foreach (['in' => $incoming, 'out' => $outgoing] as $direction => $list) {
            foreach ($list as $id => $c) {
                $disposition = (string) ($c['disposition'] ?? '');
                $key = $this->calls->phoneKey((string) ($c['externalNumber'] ?? ''));
                if ($key === '' || str_starts_with($disposition, 'SMS')) {
                    continue; // не телефонний номер (SMS-відправник тощо)
                }
                $keys[$key] = true;
                $now = now();
                $rows[] = [
                    'binotel_call_id' => (string) ($c['callID'] ?? $id),
                    'direction' => $direction,
                    // Час за Києвом «як на годиннику» (застосунок працює в UTC): так бар дат (whereDate) ріже дні правильно.
                    'started_at' => CarbonImmutable::createFromTimestamp((int) $c['startTime'], 'Europe/Kyiv')->format('Y-m-d H:i:s'),
                    'phone' => '0'.$key,
                    'phone_key' => $key,
                    'disposition' => $disposition,
                    'wait_seconds' => (int) ($c['waitsec'] ?? 0),
                    'talk_seconds' => (int) ($c['billsec'] ?? 0),
                    'employee_name' => mb_substr((string) ($c['employeeData']['name'] ?? ''), 0, 250) ?: null,
                    'internal_number' => mb_substr((string) ($c['internalNumber'] ?? ''), 0, 250) ?: null,
                    'called_number' => mb_substr((string) ($c['pbxNumberData']['number'] ?? ''), 0, 60) ?: null,
                    'called_name' => mb_substr((string) ($c['pbxNumberData']['name'] ?? ''), 0, 250) ?: null,
                    'binotel_name' => mb_substr((string) ($c['customerData']['name'] ?? ''), 0, 250) ?: null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            BinotelCall::query()->upsert($chunk, ['binotel_call_id'], [
                'direction', 'started_at', 'phone', 'phone_key', 'disposition', 'wait_seconds', 'talk_seconds',
                'employee_name', 'internal_number', 'called_number', 'called_name', 'binotel_name', 'updated_at',
            ]);
        }

        $listed = 0;
        foreach (array_keys($keys) as $key) {
            $listed += $this->recompute((string) $key) ? 1 : 0;
        }

        $this->prune();
        MissedCallsCounter::refresh();

        return ['calls' => count($rows), 'numbers' => count($keys), 'listed' => $listed];
    }

    /** Перераховує рядок номера; true — номер у списку, false — рядок прибрано. */
    private function recompute(string $key): bool
    {
        $calls = BinotelCall::query()->where('phone_key', $key)->orderBy('started_at')->orderBy('id')->get();
        $minTalk = (int) config('missed_calls.min_talk_seconds', 60);

        $lastTalk = $calls->filter(fn (BinotelCall $c) => $c->disposition === 'ANSWER' && $c->talk_seconds >= $minTalk)->last();
        $misses = $calls->filter(fn (BinotelCall $c) => $c->direction === 'in'
            && $c->disposition !== 'ANSWER'
            && (! $lastTalk || $c->started_at > $lastTalk->started_at))->values();

        if ($misses->isEmpty()) {
            BinotelMissedNumber::query()->where('phone_key', $key)->delete();

            return false;
        }

        $firstMiss = $misses->first();
        $lastMiss = $misses->last();
        $last = $calls->last();
        $callbacks = $calls->filter(fn (BinotelCall $c) => $c->direction === 'out' && $c->started_at > $firstMiss->started_at)->count();

        $crm = $this->resolveCrm($key);

        BinotelMissedNumber::query()->updateOrCreate(['phone_key' => $key], [
            'phone' => '0'.$key,
            'binotel_name' => $calls->pluck('binotel_name')->filter()->last(),
            'called_number' => $lastMiss->called_number,
            'called_name' => $lastMiss->called_name,
            'last_missed_at' => $lastMiss->started_at->format('Y-m-d H:i:s'),
            'missed_count' => $misses->count(),
            'callbacks_count' => $callbacks,
            'last_event_at' => $last->started_at->format('Y-m-d H:i:s'),
            'last_event_direction' => $last->direction,
            'last_event_disposition' => $last->disposition,
            'last_event_talk_seconds' => $last->talk_seconds,
            'client_id' => $crm['client_id'],
            'lead_id' => $crm['lead_id'],
            'order_id' => $crm['order_id'],
            'manager_id' => $crm['manager_id'],
        ]);

        return true;
    }

    /** Старі дзвінки (та рядки списку) прибираються, щоб база не росла. */
    private function prune(): void
    {
        $border = CarbonImmutable::now('Europe/Kyiv')->subDays(self::KEEP_DAYS)->format('Y-m-d H:i:s');
        BinotelCall::query()->where('started_at', '<', $border)->delete();
        BinotelMissedNumber::query()->where('last_missed_at', '<', $border)->delete();
    }

    /** @return array{client_id:?int,lead_id:?int,order_id:?int,manager_id:?int} */
    private function resolveCrm(string $key): array
    {
        $client = $this->calls->clientByKey($key);
        $lead = $client ? Lead::where('client_id', $client->id)->orderByDesc('id')->first() : null;
        $order = $client ? Order::where('client_id', $client->id)->orderByDesc('id')->first() : null;

        return [
            'client_id' => $client?->id,
            'lead_id' => $lead?->id,
            'order_id' => $order?->id,
            'manager_id' => $order?->manager_id ?? $lead?->manager_id,
        ];
    }
}
