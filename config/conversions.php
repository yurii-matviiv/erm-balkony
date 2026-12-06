<?php

/*
 | Offline conversions CRM -> Google Ads (Data Manager API).
 | Runtime switches (mode, buffer) live in app_settings, see ConversionSettings.
 */
return [
    // Minutes a planned conversion waits before sending (default; override in app_settings).
    'buffer_minutes' => 50,

    // ПРЕДОХОРОНЕЦЬ: звернення до Google (відправка конверсій, перевірка статусів, Customer Match) дозволені лише на
    // продакшені (APP_ENV=production, як і запис у стару CRM). Локально, у тесті, нічого не йде в Google, хоч би
    // режим у налаштуваннях стояв «Бойовий». Примусово змінити: CONVERSIONS_GOOGLE_ALLOWED=true|false в .env.
    'google_calls_allowed' => (bool) env('CONVERSIONS_GOOGLE_ALLOWED', env('APP_ENV') === 'production'),

    // Вікна відправки (час за Києвом). Конверсія чекає найближчого вікна: заявка за день встигає
    // заповнитися, а в Google все йде разом, у межах доби. Остання година закриває день: що з'явилося
    // після неї — іде у перше вікно наступного дня. Порожній список = старий режим «буфер N хвилин».
    // Перемикається без коду: «Конверсії Google Ads → Режим» або `php artisan conversions:mode --windows=...`.
    // Усі години мають збігатися із сіткою планувальника (кожні 15 хв: :00 :15 :30 :45).
    'send_windows' => ['19:00', '21:00', '23:45'],

    // Тип послуги, що позначає «Рекламацію» (звернення щодо вже встановлених вікон): конверсія не шлеться.
    // (Раніше тут був список junk_statuses зі старих статусів; тепер рішення за stage/status, див. ConversionPlanner.)
    'complaint_service_type' => 'Рекламація',

    // lead.source -> Google Ads conversion action id (same actions the old CRM used).
    'qualified_actions' => [
        'site' => '7061497668',  // form_callback_offline
        'call' => '7061474595',  // binotel_ct_call_received_offline
    ],

    // Conversion action for actual sales (new UPLOAD_CLICKS action, created in Google Ads).
    // Empty = sale events are not created.
    'sale_action_id' => env('CONVERSIONS_SALE_ACTION_ID'),

    'currency' => 'UAH',
    'timezone' => 'Europe/Kyiv',

    // Google click lookback of the actions is 90 days.
    'lookback_days' => 90,

    // Value of a qualified lead = expected revenue by service type (UAH),
    // see claude/conversion-value-analysis-2026-10-20.md. Highest of the lead's types wins.
    'default_value' => 5000,
    'weights' => [
        'Вікна' => 8800,
        'Балкони' => 11700,
        'Вікна в котеджі' => 12500,
        'Балкон з виносом' => 15400,
        'Обшивка балкона' => 4500,
        'Ремонт вікон' => 8700,
        'Заміна склопакета' => 6900,
        'Балкон під ключ' => 20900,
    ],

    // Pre-send gclid check (ClickIdResolver). Switch on/off: app_settings.conversions_binotel_check.
    'gclid_check' => [
        // Qualified leads with these lead.source wait for a late gclid; others are checked once and sent.
        'wait_sources' => ['call'],
        // Hour (Kyiv time) when waiting ends and the event is sent anyway (hashed phone/email only).
        // Діє лише коли вікна відправки вимкнені; з вікнами очікування закінчується в останньому вікні дня.
        'deadline_hour' => 23,
        // How often a waiting row is re-checked in Binotel (the scheduler runs every 15 minutes).
        'recheck_minutes' => 60,
        // Window around the lead's creation time in which a Binotel call counts as "its" call.
        'days_before' => 3,
        'hours_after' => 48,
    ],

    // Повторна заявка (RepeatLeadSourceInheritor): якщо в клієнта є ВІДКРИТА заявка не старша за N днів,
    // менеджер після створення нової бачить підказку «продовжити в наявній?».
    'repeat_lead' => [
        'open_notice_days' => 30,
    ],

    // Щоденний звіт у Telegram (conversions:report). Вмикається лише на хостингу: CONVERSIONS_REPORT_ENABLED=true
    // в .env, щоб локальна копія не дублювала звіт. Час запуску в routes/console.php (21:05 і 09:00 за Осло).
    'report' => [
        'enabled' => (bool) env('CONVERSIONS_REPORT_ENABLED', false),
        // Звіт іде ОСОБИСТО власнику через бот Claude (@claude_notification_btv_bot, інструкція «Інструменти підключення»
        // → services/telegram-claude-bot.md), а НЕ ботом менеджерів. Токен і чат лише в .env (на хостингу вручну).
        // Без обох значень звіт не відправляється (у групу менеджерів не падає).
        'bot_token' => env('CONVERSIONS_REPORT_BOT_TOKEN'),
        // Кілька отримувачів через кому (власник, помічник). Кожен спершу натискає Start у боті.
        'chat_id' => env('CONVERSIONS_REPORT_CHAT_ID'),
        // За скільки днів рахувати заявки, що висять у «Новий» (конверсію не відправлено). Вікно ковзне: від «зараз» назад.
        'new_days' => (int) env('CONVERSIONS_REPORT_NEW_DAYS', 10),
        // Кнопки-посилання на заявки ведуть сюди (на хостингу, не на локальну копію).
        'erm_url' => env('CONVERSIONS_REPORT_ERM_URL', 'https://erm.balkony-vikna.kyiv.ua'),
        'max_buttons' => 30,
        // Копія звіту працівникам ERM (помічник власника) особисто в бот ERM «Помічник БТВ» (telegram.tasks_token),
        // на users.telegram_chat_id (підключення на сторінці «Підтвердження менеджерів»). id користувачів ERM через кому.
        'user_ids' => env('CONVERSIONS_REPORT_USER_IDS', ''),
    ],

    'batch_size' => 200,
    'max_attempts' => 5,

    // Events per Data Manager request. 1 = requestStatus is exact per event (recommended).
    'events_per_request' => 1,
];
