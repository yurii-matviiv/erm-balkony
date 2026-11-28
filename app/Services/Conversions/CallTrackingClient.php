<?php

namespace App\Services\Conversions;

use App\Models\BinotelAccount;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Read-only Binotel call-tracking calls (stats/calltracking-calls-for-period):
 * every call on a substitute number with the website session behind it.
 *
 * Binotel limits request frequency (error 106), so a period is fetched in
 * 7-day chunks with a pause, every chunk is retried on 106 and cached (a finished
 * chunk for a day, the chunk with "now" for 5 minutes).
 */
class CallTrackingClient
{
    private const BASE_URL = 'https://api.binotel.com/api/4.0';

    private const CHUNK_DAYS = 7;

    /**
     * @return array<int, array<string, mixed>> normalized calls
     *
     * @throws \RuntimeException when Binotel is not connected or keeps failing
     */
    public function calls(CarbonInterface $from, CarbonInterface $to): array
    {
        $account = BinotelAccount::query()->where('is_active', true)->first() ?? BinotelAccount::query()->first();

        if (! $account) {
            throw new \RuntimeException('Binotel не підключено (Інтеграції → Binotel).');
        }

        $calls = [];
        $cursor = Carbon::instance($from)->utc()->startOfDay();
        $end = Carbon::instance($to)->utc();

        while ($cursor->lt($end)) {
            $chunkEnd = $cursor->copy()->addDays(self::CHUNK_DAYS);
            $finished = $chunkEnd->lt(now()->subHour());
            $key = 'binotel:ct:'.$cursor->timestamp.':'.$chunkEnd->timestamp;

            $fetched = false;
            $chunk = Cache::get($key);

            if ($chunk === null) {
                $chunk = $this->fetchChunk($account, $cursor->timestamp, $chunkEnd->timestamp - 1);
                Cache::put($key, $chunk, $finished ? now()->addDay() : now()->addMinutes(5));
                $fetched = true;
            }

            array_push($calls, ...$chunk);
            $cursor = $chunkEnd;

            if ($fetched && $cursor->lt($end)) {
                sleep(3);
            }
        }

        return array_map([$this, 'hydrate'], $calls);
    }

    /**
     * @return array<int, array<string, mixed>> calls with started_at as a unix timestamp (cache-friendly)
     */
    private function fetchChunk(BinotelAccount $account, int $start, int $stop): array
    {
        $last = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $json = Http::timeout(40)->acceptJson()->asJson()
                    ->post(self::BASE_URL.'/stats/calltracking-calls-for-period.json', array_filter([
                        'companyID' => $account->company_id,
                        'key' => $account->api_key,
                        'secret' => $account->api_secret,
                        'startTime' => $start,
                        'stopTime' => $stop,
                    ], fn ($v) => $v !== null && $v !== ''))
                    ->json();

                if (($json['status'] ?? '') === 'success') {
                    return $this->normalize($json['callDetails'] ?? []);
                }

                $last = 'код '.($json['code'] ?? '?');
            } catch (\Throwable $e) {
                $last = class_basename($e);
            }

            sleep(4 * $attempt);
        }

        throw new \RuntimeException('Binotel calltracking-calls-for-period: '.$last);
    }

    /**
     * @param  array<int|string, mixed>  $details
     * @return array<int, array<string, mixed>>
     */
    private function normalize(array $details): array
    {
        $out = [];

        foreach ($details as $call) {
            $phone = CallTrackingMatcher::phoneKey($call['externalNumber'] ?? null);

            if ($phone === null) {
                continue;
            }

            $data = $call['callTrackingData'] ?? [];
            $url = $data['fullUrl'] ?? null;
            $ids = CallTrackingMatcher::clickIdsFromUrl($url);

            $out[] = [
                'phone' => $phone,
                'ts' => (int) ($call['startTime'] ?? 0),
                'url' => $url,
                'gclid' => $ids['gclid'],
                'gbraid' => $ids['gbraid'],
                'wbraid' => $ids['wbraid'],
                'utm_source' => $data['utm_source'] ?? null,
                'utm_medium' => $data['utm_medium'] ?? null,
                'utm_campaign' => $data['utm_campaign'] ?? null,
                'utm_content' => $data['utm_content'] ?? null,
                'utm_term' => $data['utm_term'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function hydrate(array $call): array
    {
        $call['started_at'] = Carbon::createFromTimestamp((int) $call['ts']);

        return $call;
    }
}
