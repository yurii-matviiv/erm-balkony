<?php

namespace Tests\Unit;

use App\Services\Conversions\ConversionSettings;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ConversionSendWindowsTest extends TestCase
{
    private const WINDOWS = ['19:00', '21:00', '23:45'];

    private function next(string $utc): string
    {
        return ConversionSettings::nextWindow(Carbon::parse($utc, 'UTC'), self::WINDOWS, 'Europe/Kyiv')->format('Y-m-d H:i');
    }

    public function test_daytime_event_goes_to_first_window(): void
    {
        $this->assertSame('2026-12-05 17:00', $this->next('2026-12-05 08:00:00')); // 10:00 Kyiv -> 19:00 (UTC+2)
    }

    public function test_event_between_windows_goes_to_next_one(): void
    {
        $this->assertSame('2026-12-05 19:00', $this->next('2026-12-05 17:30:00')); // 19:30 -> 21:00
        $this->assertSame('2026-12-05 21:45', $this->next('2026-12-05 19:10:00')); // 21:10 -> 23:45
    }

    public function test_event_exactly_at_window_goes_to_next_window(): void
    {
        $this->assertSame('2026-12-05 19:00', $this->next('2026-12-05 17:00:00')); // 19:00 -> 21:00
    }

    public function test_event_after_last_window_goes_to_tomorrow(): void
    {
        $this->assertSame('2026-12-06 17:00', $this->next('2026-12-05 21:50:00')); // 23:50 -> завтра 19:00
    }

    public function test_parse_windows_ignores_garbage_and_sorts(): void
    {
        $this->assertSame(['09:00', '19:00', '23:45'], ConversionSettings::parseWindows('19:00; 9:00, 23:45 25:00 xx 19:00'));
        $this->assertSame([], ConversionSettings::parseWindows(''));
    }
}
