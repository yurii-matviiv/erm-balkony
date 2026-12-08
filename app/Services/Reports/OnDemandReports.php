<?php

namespace App\Services\Reports;

use App\Models\TelegramBotMessage;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Telegram\BotActivity;
use App\Services\Telegram\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Звіти за запитом з бота «Помічник БТВ»: працівник пише кнопку під полем вводу (або команду /missed, /new, /menu) і одразу
 * отримує той самий звіт, що й за розкладом (рішення 08.12.2026). Звіт будується тими самими класами (ReportType),
 * дозвіл — за тим, чи є працівник серед одержувачів увімкненого звіту цього типу; super_admin може будь-який.
 */
class OnDemandReports
{
    /** Команда => ключ типу звіту (ReportRegistry) і підпис на кнопці. */
    public const COMMANDS = [
        '/missed' => ['type' => 'missed_calls', 'button' => '📞 Пропущені дзвінки'],
        '/new' => ['type' => 'manager_new_leads', 'button' => '🆕 Нові заявки'],
        '/conversions' => ['type' => 'conversions', 'button' => '📊 Конверсії'],
    ];

    /** Не частіше одного звіту кожного типу на працівника за стільки секунд (захист Binotel від натискань підряд). */
    private const COOLDOWN_SECONDS = 30;

    public function __construct(private TelegramSender $telegram, private ReportDispatcher $dispatcher, private WelcomeMessage $welcome) {}

    /** Чи це команда звітів (/menu, /missed, /new, /conversions; з можливим «@ім'я_бота»). Повертає нормалізовану команду. */
    public function parse(string $text): ?string
    {
        // Постійні кнопки під полем вводу надсилають свій підпис як звичайний текст.
        foreach (self::COMMANDS as $command => $meta) {
            if (trim($text) === $meta['button']) {
                return $command;
            }
        }

        if (! preg_match('/^(\/[a-z_]+)(?:@\w+)?\s*$/i', trim($text), $m)) {
            return null;
        }
        $command = strtolower($m[1]);

        return $command === '/menu' || isset(self::COMMANDS[$command]) ? $command : null;
    }

    /** Обробити команду від підключеного працівника. */
    public function handleCommand(User $user, string $chatId, string $command): void
    {
        app(BotActivity::class)->click($user, 'report_request', $command);

        if ($command === '/menu') {
            $this->sendMenu($user, $chatId);
            if ($this->availableTypes($user) === []) {
                $this->say($user, $chatId, 'Звітів за запитом для вас поки немає.');
            }

            return;
        }

        $this->run($user, $chatId, self::COMMANDS[$command]['type']);
    }

    /** Типи звітів, які працівник може запросити. @return array<string, string> тип => підпис кнопки */
    public function availableTypes(User $user): array
    {
        $isAdmin = $user->hasRole('super_admin');
        $mine = $this->welcome->reportsFor($user)->pluck('type')->all();
        $available = [];

        foreach (self::COMMANDS as $meta) {
            if ($isAdmin ? ReportRegistry::make($meta['type']) !== null : in_array($meta['type'], $mine, true)) {
                $available[$meta['type']] = $meta['button'];
            }
        }

        return $available;
    }

    /** Постійне меню: кнопки під полем вводу, які лишаються завжди (Telegram «reply keyboard»). */
    public function sendMenu(User $user, string $chatId, string $text = 'Звіти за запитом: натисніть кнопку внизу 👇'): void
    {
        $available = $this->availableTypes($user);

        if ($available === []) {
            return;
        }

        $this->telegram->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'reply_markup' => json_encode([
                'keyboard' => array_map(fn (string $button) => [['text' => $button]], array_values($available)),
                'resize_keyboard' => true,
                'is_persistent' => true,
            ], JSON_UNESCAPED_UNICODE),
        ], $this->token());
        TelegramBotMessage::create(['user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'out', 'kind' => 'text', 'text' => $text]);
    }

    private function run(User $user, string $chatId, string $type): void
    {
        if (! array_key_exists($type, $this->availableTypes($user))) {
            $this->say($user, $chatId, 'Цей звіт вам недоступний.');

            return;
        }

        if (! Cache::add('telegram.report_cooldown.'.$user->id.'.'.$type, 1, self::COOLDOWN_SECONDS)) {
            $this->say($user, $chatId, 'Звіт щойно надсилався. Зачекайте пів хвилини й спробуйте ще раз.');

            return;
        }

        $report = $this->welcome->reportsFor($user)->firstWhere('type', $type)
            ?? TelegramReport::where('type', $type)->orderByDesc('enabled')->first();

        if (! $report) {
            $this->say($user, $chatId, 'Цей звіт ще не налаштований у розділі «Звіти в Telegram».');

            return;
        }

        $this->say($user, $chatId, '⏳ Збираю звіт…');

        // Запит вручну: «лише в робочі дні» не діє (людина просить саме зараз).
        $report->options = array_merge((array) $report->options, ['workdays_only' => false]);

        $delivered = $this->dispatcher->send($report, CarbonImmutable::now(), 'manual', null, collect([$user]));

        if ($delivered === 0) {
            $this->say($user, $chatId, 'Зараз немає що показати 👍');
        }
    }

    private function say(User $user, string $chatId, string $text): void
    {
        $this->telegram->send($text, $chatId, $this->token());
        TelegramBotMessage::create(['user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'out', 'kind' => 'text', 'text' => $text]);
    }

    private function token(): string
    {
        return (string) config('telegram.tasks_token');
    }
}
