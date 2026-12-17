<?php

namespace App\Services\Binotel;

use App\Models\BinotelMissedNumber;
use Illuminate\Support\Facades\Cache;

/**
 * Лічильник «Не прийняті» для бокового меню.
 *
 * Рахується ОДИН раз — у кінці синхронізації (раз на 5 хвилин) — і кладеться в кеш.
 * Меню лише читає готове число, без запитів до бази при кожному завантаженні сторінки.
 * Рахуються номери без жодного передзвону за останні 30 днів.
 */
class MissedCallsCounter
{
    private const KEY = 'missed_calls.counters';

    /** Перераховує й зберігає лічильники (викликається з синхронізації). */
    public static function refresh(): array
    {
        $rows = BinotelMissedNumber::query()
            ->where('callbacks_count', 0)
            ->where('last_missed_at', '>=', now()->subDays(30)->startOfDay())
            ->selectRaw('COALESCE(manager_id, 0) as mid, COUNT(*) as c')
            ->groupBy('mid')
            ->pluck('c', 'mid')
            ->all();

        $data = [
            'shared' => (int) ($rows[0] ?? 0),
            'managers' => [],
            'all' => (int) array_sum($rows),
        ];
        foreach ($rows as $managerId => $count) {
            if ((int) $managerId > 0) {
                $data['managers'][(int) $managerId] = (int) $count;
            }
        }

        Cache::forever(self::KEY, $data);

        return $data;
    }

    /** Число для конкретного користувача: усі — або свої + спільні. */
    public static function forUser(int $userId, bool $viewAll): int
    {
        $data = Cache::get(self::KEY) ?? self::refresh();

        return $viewAll
            ? (int) $data['all']
            : (int) $data['shared'] + (int) ($data['managers'][$userId] ?? 0);
    }
}
