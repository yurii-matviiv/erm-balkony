<?php

namespace App\Services\Reports\Types;

use App\Models\BinotelCall;
use App\Models\Lead;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportType;
use App\Support\CrmLinks;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Collection;

/**
 * «АІ-помічник з заявками»: підказки менеджеру, що він може зробити по своїх заявках, щоб покращити продажі.
 * Рівень 1 (без штучного інтелекту): правила за статусом і полями заявки. Кожне правило повертає список підказок
 * (див. rules()); нове правило = новий метод + рядок у rules(). docs/modules/ai-assistant.md
 *
 * Хто що отримує:
 *  - менеджер: підказки лише по СВОЇХ заявках (одне повідомлення);
 *  - керівник (super_admin, «Керівник компанії», «Керівник відділу продажу»): підказки по заявках УСІХ менеджерів,
 *    окреме повідомлення на кожного менеджера (без кнопки «Додати нагадування»: у старій CRM нагадування
 *    створюється від імені того, хто натиснув, тож керівник створив би його собі).
 *
 * Помірність (рішення власника 17.12.2026): за раз по ОДНІЙ заявці на кожне правило (option max_hints, за
 * замовчуванням 1), окремим повідомленням на правило, найсвіжіша заявка першою (сьогодні, потім вчора, далі до `days`
 * днів). Менеджер виправила заявку: наступного разу приходить наступна, так поступово розбирається вся черга.
 * Немає підказок: повідомлення не надсилається. Привітання лише в першому з повідомлень.
 *
 * Робочий час: поза графіком компанії нічого не надсилається (option workdays_only, за замовчуванням увімкнено).
 */
class ManagerHintsReport implements ReportType
{
    /** Графік компанії (рішення власника 22.11.2026): пн–пт 10:00–18:00, сб 10:00–15:00, неділя вихідна. Час київський. */
    private const WORK_TIMEZONE = 'Europe/Kyiv';

    private const WORK_START_HOUR = 10;

    /** День тижня (ISO, 1 = пн) => година закінчення роботи. Немає дня в списку: вихідний. */
    private const WORK_END_HOUR = [1 => 18, 2 => 18, 3 => 18, 4 => 18, 5 => 18, 6 => 15];

    /** Ролі керівників: збігається з OnDemandReports::isSupervisor(). */
    private const SUPERVISOR_ROLES = ['super_admin', 'Керівник компанії', 'Керівник відділу продажу'];

    /**
     * ЗАГАЛЬНЕ для всіх правил, нинішніх і майбутніх (рішення власника 17.12.2026): заявки з цими типами замовлення
     * помічник ІГНОРУЄ, підказок по них немає. Це не продаж нових вікон чи балконів (ремонт, заміна склопакета,
     * сітки, рекламація, підвіконня, внутрішні ролети): процес і терміни інші, правила продажу до них не підходять.
     * Кожне нове правило має брати заявки через leads() (там фільтр), а не напряму з Lead::query().
     * Тип заявки: lead_service_types (у заявки їх може бути кілька; є хоч один з цього списку: пропускаємо).
     * Новий тип для пропуску = ще один рядок тут (і він з'явиться на сторінці «Помічник по заявках»).
     */
    public const IGNORED_SERVICE_TYPES = [
        'Ремонт вікон',
        'Заміна склопакета',
        'Сітки',
        'Рекламація',
        'Підвіконня',
        'Внутрішні ролети',
    ];

    /** Правило 1: тексти. Використовує і розсилка, і сторінка «Telegram» (щоб опис не розходився з кодом). */
    public const FOR_LATER_PROBLEM = 'У заявці стоїть статус «На потім», але нагадувань для неї немає.';

    public const FOR_LATER_ACTIONS = [
        'Постав нагадування на день, коли варто передзвонити клієнту, і заявка не загубиться.',
        'Щоб клієнт не загубився, встанови дату, коли ти йому передзвониш.',
        'Призначь дату наступного контакту, і система нагадає про дзвінок вчасно.',
    ];

    /**
     * Правило 2 («Скасовано» без достатніх дзвінків). Рішення власника 17.12.2026.
     *  - Розмова = дзвінок від 1 хвилини (як у «Не прийняті»), вхідний чи вихідний.
     *  - Повноцінна спроба = вихідний дзвінок, на який клієнт МІГ відповісти: він відповів (ANSWER), або дзвонило не
     *    менше 20 секунд. Дзвінок, який менеджер скинула швидше (CANCEL до 20 с), не рахується: клієнт не встиг узяти слухавку.
     *    Поріг 20 с з даних Binotel: коли клієнт бере слухавку, дзвінок іде 10–24 с.
     *  - Для скасування потрібно мінімум 3 повноцінні спроби і щонайменше 6 годин між першою та останньою.
     *  - Нагадуємо «передзвони» лише коли від першої повноцінної спроби минуло 6 годин: раніше передзвонити ще
     *    не можна, і ми б самі собі суперечили. Поки не минуло, заявка чекає (підказка по ній не йде).
     *  - Цифри (3, 6 годин, 20 с) менеджеру НЕ показуємо: тексти без чисел, вона не повинна «підганяти» дзвінки під правило.
     * Дзвінки беруться з binotel_calls (calls:missed-sync) за номером клієнта, від 3 годин до створення заявки.
     */
    public const CANCELED_PROBLEM = '❌ <b>Заявку скасовано, але розмови з клієнтом я не бачу.</b>';

    private const CANCELED_MIN_CALLS = 3;

    private const CANCELED_MIN_SPAN_MINUTES = 360;

    private const CONVERSATION_SECONDS = 60;

    private const CANCELED_MIN_RING_SECONDS = 20;

    private const CANCELED_LOOKBACK_HOURS = 3;

    /** Тексти дії (без цифр). none: дзвінків немає; short: були лише надто короткі; one: один повноцінний; few: мало часу між дзвінками. */
    public const CANCELED_ACTIONS = [
        'none' => [
            'Дзвінків від тебе цьому клієнту в Binotel я не бачу. Спробуй подзвонити йому, і краще в різний час доби, щоб він мав змогу відповісти.',
            'Не бачу жодного твого дзвінка цьому клієнту. Подзвони йому в різний час доби, щоб він мав змогу відповісти.',
        ],
        'short' => [
            'Бачу, що ти намагалась дзвонити, але дзвінок був занадто коротким. Спробуй почекати довше, щоб клієнт міг відповісти.',
            'Бачу, що ти телефонувала, але дзвінок був занадто коротким. Дай клієнтові час узяти слухавку і спробуй ще раз.',
        ],
        'one' => [
            'Бачу, що ти спробувала додзвонитись лише раз. Клієнт міг не мати змоги відповісти. Спробуй передзвонити ще раз пізніше.',
        ],
        'few' => [
            'Бачу, що між дзвінками пройшло дуже мало часу, і клієнт міг не мати змоги відповісти. Спробуй передзвонити ще раз пізніше.',
            'Бачу, що ти дзвонила, але дзвінки були один за одним, надто швидко. Спробуй передзвонити ще раз пізніше, щоб клієнт міг відповісти.',
        ],
    ];

    public function label(): string
    {
        return 'Менеджеру: підказки по його заявках (АІ-помічник)';
    }

    /**
     * Короткий опис кожного правила для сторінки «Telegram → Помічник по заявках» (це й документація для власника).
     * Нове правило в rules() = новий запис тут.
     *
     * @return array<int, array{key: string, title: string, checks: array<int, string>, problem: string, actions: array<int, string>, why: string}>
     */
    public static function catalog(): array
    {
        return [[
            'key' => 'for_later_without_reminder',
            'title' => 'Статус «На потім» без нагадування',
            'checks' => [
                'Заявка відкрита, закріплена за менеджером і має статус «На потім».',
                'У заявки немає жодного невиконаного нагадування.',
                'Заявку створено за останні N днів (N задається у звіті, зараз 10).',
            ],
            'problem' => self::FOR_LATER_PROBLEM,
            'actions' => self::FOR_LATER_ACTIONS,
            'why' => 'Клієнт, якому забули передзвонити, не купує: у статусі «На потім» нагадування єдиний спосіб не втратити заявку. Той, хто натиснув «На потім» без нагадування, найчастіше просто забуває.',
        ], [
            'key' => 'canceled_without_enough_calls',
            'title' => 'Скасовано без достатніх дзвінків',
            'checks' => [
                'Заявка у статусі «Скасовано», закріплена за менеджером, створена за останні N днів.',
                'З клієнтом не було розмови: жодного дзвінка від 1 хвилини (вхідного чи вихідного) за даними Binotel.',
                'І немає 3 і більше повноцінних вихідних дзвінків з проміжком не менше 6 годин між першим і останнім. Повноцінний = клієнт міг відповісти: він узяв слухавку, або дзвонило не менше 20 секунд. Дзвінок, який менеджер скинула швидше, не рахується.',
                'Нагадуємо передзвонити лише коли від першого повноцінного дзвінка минуло 6 годин: раніше передзвонити ще не можна. Поки не минуло, по заявці підказки немає.',
                'Цифри (кількість дзвінків, 6 годин, 20 секунд) менеджеру не показуються: тексти без чисел.',
            ],
            'problem' => self::CANCELED_PROBLEM,
            'actions' => [
                'Дзвінків немає: «Дзвінків від тебе цьому клієнту в Binotel я не бачу. Спробуй подзвонити йому, і краще в різний час доби, щоб він мав змогу відповісти.»',
                'Дзвінки були, але надто короткі (скинула швидше, ніж клієнт міг відповісти): «Бачу, що ти намагалась дзвонити, але дзвінок був занадто коротким. Спробуй почекати довше, щоб клієнт міг відповісти.»',
                'Повноцінний дзвінок лише один: «Бачу, що ти спробувала додзвонитись лише раз. Клієнт міг не мати змоги відповісти. Спробуй передзвонити ще раз пізніше.»',
                'Дзвінки були, але надто швидко один за одним: «Бачу, що між дзвінками пройшло дуже мало часу, і клієнт міг не мати змоги відповісти. Спробуй передзвонити ще раз пізніше.»',
            ],
            'why' => 'Клієнт часто не бере слухавку з першого разу, а менеджер робить пару швидких дзвінків, щоб закрити питання. Скасування після таких дзвінків означає втрачену заявку, яку можна було врятувати. Правило змушує додзвонитись у різний час доби, перш ніж закрити заявку.',
        ]];
    }

    public function optionFields(): array
    {
        return [
            TextInput::make('options.days')
                ->label('За скільки днів брати заявки')
                ->numeric()->minValue(1)->maxValue(60)
                ->default(10)
                ->required(),
            TextInput::make('options.max_hints')
                ->label('Скільки заявок за раз по кожному правилу (одне повідомлення на правило)')
                ->numeric()->minValue(1)->maxValue(10)
                ->default(1)
                ->required(),
            Toggle::make('options.workdays_only')
                ->label('Лише в робочий час компанії (пн–пт 10–18, сб 10–15)')
                ->default(true),
            Toggle::make('options.test_header')
                ->label('ТИМЧАСОВО: рядок «Тест · для менеджера» зверху (лише для перевірки)')
                ->default(false),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        if (! $user) {
            return null;
        }

        if ($report->option('workdays_only', true) && ! $this->isWorkingTime($now)) {
            return null;
        }

        $since = $now->subDays((int) $report->option('days', 10));
        $max = (int) $report->option('max_hints', 1);
        $testHeader = (bool) $report->option('test_header', false);

        /** @var Collection<int, Collection<int, array<string, mixed>>> $perRule підказки по всіх менеджерах окремо для кожного правила, найсвіжіші заявки першими */
        $perRule = collect($this->rules($since, $now))
            ->map(fn (array $hints) => collect($hints)->sortByDesc(fn (array $h) => $h['lead']->created_at)->values());

        if ($report->option('scope') === 'all' || $user->hasAnyRole(self::SUPERVISOR_ROLES)) {
            return $this->buildForSupervisor($user, $perRule, $max, $testHeader);
        }

        // Менеджеру: окреме повідомлення на кожне правило (по $max заявок), привітання лише в першому.
        $messages = [];
        foreach ($perRule as $ruleHints) {
            $hints = $ruleHints->filter(fn (array $h) => (int) $h['lead']->manager_id === $user->id)->take($max)->values();
            if ($hints->isNotEmpty()) {
                $messages[] = $this->buildForManager($user, $hints, $testHeader, greeting: $messages === []);
            }
        }

        return $messages ? ['messages' => $messages] : null;
    }

    /** Одне повідомлення менеджеру: вітання, блоки підказок (картка заявки, проблема, дія), кнопки. */
    private function buildForManager(User $user, Collection $hints, bool $testHeader, bool $greeting): array
    {
        $lines = [];

        // ТИМЧАСОВО (на час тестування): зверху вказуємо, для якого менеджера це повідомлення (option test_header).
        if ($testHeader) {
            $lines[] = '🧪 <i>Тест · для менеджера: '.e((string) $user->name).'</i>';
            $lines[] = '';
        }

        if ($greeting) {
            // Звернення в кличному відмінку («Ірино»); якщо ім'я незвичне, просто «Привіт!».
            $name = $this->vocative($this->firstName($user));
            $lines[] = '👋 <b>Привіт'.($name ? ', '.e($name) : '').'!</b> Я тут, щоб допомогти тобі із заявками.';
            $lines[] = '';
            $lines[] = $hints->count() === 1 ? 'Переглянув твою заявку:' : 'Переглянув твої заявки:';
        } else {
            // Друге й наступні повідомлення приходять одразу після першого: без повторного привітання.
            $lines[] = $hints->count() === 1 ? 'І ще одна заявка:' : 'І ще заявки:';
        }

        foreach ($hints as $h) {
            $lines[] = '';
            $lines[] = $h['card']."\n\n".$h['problem']."\n\n".$h['action'];
        }

        $lines[] = '';
        $lines[] = $hints->contains(fn (array $h) => $h['reminder_button'] ?? false)
            ? 'Кнопки нижче: додати нагадування або відкрити заявку 👇'
            : ($hints->count() === 1 ? 'Кнопка нижче відкриває заявку 👇' : 'Кнопки нижче відкривають заявки 👇');

        return $this->message($lines, $hints, withReminderButton: true);
    }

    /**
     * Керівнику: окреме повідомлення на кожного менеджера, в якого є підказки. Без дії для менеджера (керівник
     * лише бачить проблему) і без кнопки «Додати нагадування».
     *
     * @return array<string, mixed>|null
     */
    private function buildForSupervisor(User $supervisor, Collection $perRule, int $max, bool $testHeader): ?array
    {
        $messages = [];

        // На кожного менеджера: по $max заявок з кожного правила (те саме, що отримала б сама менеджер), правила по черзі.
        $byManager = [];
        foreach ($perRule as $ruleHints) {
            foreach ($ruleHints->filter(fn (array $h) => $h['lead']->manager_id)->groupBy(fn (array $h) => $h['lead']->manager_id) as $managerId => $g) {
                $byManager[$managerId] = array_merge($byManager[$managerId] ?? [], $g->take($max)->all());
            }
        }

        $groups = collect($byManager)
            ->map(fn (array $hints) => collect($hints)->values())
            ->sortBy(fn (Collection $g) => (string) $g->first()['lead']->manager?->name);

        if ($groups->isEmpty()) {
            return null;
        }

        // Розмовний формат для керівника (рішення власника 17.12.2026): привітання, далі окреме повідомлення на кожного
        // менеджера (ім'я, що не так, що менеджеру вже написано, кнопки). Той самий стиль, що в RestorationStatusReport.
        $head = $testHeader ? ['🧪 <i>Тест · для керівника: '.e((string) $supervisor->name).'</i>', ''] : [];
        $name = $this->vocative($this->firstName($supervisor));
        $messages[] = [
            'text' => implode("\n", array_merge($head, [
                '👋 <b>Привіт'.($name ? ', '.e($name) : '').'!</b>',
                '',
                'Переглянув заявки менеджерів і помітив, де потрібна увага. Нижче по кожному менеджеру.',
            ])),
            'keyboard' => [],
            'no_tracking' => true,
        ];

        foreach ($groups as $hints) {
            $manager = $hints->first()['lead']->manager;

            $lines = $head;
            $lines[] = '👥 <b>'.e($this->displayName($manager)).'</b>';
            $lines[] = '';
            $lines[] = $hints->count() === 1 ? 'Помітив по її заявці:' : 'Помітив по її заявках:';

            foreach ($hints as $h) {
                $lines[] = '';
                $lines[] = $h['card']."\n\n".($h['supervisor_text'] ?? $h['problem']);
            }

            $lines[] = '';
            $lines[] = 'Їй я вже написав про це.';
            $lines[] = '';
            $lines[] = $hints->count() === 1 ? 'Кнопка відкриває заявку 👇' : 'Кнопки відкривають заявки 👇';

            $messages[] = $this->message($lines, $hints, withReminderButton: false);
        }

        return $messages ? ['messages' => $messages] : null;
    }

    /**
     * Текст і кнопки повідомлення. Посилання формує CrmLinks: зараз вони ведуть у СТАРУ CRM (менеджери працюють там),
     * після переходу на нову ERM змінюється лише CrmLinks (див. коментарі в ньому), цей клас лишається як є
     * (крім id: у новій ERM замість $lead->legacy_id потрібен $lead->id). Кнопка «Додати нагадування» теж через CrmLinks.
     * Покрокова інструкція переходу: docs/modules/ai-assistant.md, розділ «Перехід менеджерів на нову ERM».
     * no_tracking: посилання прямі, без обліку натискань через /tg/go (рішення власника 17.12.2026).
     *
     * @param  array<int, string>  $lines
     * @return array{text: string, keyboard: array, no_tracking: bool}
     */
    private function message(array $lines, Collection $hints, bool $withReminderButton): array
    {
        $keyboard = $hints->map(function (array $h) use ($withReminderButton) {
            $lead = $h['lead'];
            $legacyId = (int) ($lead->legacy_id ?? $lead->id);
            $leadButton = [
                'text' => $lead->created_at->format('d.m').' · #'.$lead->id.' · '.mb_strimwidth($lead->client?->full_name ?? 'Без імені', 0, 24, '…'),
                'url' => CrmLinks::lead($legacyId),
            ];

            // Спершу «Додати нагадування» (головна дія), потім перегляд заявки.
            return ($withReminderButton && ($h['reminder_button'] ?? false))
                ? [['text' => '➕ Додати нагадування', 'url' => CrmLinks::leadAddReminder($legacyId)], $leadButton]
                : [$leadButton];
        })->all();

        return ['text' => implode("\n", $lines), 'keyboard' => $keyboard, 'no_tracking' => true];
    }

    /**
     * Правила підказок по ВСІХ менеджерах. Кожне повертає масив підказок:
     * ['lead' => Lead, 'card' => картка заявки, 'problem' => що не так, 'action' => що зробити, 'reminder_button' => bool].
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function rules(CarbonImmutable $since, CarbonImmutable $now): array
    {
        return [
            $this->forLaterWithoutReminder($since),
            $this->canceledWithoutEnoughCalls($since, $now),
        ];
    }

    /**
     * Правило 1: статус «На потім», але в заявки немає жодного невиконаного нагадування.
     * «На потім» у новій ERM поки не окремий етап, тому береться старий статус (legacy_status = for_later).
     * Дата заявки: created_at (дати зміни статусу в базі немає, updated_at перезаписує синхронізація).
     *
     * @return array<int, array<string, mixed>>
     */
    private function forLaterWithoutReminder(CarbonImmutable $since): array
    {
        return $this->leads()
            ->where('status', 'open')
            ->where('legacy_status', 'for_later')
            ->where('created_at', '>=', $since)
            ->whereDoesntHave('reminders', fn ($q) => $q->where('is_completed', false))
            ->get()
            ->map(fn (Lead $l) => [
                'lead' => $l,
                'reminder_button' => true,
                'card' => $this->card($l),
                // Суть проблеми окремим виділеним рядком (ключове), дія, яку треба виконати, наступним абзацом.
                'problem' => '🕒 <b>'.self::FOR_LATER_PROBLEM.'</b>',
                'action' => $this->pick($l, self::FOR_LATER_ACTIONS),
            ])
            ->all();
    }

    /**
     * Правило 2: заявка «Скасовано», але менеджер не додзвонився як слід (умови в коментарі до CANCELED_PROBLEM).
     * Дата заявки: created_at (див. правило 1). Час дзвінків і $now в одній системі (UTC), як у binotel_calls.
     *
     * @return array<int, array<string, mixed>>
     */
    private function canceledWithoutEnoughCalls(CarbonImmutable $since, CarbonImmutable $now): array
    {
        $leads = $this->leads()
            ->where('legacy_status', 'canceled')
            ->where('created_at', '>=', $since)
            ->get();

        $keys = $leads->mapWithKeys(fn (Lead $l) => [$l->id => $this->phoneKey($l->client?->phone)])->filter();
        if ($keys->isEmpty()) {
            return [];
        }

        $callsByKey = BinotelCall::query()
            ->whereIn('phone_key', $keys->unique()->values())
            ->where('started_at', '>=', $since->subHours(self::CANCELED_LOOKBACK_HOURS))
            ->orderBy('started_at')
            ->get(['phone_key', 'direction', 'disposition', 'started_at', 'wait_seconds', 'talk_seconds'])
            ->groupBy('phone_key');

        $hints = [];

        foreach ($leads as $l) {
            $key = $keys[$l->id] ?? null;
            if (! $key) {
                continue; // немає телефону клієнта: перевірити нічого
            }

            $calls = ($callsByKey[$key] ?? collect())
                ->filter(fn ($c) => $c->started_at >= $l->created_at->toImmutable()->subHours(self::CANCELED_LOOKBACK_HOURS));

            if ($calls->contains(fn ($c) => (int) $c->talk_seconds >= self::CONVERSATION_SECONDS)) {
                continue; // розмова була
            }

            $outs = $calls->where('direction', 'out')->values();
            // Повноцінна спроба: клієнт міг відповісти (відповів, або дзвонило достатньо довго). Скинуті раніше не рахуються.
            $real = $outs->reject(fn ($c) => $c->disposition === 'CANCEL' && (int) $c->wait_seconds < self::CANCELED_MIN_RING_SECONDS)->values();
            $span = $real->count() >= 2 ? (int) abs($real->first()->started_at->diffInMinutes($real->last()->started_at)) : 0;

            if ($real->count() >= self::CANCELED_MIN_CALLS && $span >= self::CANCELED_MIN_SPAN_MINUTES) {
                continue; // спроб достатньо
            }

            // Ще зарано нагадувати: від першої повноцінної спроби не минуло 6 годин, передзвонити за правилом поки не можна.
            if ($real->isNotEmpty() && $now->lt($real->first()->started_at->toImmutable()->addMinutes(self::CANCELED_MIN_SPAN_MINUTES))) {
                continue;
            }

            $kind = match (true) {
                $outs->isEmpty() => 'none',
                $real->isEmpty() => 'short',
                $real->count() === 1 => 'one',
                default => 'few',
            };

            $hints[] = [
                'lead' => $l,
                'reminder_button' => false,
                'card' => $this->card($l),
                'problem' => self::CANCELED_PROBLEM,
                'action' => $this->pick($l, self::CANCELED_ACTIONS[$kind]),
                'supervisor_text' => '❌ <b>Заявку скасовано без розмови з клієнтом.</b>'."\n".$this->canceledFacts($outs->count(), $real->count(), $span),
            ];
        }

        return $hints;
    }

    /** Факти для керівника (їй цифри можна): скільки було дзвінків, скільки з них надто коротких, який проміжок. */
    private function canceledFacts(int $outCount, int $realCount, int $spanMinutes): string
    {
        if ($outCount === 0) {
            return 'Дзвінків менеджера цьому клієнту в Binotel немає.';
        }

        $short = $outCount - $realCount;

        return 'Дзвінків менеджера: '.$outCount
            .($short > 0 ? ', з них надто коротких: '.$short : '')
            .($realCount >= 2 ? ', між першим і останнім повноцінним '.$this->duration($spanMinutes) : '').'.';
    }

    /** 5 → «5 хв», 154 → «2 год 34 хв», 120 → «2 год». */
    private function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' хв';
        }

        return intdiv($minutes, 60).' год'.($minutes % 60 ? ' '.($minutes % 60).' хв' : '');
    }

    /** Ключ номера як у binotel_calls.phone_key: останні 9 цифр. */
    private function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /** Спільне для всіх звітів помічника (RestorationStatusReport теж бере заявки звідси). Заявки, з якими працюють усі правила: закріплені за менеджером, без пропущених типів замовлення (IGNORED_SERVICE_TYPES). */
    public function leads(): \Illuminate\Database\Eloquent\Builder
    {
        return Lead::query()
            ->with(['client', 'manager'])
            ->whereHas('manager', fn ($q) => $q->where('is_active', true))
            ->whereDoesntHave('serviceTypes', fn ($q) => $q->whereIn('name', self::IGNORED_SERVICE_TYPES));
    }

    /** Коротка довідка про заявку, щоб швидко згадати: номер, ім'я клієнта, адреса (рядка адреси немає, якщо адреси немає). */
    private function card(Lead $l): string
    {
        $card = ['📋 <b>Заявка #'.$l->id.'</b>'];
        if (filled($l->client?->full_name)) {
            $card[] = '👤 '.e($l->client->full_name);
        }
        if (filled($l->site_address)) {
            $card[] = '📍 '.e($l->site_address);
        }

        return implode("\n", $card);
    }

    /**
     * Імітація «живого» ШІ (рівень 1): кілька формулювань. Варіант береться від номера заявки, тож для тієї самої
     * заявки текст щоразу однаковий, а в різних заявок різний.
     *
     * @param  array<int, string>  $variants
     */
    private function pick(Lead $l, array $variants): string
    {
        return $variants[$l->id % count($variants)];
    }

    /** Чи зараз робочий час компанії (графік вище, київський час, межі включно). */
    public function isWorkingTime(CarbonImmutable $now): bool
    {
        $kyiv = $now->setTimezone(self::WORK_TIMEZONE);
        $endHour = self::WORK_END_HOUR[$kyiv->dayOfWeekIso] ?? null;
        if ($endHour === null) {
            return false;
        }

        $minutes = $kyiv->hour * 60 + $kyiv->minute;

        return $minutes >= self::WORK_START_HOUR * 60 && $minutes <= $endHour * 60;
    }

    /**
     * Кличний відмінок жіночого імені: Ірина → Ірино, Анна → Анно, Олена → Олено, Наталя → Наталю, Марія → Маріє.
     * Інші імена (чоловічі, незвичні): null, тоді вітання без імені, щоб не помилитись.
     */
    public function vocative(?string $name): ?string
    {
        if (! $name) {
            return null;
        }

        return match (true) {
            str_ends_with($name, 'ія') => mb_substr($name, 0, -1).'є',
            str_ends_with($name, 'а') => mb_substr($name, 0, -1).'о',
            str_ends_with($name, 'я') => mb_substr($name, 0, -1).'ю',
            default => null,
        };
    }

    public function firstName(User $user): ?string
    {
        // У базі часто «Прізвище Ім'я По батькові» одним рядком у name.
        $parts = preg_split('/\s+/', trim((string) $user->name)) ?: [];

        return $parts[1] ?? ($parts[0] ?? null);
    }

    /** «Ірина Смірнова» (ім'я та прізвище) із «Смірнова Ірина Василівна». */
    public function displayName(?User $user): string
    {
        $parts = preg_split('/\s+/', trim((string) $user?->name)) ?: [];

        return count($parts) >= 2 ? $parts[1].' '.$parts[0] : (string) ($parts[0] ?? 'Без імені');
    }
}
