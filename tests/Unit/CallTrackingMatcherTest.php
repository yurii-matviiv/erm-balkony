<?php

namespace Tests\Unit;

use App\Services\Conversions\CallTrackingMatcher;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class CallTrackingMatcherTest extends TestCase
{
    public function test_phone_key_is_last_nine_digits(): void
    {
        $this->assertSame('671234567', CallTrackingMatcher::phoneKey('+38 (067) 123-45-67'));
        $this->assertSame('671234567', CallTrackingMatcher::phoneKey('0671234567'));
    }

    public function test_click_ids_from_url(): void
    {
        $ids = CallTrackingMatcher::clickIdsFromUrl('https://x.ua/?utm_source=google&gclid=ABC123&gbraid=G1');
        $this->assertSame('ABC123', $ids['gclid']);
        $this->assertSame('G1', $ids['gbraid']);
    }

    public function test_deadline_is_next_23_kyiv(): void
    {
        $now = Carbon::parse('2026-11-28 10:00:00', 'UTC'); // 12:00 Kyiv
        $deadline = CallTrackingMatcher::deadlineAfter($now);
        $this->assertSame('2026-11-28 21:00:00', $deadline->copy()->setTimezone('UTC')->format('Y-m-d H:i:s')); // 23:00 Kyiv (UTC+2)

        $late = Carbon::parse('2026-11-28 22:00:00', 'UTC'); // 00:00 Kyiv next day
        $this->assertSame('2026-11-29 21:00:00', CallTrackingMatcher::deadlineAfter($late)->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'));
    }
}
