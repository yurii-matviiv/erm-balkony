<?php

namespace App\Console\Commands;

use App\Services\Conversions\ConversionReport;
use App\Services\Conversions\ConversionSettings;
use App\Services\Telegram\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Звіт про конверсії Google Ads у Telegram. Планувальник запускає двічі на день: увечері проміжний за сьогодні
 * і вранці (--previous) підсумковий за вчора; час у routes/console.php.
 * на хостингу вмикається CONVERSIONS_REPORT_ENABLED=true. docs/modules/integrations.md
 */
class ConversionsReport extends Command
{
    protected $signature = 'conversions:report {--date= : день за Києвом (YYYY-MM-DD); за замовчуванням закритий день (до 06:00) або сьогодні} {--previous : звіт за вчорашній (закритий) день за Києвом} {--force : ігнорувати вимикач і режим off} {--dry : лише показати текст, нічого не надсилати}';

    protected $description = 'Telegram: щоденний звіт про конверсії Google Ads (скільки відправлено, прийнято, з gclid і без)';

    public function handle(ConversionReport $report, TelegramSender $telegram): int
    {
        $manual = $this->option('force') || $this->option('dry');

        if (! $manual && (! config('conversions.report.enabled') || ConversionSettings::mode() === 'off')) {
            return self::SUCCESS;
        }

        $tz = (string) config('conversions.timezone', 'Europe/Kyiv');
        $now = CarbonImmutable::now($tz);
        $day = $this->option('date')
            ? CarbonImmutable::parse((string) $this->option('date'), $tz)
            : ($this->option('previous') || $now->hour < 6 ? $now->subDay() : $now);

        $data = $report->forDay($day, ConversionSettings::mode());
        $data['partial'] = $day->isSameDay($now);

        $text = $report->message($data);

        if ($this->option('dry')) {
            $this->line($text);

            return self::SUCCESS;
        }

        $token = config('conversions.report.bot_token');
        $chat = config('conversions.report.chat_id');

        if (blank($token) || blank($chat)) {
            $this->error('Не задано CONVERSIONS_REPORT_BOT_TOKEN і CONVERSIONS_REPORT_CHAT_ID (особистий бот власника). У групу менеджерів звіт не шлемо.');

            return self::FAILURE;
        }

        if ($telegram->send($text, $chat, (string) $token)) {
            $this->info('Звіт надіслано в Telegram.');

            return self::SUCCESS;
        }

        $this->error('Telegram не прийняв звіт (див. storage/logs).');

        return self::FAILURE;
    }
}
