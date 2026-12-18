<?php

namespace App\Console\Commands;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportRegistry;
use App\Services\Telegram\BotActivity;
use App\Services\Telegram\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Перегляд звіту «очима» працівника: будує звіт для --as і шле його в чат --to (за замовчуванням собі), нікому іншому.
 * Наприклад: php artisan reports:preview 3 --as=29 --to=1
 */
class ReportsPreview extends Command
{
    protected $signature = 'reports:preview {report : id звіту} {--as= : id працівника, для якого будувати} {--to= : id користувача, якому надіслати} {--dry : лише показати текст} {--any-day : ігнорувати «лише робочі дні» (перевірка у вихідні)}';

    protected $description = 'Telegram: надіслати звіт так, ніби його отримує інший працівник (для перевірки)';

    public function handle(TelegramSender $telegram): int
    {
        $report = TelegramReport::findOrFail($this->argument('report'));
        if ($this->option('any-day')) {
            $report->options = array_merge((array) $report->options, ['workdays_only' => false]);
        }
        $as = $this->option('as') ? User::findOrFail($this->option('as')) : null;
        $type = ReportRegistry::make($report->type);
        $now = CarbonImmutable::now();
        $payload = $type instanceof \App\Services\Reports\Types\MorningGreetingReport
            ? $type->buildPreview($report, $now)
            : $type?->build($report, $now, $as);

        if ($payload === null) {
            $this->warn('Для цього працівника звіту немає (нічого надсилати).');

            return self::SUCCESS;
        }

        $messages = $payload['messages'] ?? [$payload];

        if ($this->option('dry')) {
            foreach ($messages as $m) {
                $this->line($m['text']);
                foreach ($m['keyboard'] ?? [] as $row) {
                    $this->line(implode('   ', array_map(fn ($b) => "[{$b['text']}] {$b['url']}", $row)));
                }
                $this->line('──────────');
            }

            return self::SUCCESS;
        }

        $to = User::findOrFail($this->option('to'));
        if (blank($to->telegram_chat_id)) {
            $this->error('Одержувач не підключив бот «АІ-помічник БТВ».');

            return self::FAILURE;
        }

        $ok = true;
        $activity = app(BotActivity::class);
        foreach ($messages as $m) {
            // Як у справжній розсилці: посилання рахують натискання одержувача, відправка йде в журнал активності.
            $m = $activity->track($m, $to, $report->type);
            $sent = $telegram->sendWithKeyboard($m['text'], $to->telegram_chat_id, $m['keyboard'], (string) config('telegram.tasks_token'));
            if ($sent) {
                $activity->message($to, $report->type);
            }
            $ok = $sent && $ok;
        }
        $ok ? $this->info('Надіслано.') : $this->error('Telegram не прийняв.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
