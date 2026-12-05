<?php

namespace App\Services\Conversions;

use App\Models\AppSetting;
use Carbon\CarbonInterface;

/**
 * Runtime switches for offline conversions, stored in app_settings.
 * mode: off (default) | validate (validateOnly, nothing reaches Google Ads) | live.
 */
class ConversionSettings
{
    public const MODES = ['off', 'validate', 'live'];

    public static function mode(): string
    {
        $mode = (string) AppSetting::get('conversions_mode', 'off');

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    public static function setMode(string $mode): void
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException("Unknown conversions mode: {$mode}");
        }

        AppSetting::set('conversions_mode', $mode);
    }

    /** Чи можна звертатись до Google (див. config/conversions.php → google_calls_allowed). Локально завжди false. */
    public static function googleCallsAllowed(): bool
    {
        return (bool) config('conversions.google_calls_allowed');
    }

    public static function bufferMinutes(): int
    {
        return max(0, (int) AppSetting::get('conversions_buffer_minutes', config('conversions.buffer_minutes')));
    }

    public static function setBufferMinutes(int $minutes): void
    {
        AppSetting::set('conversions_buffer_minutes', max(0, $minutes));
    }

    /**
     * Вікна відправки (HH:MM за Києвом), відсортовані. Налаштування `conversions_send_windows`
     * (рядок «19:00, 21:00, 23:45»); якщо не задане — з config. Порожній список = вікна вимкнені.
     *
     * @return array<int, string>
     */
    public static function sendWindows(): array
    {
        $raw = AppSetting::get('conversions_send_windows');

        return $raw === null
            ? self::parseWindows(implode(',', (array) config('conversions.send_windows', [])))
            : self::parseWindows((string) $raw);
    }

    public static function setSendWindows(string $raw): void
    {
        AppSetting::set('conversions_send_windows', trim($raw));
    }

    /**
     * @return array<int, string> лише коректні HH:MM, без повторів, за зростанням
     */
    public static function parseWindows(string $raw): array
    {
        $times = [];

        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $item, $m)) {
                $times[] = sprintf('%02d:%s', (int) $m[1], $m[2]);
            }
        }

        $times = array_values(array_unique($times));
        sort($times);

        return $times;
    }

    /**
     * Коли відправляти подію, що з'явилася зараз: найближче вікно СТРОГО після моменту `$from`
     * (або через буфер, якщо вікна вимкнені). Результат у UTC.
     */
    public static function nextSendTime(CarbonInterface $from): CarbonInterface
    {
        $windows = self::sendWindows();

        if ($windows === []) {
            return $from->copy()->addMinutes(self::bufferMinutes());
        }

        return self::nextWindow($from, $windows, (string) config('conversions.timezone', 'Europe/Kyiv'));
    }

    /**
     * @param  array<int, string>  $windows відсортовані HH:MM
     */
    public static function nextWindow(CarbonInterface $from, array $windows, string $tz): CarbonInterface
    {
        $local = $from->copy()->setTimezone($tz);

        foreach ($windows as $time) {
            [$h, $m] = array_map('intval', explode(':', $time));
            $at = $local->copy()->setTime($h, $m, 0);

            if ($at->gt($local)) {
                return $at->setTimezone('UTC');
            }
        }

        [$h, $m] = array_map('intval', explode(':', $windows[0]));

        return $local->copy()->addDay()->setTime($h, $m, 0)->setTimezone('UTC');
    }

    /**
     * Коли закінчується очікування gclid для кваліфікованої заявки-дзвінка: з вікнами — останнє вікно
     * того дня, на який призначена відправка (`$sendAfter`; якщо запуск запізнився більш ніж на пів
     * години — від `$now`); без вікон — старе правило (година `gclid_check.deadline_hour`).
     */
    public static function gclidDeadline(CarbonInterface $now, ?CarbonInterface $sendAfter = null): CarbonInterface
    {
        $windows = self::sendWindows();

        if ($windows === []) {
            return CallTrackingMatcher::deadlineAfter($now, (int) config('conversions.gclid_check.deadline_hour', 23));
        }

        $reference = $sendAfter !== null && abs($now->diffInMinutes($sendAfter, false)) <= 30 ? $sendAfter : $now;
        [$h, $m] = array_map('intval', explode(':', end($windows)));

        return $reference->copy()
            ->setTimezone((string) config('conversions.timezone', 'Europe/Kyiv'))
            ->setTime($h, $m, 0)
            ->setTimezone('UTC');
    }

    /**
     * Check Binotel call tracking for a gclid before sending (and let qualified call leads
     * wait for it until the end of the last send window / 23:00 Kyiv time). On by default; switch: "Конверсії Google Ads → Режим".
     */
    public static function binotelCheck(): bool
    {
        return (bool) (int) AppSetting::get('conversions_binotel_check', 1);
    }

    public static function setBinotelCheck(bool $enabled): void
    {
        AppSetting::set('conversions_binotel_check', $enabled ? 1 : 0);
    }

    public static function baselineAt(): ?string
    {
        $value = AppSetting::get('conversions_baseline_at');

        return $value !== null && $value !== '' ? (string) $value : null;
    }

    public static function markBaselineDone(): void
    {
        AppSetting::set('conversions_baseline_at', now()->toIso8601String());
    }
}
