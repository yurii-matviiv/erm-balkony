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
 * Звіти за запитом з бота «Помічник БТВ»: працівник пише кнопку в меню (/menu; команди /missed, /new, /conversions теж працюють) і одразу
 * отримує той самий звіт, що й за розкладом (рішення 08.12.2026). Звіт будується тими самими класами (ReportType),
 * дозвіл — за тим, чи є працівник серед одержувачів увімкненого звіту цього типу; super_admin може будь-який.
 */
class OnDemandReports
{
    /** Команда => ключ типу звіту (ReportRegistry) і підпис на кнопці. */
    public const COMMANDS = [
        '/missed' => ['type' => 'missed_calls', 'button' => '📞 Пропущені дзвінки'],
        '/new' => ['type' => 'manager_new_leads', 'button' => '🆕 Нові заявки'],
        '/conversion' => ['type' => 'manager_conversion', 'button' => '📈 Конверсія менеджерів'],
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
    public function handleCommand(User $user, string $chatId, string $command, bool $fromOldKeyboard = false): void
    {
        app(BotActivity::class)->click($user, 'report_request', $command);

        // Натиснули стару кнопку під полем вводу: прибираємо її і далі працюємо через меню.
        if ($fromOldKeyboard) {
            $this->clearOldKeyboard($user, $chatId, 'Кнопки звітів тепер у меню: натисніть «Menu» → «Звіти за запитом».');
        }

        if ($command === '/menu') {
            $this->sendMenu($user, $chatId);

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
            // Керівники бачать пропущені й нові заявки всіх менеджерів без призначення; «Конверсії» — лише власник або призначені.
            $open = $this->isSupervisor($user) && in_array($meta['type'], ['missed_calls', 'manager_new_leads', 'manager_conversion'], true);
            if ($isAdmin ? ReportRegistry::make($meta['type']) !== null : ($open || in_array($meta['type'], $mine, true))) {
                $available[$meta['type']] = $meta['button'];
            }
        }

        return $available;
    }

    /** Керівник: бачить звіти по всіх менеджерах, а не особисті. */
    public function isSupervisor(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'Керівник компанії', 'Керівник відділу продажу']);
    }

    /** Меню звітів: повідомлення з кнопками (по дві в ряд) після /menu, натискання йде як callback `report:{тип}`. */
    public function sendMenu(User $user, string $chatId): void
    {
        $available = $this->availableTypes($user);

        if ($available === []) {
            $this->say($user, $chatId, 'Звітів за запитом для вас поки немає.');

            return;
        }

        $buttons = [];
        foreach ($available as $type => $label) {
            $buttons[] = ['text' => $label, 'callback_data' => 'report:'.$type];
        }

        $text = 'Який звіт надіслати зараз? 👇';
        $this->telegram->sendWithKeyboard($text, $chatId, array_chunk($buttons, 2), $this->token());
        TelegramBotMessage::create(['user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'out', 'kind' => 'text', 'text' => $text]);
    }

    /** Натискання кнопки меню (callback_data = report:{тип}). */
    public function handleType(User $user, string $chatId, string $type): void
    {
        app(BotActivity::class)->click($user, 'report_request', 'report:'.$type);
        $this->run($user, $chatId, $type);
    }

    /** Одноразово: прибрати з чату постійні кнопки під полем вводу (їх було надіслано 08.12.2026 і більше не використовуємо). */
    public function clearOldKeyboard(User $user, string $chatId, string $text): void
    {
        $this->telegram->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'reply_markup' => json_encode(['remove_keyboard' => true]),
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
        // Керівник (власник, керівник компанії, керівник продажу) отримує звіт по всіх менеджерах, менеджер — свій.
        $report->options = array_merge((array) $report->options, ['workdays_only' => false], $this->isSupervisor($user) ? ['scope' => 'all'] : []);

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
