<?php

namespace App\Services\MorningGreeting;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * Прогноз для Києва з безкоштовного MET Norway Locationforecast 2.0 (compact), без ключа
 * (рішення власника 18.12.2026: AI-підключення не вміє шукати в інтернеті, погоду дає PHP, AI лише пише текст).
 * Умови MET Norway: у запиті обов'язковий User-Agent із назвою застосунку й контактом; у тексті для людей
 * вказується джерело (звіт додає «Погода: MET Norway»). Один запит на день.
 */
class WeatherForecast
{
    private const URL = 'https://api.met.no/weatherapi/locationforecast/2.0/compact';

    private const LAT = 50.4501;

    private const LON = 30.5234;

    private const TZ = 'Europe/Kyiv';

    /**
     * @return array{midday_c: int, day_max_c: int, precip: array{type: string, from: string, to: string, mm: float}|null}|null
     *                                                                                                                         null: прогноз не отримано
     */
    public function forDay(CarbonImmutable $day): ?array
    {
        $response = Http::withHeaders(['User-Agent' => 'ERM-BalkonyVikna/1.0 (i-bot@balkony-vikna.kyiv.ua)'])
            ->timeout(8)
            ->get(self::URL, ['lat' => self::LAT, 'lon' => self::LON]);

        if (! $response->successful()) {
            return null;
        }

        $date = $day->setTimezone(self::TZ)->format('Y-m-d');
        $midday = $dayTemps = $precipHours = [];

        foreach ((array) $response->json('properties.timeseries') as $point) {
            $local = CarbonImmutable::parse($point['time'])->setTimezone(self::TZ);
            if ($local->format('Y-m-d') !== $date) {
                continue;
            }

            $hour = $local->hour;
            $temp = $point['data']['instant']['details']['air_temperature'] ?? null;
            if ($temp !== null && $hour >= 9 && $hour <= 18) {
                $dayTemps[] = (float) $temp;
            }
            if ($temp !== null && $hour >= 12 && $hour <= 15) {
                $midday[] = (float) $temp;
            }

            $mm = $point['data']['next_1_hours']['details']['precipitation_amount'] ?? null;
            if ($mm !== null && $hour >= 9 && $hour <= 18 && (float) $mm >= 0.2) {
                $precipHours[] = ['hour' => $hour, 'mm' => (float) $mm, 'symbol' => (string) ($point['data']['next_1_hours']['summary']['symbol_code'] ?? '')];
            }
        }

        if ($midday === [] || $dayTemps === []) {
            return null;
        }

        $precip = null;
        if ($precipHours !== []) {
            $symbols = implode(' ', array_column($precipHours, 'symbol'));
            $type = match (true) {
                str_contains($symbols, 'sleet') || (str_contains($symbols, 'snow') && str_contains($symbols, 'rain')) => 'дощ зі снігом',
                str_contains($symbols, 'snow') => 'сніг',
                default => 'дощ',
            };
            $precip = [
                'type' => $type,
                'from' => sprintf('%02d:00', min(array_column($precipHours, 'hour'))),
                'to' => sprintf('%02d:00', max(array_column($precipHours, 'hour')) + 1),
                'mm' => round(array_sum(array_column($precipHours, 'mm')), 1),
            ];
        }

        return [
            'midday_c' => (int) round(array_sum($midday) / count($midday)),
            'day_max_c' => (int) round(max($dayTemps)),
            'precip' => $precip,
        ];
    }
}
