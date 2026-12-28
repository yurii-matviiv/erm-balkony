<?php

namespace App\Services\Monobank;

use App\Models\MonobankAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Один крок завантаження для одного ФОПа: (за потреби) рахунки із залишками і ОДИН запит виписки.
 * Перше завантаження — 31 доба назад, далі лише нове (з запасом 3 доби на операції «в обробці»).
 */
class MonobankSync
{
    private const MAX_PERIOD = 2682000;   // 31 доба + 1 година, межа банку
    private const PAGE = 500;
    private const OVERLAP_DAYS = 3;
    private const INFO_MINUTES = 15;
    private const PAUSE_SECONDS = 61;
    private const UAH = 980;

    public function __construct(private readonly MonobankApiService $api) {}

    /** @return bool чи були запити до банку (false — ще не минула пауза) */
    public function sync(MonobankAccount $account): bool
    {
        if (! $account->hasToken() || ! $account->is_active) {
            return false;
        }

        try {
            $called = false;

            if (! $account->info_synced_at || $account->bank_accounts === null || $account->info_synced_at->lte(now()->subMinutes(self::INFO_MINUTES))) {
                $this->refreshAccounts($account);
                $called = true;
            }

            if (! $account->requested_at || $account->requested_at->lte(now()->subSeconds(self::PAUSE_SECONDS))) {
                $this->loadStatement($account);
                $called = true;
            }

            if ($called) {
                $account->forceFill(['last_error' => null])->save();
            }

            return $called;
        } catch (MonobankException $e) {
            Log::warning('Monobank sync failed', ['account' => $account->display_name, 'error' => $e->getMessage()]);
            $account->forceFill(['last_error' => $e->getMessage()])->save();

            return true;
        }
    }

    private function refreshAccounts(MonobankAccount $account): void
    {
        $info = $this->api->clientInfo($account->token);
        $known = collect($account->accounts)->keyBy('id');

        $accounts = collect($info['accounts'] ?? [])
            ->filter(fn (array $a): bool => ($a['type'] ?? '') === 'fop' && ($a['currencyCode'] ?? 0) === self::UAH)
            ->map(fn (array $a): array => array_merge($known->get($a['id'], []), [
                'id' => $a['id'],
                'iban' => $a['iban'] ?? null,
                'balance' => (int) ($a['balance'] ?? 0),
            ]))
            ->values()
            ->all();

        // Чий це ключ — зберігаємо навіть тоді, коли рахунку ФОП серед рахунків немає.
        $account->forceFill([
            'client_name' => $info['name'] ?? null,
            'bank_accounts' => array_map(fn (array $a): array => [
                'type' => (string) ($a['type'] ?? ''),
                'currency' => (int) ($a['currencyCode'] ?? 0),
                'iban' => $a['iban'] ?? null,
            ], $info['accounts'] ?? []),
            'accounts' => $accounts,
        ])->save();

        if ($accounts === []) {
            throw new MonobankException('За цим ключем немає гривневого рахунку ФОП.');
        }

        $account->forceFill(['info_synced_at' => now()])->save();
    }

    private function loadStatement(MonobankAccount $account): void
    {
        $accounts = $account->accounts ?? [];

        if ($accounts === []) {
            return;
        }

        // Рахунок, який оновлювався найдавніше.
        $i = collect($accounts)->sortBy(fn (array $a): int => $a['requested'] ?? 0)->keys()->first();
        $state = $accounts[$i];
        $now = now()->getTimestamp();

        $to = $state['page_to'] ?? $now;
        $from = $state['page_from']
            ?? (isset($state['until']) ? CarbonImmutable::createFromTimestamp($state['until'])->subDays(self::OVERLAP_DAYS)->getTimestamp() : $to - self::MAX_PERIOD);
        $from = max($from, $to - self::MAX_PERIOD);
        $target = $state['target'] ?? $to;

        $account->forceFill(['requested_at' => now()])->save();

        $items = $this->api->statement($account->token, $state['id'], $from, $to);

        foreach ($items as $item) {
            $account->transactions()->updateOrCreate(['external_id' => $item['id']], [
                'occurred_at' => CarbonImmutable::createFromTimestampUTC($item['time']),
                'amount' => (int) $item['amount'],
                'balance' => $item['balance'] ?? null,
                'iban' => $state['iban'],
                'description' => $item['description'] ?? null,
                'comment' => $item['comment'] ?? null,
                'counter_name' => $item['counterName'] ?? null,
                'counter_iban' => $item['counterIban'] ?? null,
                'hold' => (bool) ($item['hold'] ?? false),
            ]);
        }

        // 500 операцій — банк віддав не все: наступним кроком дочитуємо старіші.
        $oldest = $items === [] ? null : min(array_column($items, 'time'));

        if (count($items) >= self::PAGE && $oldest < $to) {
            $state = array_merge($state, ['page_from' => $from, 'page_to' => $oldest, 'target' => $target]);
        } else {
            unset($state['page_from'], $state['page_to'], $state['target']);
            $state['until'] = $target;
        }

        $state['requested'] = $now;
        $accounts[$i] = $state;

        $account->forceFill(['accounts' => $accounts, 'synced_at' => now()])->save();
    }
}
