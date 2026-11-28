<?php

namespace App\Services\Conversions;

use Carbon\CarbonInterface;

/**
 * Pure matching logic between a lead and Binotel call-tracking calls
 * (no database, no HTTP — unit-tested).
 *
 * A call is the visitor's phone call on a tracking number. Binotel stores the
 * website session behind it (full URL with gclid, UTM). A lead is matched to a
 * call by the client's phone (last 9 digits) and time: the call happened shortly
 * BEFORE the manager created the lead, or a little after (lead created late).
 */
class CallTrackingMatcher
{
    /** Last 9 digits of a phone number, or null if there are fewer than 9 digits. */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /**
     * @param  array<int, string|null>  $phones
     * @return array<int, string>
     */
    public static function phoneKeys(array $phones): array
    {
        return array_values(array_unique(array_filter(array_map([self::class, 'phoneKey'], $phones))));
    }

    /**
     * @return array{gclid: ?string, gbraid: ?string, wbraid: ?string}
     */
    public static function clickIdsFromUrl(?string $url): array
    {
        $out = ['gclid' => null, 'gbraid' => null, 'wbraid' => null];

        if (! $url) {
            return $out;
        }

        $query = parse_url($url, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            return $out;
        }

        parse_str($query, $params);

        foreach (array_keys($out) as $key) {
            $value = trim((string) ($params[$key] ?? ''));
            $out[$key] = $value !== '' ? $value : null;
        }

        return $out;
    }

    /**
     * Pick the call that carries the lead's gclid.
     *
     * @param  array<int, array<string, mixed>>  $calls  normalized: phone (9 digits), started_at (CarbonInterface), gclid
     * @param  array<int, string>  $phoneKeys  last 9 digits of the client's phones
     */
    public static function pick(array $calls, array $phoneKeys, CarbonInterface $leadCreatedAt, int $daysBefore, int $hoursAfter): ?array
    {
        if ($phoneKeys === []) {
            return null;
        }

        $from = $leadCreatedAt->copy()->subDays($daysBefore);
        $to = $leadCreatedAt->copy()->addHours($hoursAfter);

        $best = null;
        $bestDistance = null;

        foreach ($calls as $call) {
            if (empty($call['gclid']) || ! in_array($call['phone'] ?? null, $phoneKeys, true)) {
                continue;
            }

            /** @var CarbonInterface $at */
            $at = $call['started_at'];

            if ($at->lt($from) || $at->gt($to)) {
                continue;
            }

            $distance = abs($at->getTimestamp() - $leadCreatedAt->getTimestamp());

            if ($bestDistance === null || $distance < $bestDistance) {
                $best = $call;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * The next moment (UTC) when the "wait for gclid" period ends: 23:00 Kyiv time
     * today, or tomorrow if it is already 23:00 or later.
     */
    public static function deadlineAfter(CarbonInterface $now, int $hour = 23, string $tz = 'Europe/Kyiv'): CarbonInterface
    {
        $local = $now->copy()->setTimezone($tz);
        $deadline = $local->copy()->setTime($hour, 0, 0);

        if ($local->gte($deadline)) {
            $deadline = $deadline->addDay();
        }

        return $deadline->setTimezone('UTC');
    }
}
