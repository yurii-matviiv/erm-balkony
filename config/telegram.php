<?php

/*
 * Telegram-бот ERM (безінтерфейсний модуль). Той самий бот, що раніше відправляв заявки з сайту.
 * Токен і чат — лише в .env (у git і в документах не писати). Документація: docs/modules/telegram.md.
 */
return [
    // Жоден звіт у Telegram не бере дані, старші за стільки днів (рішення власника 25.12.2026). Коротші періоди звітів лишаються.
    'reports_max_days' => 90,

    // Головний вимикач. Поки false, TelegramSender нічого не відправляє (локально за замовчуванням вимкнено).
    'enabled' => (bool) env('TELEGRAM_ENABLED', false),

    'token' => env('TELEGRAM_BOT_TOKEN'),

    // Окремий бот «Помічник БТВ» (@btv_assistant_bot): завдання й підтвердження менеджерам. Не плутати з ботом заявок.
    'tasks_token' => env('TELEGRAM_TASKS_BOT_TOKEN'),

    // Ключ, яким стара CRM звертається до ERM (адрес статусу Telegram менеджера). Лише в .env, на обох боках однаковий.
    'legacy_api_key' => env('TELEGRAM_LEGACY_API_KEY'),

    // Зчитування відповідей бота (Start) за розкладом. Лише на хостингу: локальна копія з тим самим токеном
    // «вкрала» б відповіді в хостингу. Змінити можна змінною TELEGRAM_POLL_ALLOWED.
    'poll_allowed' => (bool) env('TELEGRAM_POLL_ALLOWED', env('APP_ENV') === 'production'),

    // Вебхук бота «Помічник БТВ»: Telegram сам одразу стукає на /api/telegram/tasks-webhook (замість опитування getUpdates).
    // Секрет перевіряється в заголовку X-Telegram-Bot-Api-Secret-Token. Задається лише на хостингу; порожній = вебхук вимкнено
    // (працює опитування). Підключення: php artisan telegram:webhook set. Документація: docs/modules/telegram.md.
    'tasks_webhook_secret' => env('TELEGRAM_TASKS_WEBHOOK_SECRET'),

    // Розсилка звітів зі сторінки «Звіти в Telegram» (reports:dispatch). Лише на хостингу, щоб локальна копія не дублювала.
    'reports_allowed' => (bool) env('TELEGRAM_REPORTS_ALLOWED', env('APP_ENV') === 'production'),

    // Посилання на заявки в повідомленнях АІ-помічника ведуть у стару CRM, поки менеджери працюють там (App\Support\CrmLinks).
    'legacy_crm_url' => env('TELEGRAM_LEGACY_CRM_URL', 'https://erm.xn----7sbbb0cbercgc8m.kiev.ua'),

    // Облік натискань (/tg/go) завжди на хостингу нової ERM, навіть для тестів з локальної копії (локальна адреса з телефона не відкривається).
    'tracking_url' => env('TELEGRAM_TRACKING_URL', 'https://erm.balkony-vikna.kyiv.ua'),

    // Чат за замовчуванням (група менеджерів/контрольний чат), якщо чат не вказано явно.
    'default_chat' => env('TELEGRAM_DEFAULT_CHAT_ID'),

    // Таймаут запиту до api.telegram.org, секунди.
    'timeout' => (int) env('TELEGRAM_TIMEOUT', 5),
];
