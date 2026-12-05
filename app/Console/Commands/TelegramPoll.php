<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramConfirmations;
use Illuminate\Console\Command;

/**
 * Зчитує відповіді бота «Помічник БТВ» (Start, натискання кнопок) і записує їх: менеджер підключає Telegram,
 * і стара CRM більше не показує вікно. Працює лише там, де дозволено (хостинг), див. docs/modules/telegram.md.
 */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll';

    protected $description = 'Зчитати нові відповіді бота «Помічник БТВ» (підключення Telegram, підтвердження)';

    public function handle(TelegramConfirmations $telegram): int
    {
        if (! config('telegram.poll_allowed') || ! $telegram->enabled()) {
            return self::SUCCESS;
        }

        $stats = $telegram->pollUpdates();
        if ($stats['updates'] > 0) {
            $this->info("подій: {$stats['updates']}, підключено: {$stats['linked']}, підтверджень: {$stats['confirmed']}");
        }

        return self::SUCCESS;
    }
}
