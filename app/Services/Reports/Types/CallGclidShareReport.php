<?php

namespace App\Services\Reports\Types;

use App\Models\BinotelAccount;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Conversions\CallTrackingClient;
use App\Services\Conversions\CallTrackingMatcher;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Частка дзвінків з рекламним ідентифікатором (ціль власника 15.12.2026: передавати в Google більший відсоток
 * конверсій з дзвінків). Головний показник: унікальні абоненти Binotel з gclid ÷ усі унікальні абоненти Binotel.
 * Методика й база: «Google ads - БАЛКОНИ ТА ВІКНА/CALL-TRACKING-GOAL.md». Лише читання (Binotel API, ERM).
 */
class CallGclidShareReport implements ReportType
{
    private const TZ = 'Europe/Kyiv';

    private const BASE_URL = 'https://api.binotel.com/api/4.0';

    public function __construct(private CallTrackingClient $callTracking) {}

    public function label(): string
    {
        return 'Дзвінки з рекламним ідентифікатором (gclid)';
    }

    public function optionFields(): array
    {
        return [
            TextInput::make('options.base_gclid')->label('База: % абонентів з gclid (15.11–14.12.2026)')->numeric()->default(32),
            DatePicker::make('options.change_date')->label('День змін (з нього рахується «З дня змін»)'),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        $now = $now->setTimezone(self::TZ);
        $today = $now->startOfDay();
        $changeRaw = $report->option('change_date');
        $change = $changeRaw ? CarbonImmutable::parse((string) $changeRaw, self::TZ)->startOfDay() : null;
        $from = $change && $change->lt($today) ? $change : $today;
        $from = $from->max($today->subDays((int) config('telegram.reports_max_days', 90)));

        $incoming = $this->incoming($from, $now);
        $ct = $this->callTracking->calls($from, $now);

        // Тестові візити (utm_source=test) не рахуються ні в базі, ні в gclid.
        $test = [];
        $gclid = [];
        foreach ($ct as $c) {
            if (strtolower((string) ($c['utm_source'] ?? '')) === 'test') {
                $test[$c['phone']] = true;
            } elseif (! empty($c['gclid'])) {
                $gclid[$c['phone']][] = (int) $c['ts'];
            }
        }

        $count = function (CarbonImmutable $since) use ($incoming, $gclid, $test): array {
            $all = [];
            $with = 0;
            foreach ($incoming as $phone => $times) {
                if (! isset($test[$phone]) && max($times) >= $since->timestamp) {
                    $all[$phone] = true;
                }
            }
            foreach ($gclid as $phone => $times) {
                if (! isset($test[$phone]) && max($times) >= $since->timestamp) {
                    $with++;
                    $all[$phone] = true;
                }
            }

            return [count($all), $with];
        };

        $base = (float) $report->option('base_gclid', 32);
        [$dayAll, $dayG] = $count($today);

        $lines = [
            '<b>Звіт: фіксація рекламних дзвінків — '.$today->format('d.m').'</b>',
            '• Дзвінків сьогодні (унікальні, Binotel): '.$dayAll,
            '• З них з реклами (gclid): '.$dayG.' = '.$this->pct($dayG, $dayAll, $base),
        ];

        if ($change && $change->lte($today)) {
            [$sAll, $sG] = $count($change->max($from));
            $lines[] = '• З дня змін (з '.$change->max($from)->format('d.m').'): '.$this->pct($sG, $sAll, $base);
        } else {
            $lines[] = $change
                ? '• З дня змін: рахуємо з '.$change->format('d.m').' (перший повний день після змін)'
                : '• З дня змін: зміни ще не внесено';
        }

        return ['text' => implode("\n", $lines), 'keyboard' => []];
    }

    private function pct(int $part, int $total, float $base): string
    {
        if ($total === 0) {
            return '— (база '.rtrim(rtrim(number_format($base, 1, '.', ''), '0'), '.').'%)';
        }
        $p = round($part / $total * 100);
        $d = (int) round($p - $base);

        return $p.'% (база '.rtrim(rtrim(number_format($base, 1, '.', ''), '0'), '.').'%, '.($d >= 0 ? '+' : '').$d.')';
    }

    /**
     * Вхідні дзвінки Binotel за період: phoneKey => [час дзвінків]. Запит по одному дню з паузою (ліміт 106), кеш як у BinotelCallLoadService.
     *
     * @return array<string, list<int>>
     */
    private function incoming(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $account = BinotelAccount::query()->where('is_active', true)->first() ?? BinotelAccount::query()->first();
        if (! $account) {
            throw new \RuntimeException('Binotel не підключено (Інтеграції → Binotel).');
        }

        $out = [];
        for ($d = $from; $d < $to; $d = $d->addDay()) {
            $start = $d->timestamp;
            $stop = min($d->addDay()->timestamp, $to->timestamp) - 1;
            $finished = $stop < now()->subHour()->timestamp;

            $calls = Cache::remember("binotel:gclidshare:in:{$start}:".($finished ? $stop : 'open'), $finished ? now()->addDay() : now()->addMinutes(5), function () use ($account, $start, $stop): array {
                for ($try = 0; $try < 3; $try++) {
                    $r = Http::timeout(40)->asJson()->post(self::BASE_URL.'/stats/incoming-calls-for-period.json', [
                        'companyID' => $account->company_id,
                        'key' => $account->api_key,
                        'secret' => $account->api_secret,
                        'startTime' => $start,
                        'stopTime' => $stop,
                    ]);
                    if ($r->successful() && $r->json('status') === 'success') {
                        sleep(1);

                        return array_values(array_map(fn ($c) => ['p' => $c['externalNumber'] ?? null, 't' => (int) ($c['startTime'] ?? 0)], $r->json('callDetails') ?? []));
                    }
                    sleep(4);
                }

                throw new \RuntimeException('Binotel incoming-calls-for-period: помилка '.($r->json('code') ?? $r->status()));
            });

            foreach ($calls as $c) {
                $key = CallTrackingMatcher::phoneKey($c['p']);
                if ($key !== null) {
                    $out[$key][] = $c['t'];
                }
            }
        }

        return $out;
    }
}
