<?php

/*
 | Offline conversions CRM -> Google Ads (Data Manager API).
 | Runtime switches (mode, buffer) live in app_settings, see ConversionSettings.
 */
return [
    // Minutes a planned conversion waits before sending (default; override in app_settings).
    'buffer_minutes' => 50,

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

    'batch_size' => 200,
    'max_attempts' => 5,

    // Events per Data Manager request. 1 = requestStatus is exact per event (recommended).
    'events_per_request' => 1,
];
