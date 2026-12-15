<?php

namespace App\Services\Reports\Types;

use App\Models\BinotelAccount;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Conversions\CallTrackingClient;
use App\Services\Conversions\CallTrackingMatcher;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    /** Кваліфіковані дзвінки-ліди: усі статуси, крім цих (як у правилі відправки Google). */
    private const NOT_QUALIFIED = ['not_targeted', 'another_city', 'reklamatsiya', 'reklamatsiya_amtech', 'canceled', 'propushcheno', 'new'];

    public function __construct(private CallTrackingClient $callTracking) {}

    public function label(): string
    {
        return 'Дзвінки з рекламним ідентифікатором (gclid)';
    }

    public function optionFields(): array
    {
        return [
            TextInput::make('options.base_gclid')->label('База: % абонентів з gclid')->numeric()->default(32),
            TextInput::make('options.base_sent')->label('База: % кваліфікованих, переданих з gclid')->numeric()->default(29),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        $now = $now->setTimezone(self::TZ);
        $today = $now->startOfDay();
        $week = $today->subDays(6);

        $incoming = $this->incoming($week, $now);
        $ct = $this->callTracking->calls($week, $now);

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

        $count = function (CarbonImmutable $from) use ($incoming, $gclid, $test): array {
            $all = [];
            foreach ($incoming as $phone => $times) {
                if (! isset($test[$phone]) && max($times) >= $from->timestamp) {
                    $all[$phone] = true;
                }
            }
            $with = 0;
            foreach ($gclid as $phone => $times) {
                if (! isset($test[$phone]) && max($times) >= $from->timestamp) {
                    $with++;
                    $all[$phone] = true;
                }
            }

            return [count($all), $with];
        };

        [$dayAll, $dayG] = $count($today);
        [$weekAll, $weekG] = $count($week);

        // Кваліфіковані: 7 повних днів до вчора включно (статуси менеджери ставлять із запізненням).
        $qFrom = $today->subDays(7);
        $row = DB::table('leads as l')
            ->leftJoin('lead_marketing_data as m', 'm.lead_id', '=', 'l.id')
            ->where('l.source', 'call')
            ->where('l.created_at', '>=', $qFrom->toDateTimeString())
            ->where('l.created_at', '<', $today->toDateTimeString())
            ->whereNotIn('l.legacy_status', self::NOT_QUALIFIED)
            ->whereRaw("COALESCE(m.utm_source, '') <> 'test'")
            ->selectRaw("COUNT(DISTINCT l.id) AS q, COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM conversion_outbox o WHERE o.lead_id = l.id AND o.kind = 'qualified' AND o.status IN ('sent','confirmed') AND o.click_id_type = 'gclid') THEN l.id END) AS s")
            ->first();

        $baseG = (float) $report->option('base_gclid', 32);
        $baseS = (float) $report->option('base_sent', 29);

        $lines = [
            '<b>Дзвінки з реклами, '.$today->format('d.m').'</b> (до '.$now->format('H:i').' Київ)',
            '',
            '• Усього дзвінків сьогодні (унікальні, Binotel): '.$dayAll,
            '• З рекламним ідентифікатором (gclid) сьогодні: '.$dayG.' = '.$this->pct($dayG, $dayAll, $baseG),
            '• За 7 днів: '.$weekAll.' дзвінків, з gclid '.$weekG.' = '.$this->pct($weekG, $weekAll, $baseG),
            '• Кваліфіковані передані в Google з gclid, '.$qFrom->format('d.m').'–'.$today->subDay()->format('d.m').': '.(int) $row->s.' з '.(int) $row->q.' = '.$this->pct((int) $row->s, (int) $row->q, $baseS),
        ];

        return ['text' => implode("\n", $lines), 'keyboard' => []];
    }

    private function pct(int $part, int $total, float $base): string
    {
        if ($total === 0) {
            return '— (було '.rtrim(rtrim(number_format($base, 1, '.', ''), '0'), '.').'%)';
        }
        $p = round($part / $total * 100);
        $d = (int) round($p - $base);

        return $p.'% (було '.rtrim(rtrim(number_format($base, 1, '.', ''), '0'), '.').'%, '.($d >= 0 ? '+' : '').$d.')';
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
