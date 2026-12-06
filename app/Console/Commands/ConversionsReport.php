<?php

namespace App\Console\Commands;

use App\Models\User;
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
    protected $signature = 'conversions:report {--date= : день за Києвом (YYYY-MM-DD); за замовчуванням закритий день (до 06:00) або сьогодні} {--previous : звіт за вчорашній (закритий) день за Києвом} {--users : надіслати працівникам із CONVERSIONS_REPORT_USER_IDS ботом ERM замість власника} {--force : ігнорувати вимикач і режим off} {--dry : лише показати текст, нічого не надсилати}';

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
        $keyboard = $report->keyboard($data);

        if ($this->option('dry')) {
            $this->line($text);
            foreach ($keyboard as $row) {
                $this->line(implode('   ', array_map(fn ($b) => "[{$b['text']}] {$b['url']}", $row)));
            }

            return self::SUCCESS;
        }

        if ($this->option('users')) {
            // Помічник та інші працівники: бот ERM «Помічник БТВ», особистий чат кожного (users.telegram_chat_id).
            $ids = array_filter(array_map('intval', explode(',', (string) config('conversions.report.user_ids'))));
            $token = config('telegram.tasks_token');
            $chats = User::query()->whereIn('id', $ids)->whereNotNull('telegram_chat_id')->pluck('telegram_chat_id')->all();

            if (blank($token) || $chats === []) {
                $this->error('Немає кому слати: CONVERSIONS_REPORT_USER_IDS порожній, ці користувачі не підключили бот ERM або не задано TELEGRAM_TASKS_BOT_TOKEN.');

                return self::FAILURE;
            }
        } else {
            $token = config('conversions.report.bot_token');
            // Кілька отримувачів через кому.
            $chats = array_filter(array_map('trim', explode(',', (string) config('conversions.report.chat_id'))));
        }

        if (blank($token) || $chats === []) {
            $this->error('Не задано CONVERSIONS_REPORT_BOT_TOKEN і CONVERSIONS_REPORT_CHAT_ID (особистий бот власника). У групу менеджерів звіт не шлемо.');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($chats as $chat) {
            if (! $telegram->sendWithKeyboard($text, $chat, $keyboard, (string) $token)) {
                $failed++;
            }
        }

        if ($failed === 0) {
            $this->info('Звіт надіслано в Telegram ('.count($chats).' отримув.).');

            return self::SUCCESS;
        }

        $this->error('Telegram не прийняв звіт (див. storage/logs).');

        return self::FAILURE;
    }
}
