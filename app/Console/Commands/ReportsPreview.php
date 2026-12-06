<?php

namespace App\Console\Commands;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportRegistry;
use App\Services\Telegram\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Перегляд звіту «очима» працівника: будує звіт для --as і шле його в чат --to (за замовчуванням собі), нікому іншому.
 * Наприклад: php artisan reports:preview 3 --as=29 --to=1
 */
class ReportsPreview extends Command
{
    protected $signature = 'reports:preview {report : id звіту} {--as= : id працівника, для якого будувати} {--to= : id користувача, якому надіслати} {--dry : лише показати текст}';

    protected $description = 'Telegram: надіслати звіт так, ніби його отримує інший працівник (для перевірки)';

    public function handle(TelegramSender $telegram): int
    {
        $report = TelegramReport::findOrFail($this->argument('report'));
        $as = $this->option('as') ? User::findOrFail($this->option('as')) : null;
        $payload = ReportRegistry::make($report->type)?->build($report, CarbonImmutable::now(), $as);

        if ($payload === null) {
            $this->warn('Для цього працівника звіту немає (нічого надсилати).');

            return self::SUCCESS;
        }

        if ($this->option('dry')) {
            $this->line($payload['text']);
            foreach ($payload['keyboard'] as $row) {
                $this->line(implode('   ', array_map(fn ($b) => "[{$b['text']}] {$b['url']}", $row)));
            }

            return self::SUCCESS;
        }

        $to = User::findOrFail($this->option('to'));
        if (blank($to->telegram_chat_id)) {
            $this->error('Одержувач не підключив бот «АІ-помічник БТВ».');

            return self::FAILURE;
        }

        $ok = $telegram->sendWithKeyboard($payload['text'], $to->telegram_chat_id, $payload['keyboard'], (string) config('telegram.tasks_token'));
        $ok ? $this->info('Надіслано.') : $this->error('Telegram не прийняв.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
