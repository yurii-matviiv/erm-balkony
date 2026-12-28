<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

// Root: a logged-in user goes to the panel of their active role (managers →
// /manager, everyone else → /admin, see config/panels.php); guests to the
// manager login (the majority of users). /admin/login keeps working for admins,
// and RedirectToRolePanel sends anyone to the right panel after login.
Route::get('/', function () {
    return auth()->check()
        ? redirect(\App\Support\RolePanels::homeUrl(\App\Support\RolePanels::idForUser(auth()->user())))
        : redirect('/manager/login');
});

// ── Публічна форма набору персоналу (Instagram-реклама тощо) ─────────────
// Без логіну: кандидат переходить сюди прямо з рекламного оголошення.
// Одна форма на одну вакансію (Vacancy.slug), щоб кожна рекламна кампанія
// вела прямо на потрібну вакансію без додаткового вибору кандидатом.
//
// Кожен GET одразу логується як "перегляд" (VacancyFormController::show),
// незалежно від того, чи людина щось заповнить — саме це дає окрему
// аналітику "скільки разів відкрили форму / з якого джерела", а не лише
// підрахунок вже поданих заявок. POST обмежено `throttle`, бо форма
// публічна і без CAPTCHA (захист від автоматичного заповнення — honeypot-
// поле всередині контролера/форми).
//
// Задумано так, щоб у майбутньому перед формою можна було додати окрему
// сторінку-оголошення (умови вакансії + кнопка "Перейти до форми") —
// вона вестиме саме на /vacancy/{slug}, цей контролер міняти не доведеться.
// Натискання посилань у повідомленнях АІ-помічника (облік активності, App\Services\Telegram\BotActivity).
Route::get('/tg/go', \App\Http\Controllers\TelegramGoController::class)->name('tg.go');

Route::get('/vacancy/{slug}', [\App\Http\Controllers\Public\VacancyFormController::class, 'show'])
    ->name('vacancy-form.show');

Route::post('/vacancy/{slug}', [\App\Http\Controllers\Public\VacancyFormController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('vacancy-form.store');

Route::get('/vacancy/{slug}/thanks', [\App\Http\Controllers\Public\VacancyFormController::class, 'thanks'])
    ->name('vacancy-form.thanks');

// ── Developer tools — super_admin only ────────────────────────────────────
// Clears all caches that can cause stale UI during development.
// Protected by auth + role check; not exposed in production without login.
Route::post('/dev/clear-cache', function () {
    if (! auth()->check() || auth()->user()->getActiveRoleName() !== 'super_admin') {
        abort(403);
    }

    $results = [];

    foreach ([
        'cache:clear'  => 'Кеш додатку',
        'view:clear'   => 'Шаблони (Blade)',
        'config:clear' => 'Конфігурація',
        'route:clear'  => 'Маршрути',
        'event:clear'  => 'Події',
    ] as $command => $label) {
        try {
            Artisan::call($command);
            $results[] = "✓ {$label}";
        } catch (\Throwable $e) {
            $results[] = "✗ {$label}: " . $e->getMessage();
        }
    }

    return response()->json([
        'ok'      => true,
        'cleared' => $results,
    ]);
})->middleware(['web', 'auth'])->name('dev.clear-cache');

// ── Lead export for the marketing agency ─────────────────────────────────
// Streamed CSV download behind the "Експорт лідів" Filament page. Both
// endpoints re-check the `View:LeadExport` permission inside the
// controller (NOT via `can:` middleware — the ":" in the permission name
// collides with the middleware parameter separator). `auth` middleware
// here only provides the redirect-to-login behaviour for guests.
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/lead-export', [\App\Http\Controllers\Exports\LeadExportController::class, 'page'])
        ->name('lead-export.page');

    Route::get('/lead-export/csv', [\App\Http\Controllers\Exports\LeadExportController::class, 'export'])
        ->name('lead-export.csv');
});

// ── Montage calendar events API ───────────────────────────────────────────
// Returns orders with montage_date as FullCalendar-compatible JSON events.
// Усі ролі бачать повний графік (як у старій CRM).
// Path is deliberately OUTSIDE any panel prefix (/admin, /manager): the calendar
// page now lives in both panels and fetches this one URL.
Route::get('/internal/montage-events', function () {
    $user = auth()->user();
    $role = $user?->getActiveRoleName();

    $start = request('start'); // ISO date from FullCalendar
    $end   = request('end');

    // Deterministic colors per installer — same palette used client-side
    $colors = [
        '#3b82f6', '#ef4444', '#10b981', '#f59e0b', '#8b5cf6',
        '#ec4899', '#06b6d4', '#f97316', '#6366f1', '#14b8a6',
        '#f43f5e', '#a855f7', '#0ea5e9', '#84cc16', '#eab308',
    ];
    // Colors where white text is unreadable — use dark text instead
    $needsDarkText = ['#f59e0b', '#84cc16', '#eab308'];

    $stageLabels = \App\Models\Order::stageOptions();

    $query = \App\Models\Order::query()
        ->with(['client', 'installer', 'manager', 'surveyor'])
        ->whereNotNull('montage_date')
        ->where('status', '!=', 'cancelled');

    // Як у старій CRM: графік монтажів показує всі замовлення всім ролям (рішення користувача 13.12.2026).

    if ($start) {
        $query->where('montage_date', '>=', substr($start, 0, 10));
    }
    if ($end) {
        $query->where('montage_date', '<=', substr($end, 0, 10));
    }

    // Edit links must point into the panel of the viewer's role (/manager/... or /admin/...).
    $panelId = \App\Support\RolePanels::idForUser($user);

    $events = $query->get()->flatMap(function (\App\Models\Order $order) use ($colors, $needsDarkText, $stageLabels, $panelId) {
        $installerId  = (int) ($order->installer_id ?? 0);
        $bgColor      = $installerId ? $colors[$installerId % count($colors)] : '#94a3b8';
        $textColor    = in_array($bgColor, $needsDarkText) ? '#1f2937' : '#ffffff';

        $baseProps = [
            'orderId'       => $order->id,
            'address'       => $order->address ?? '—',
            'clientName'    => $order->client?->full_name ?? '—',
            'clientPhone'   => $order->client?->phone ?? '',
            'installerName' => $order->installer?->name ?? 'Без монтажника',
            'surveyorName'  => $order->surveyor?->name ?? '—',
            'managerName'   => $order->manager?->name ?? '—',
            'installerId'   => $order->installer_id,
            'totalPrice'    => $order->total_price
                ? number_format((float) $order->total_price, 0, '', ' ') . ' грн'
                : '—',
            'stageLabel'    => $stageLabels[$order->stage] ?? $order->stage,
            'editUrl'       => \App\Filament\Resources\OrderResource::getUrl('edit', ['record' => $order], panel: $panelId),
        ];

        $rows = [];

        // Primary montage_date
        $dateFormatted = \Carbon\Carbon::parse($order->montage_date)->format('Y-m-d');
        $rows[] = [
            'id'              => 'order-' . $order->id,
            'title'           => $order->address ?? 'Замовлення #' . $order->id,
            'start'           => $dateFormatted,
            'backgroundColor' => $bgColor,
            'borderColor'     => $bgColor,
            'textColor'       => $textColor,
            'extendedProps'   => array_merge($baseProps, [
                'montageDate' => \Carbon\Carbon::parse($order->montage_date)->format('d.m.Y'),
            ]),
        ];

        // Extra montage dates (montage_date_2, _3, _4)
        foreach ([2, 3, 4] as $n) {
            $field = "montage_date_{$n}";
            if (! empty($order->$field)) {
                $extraDate = \Carbon\Carbon::parse($order->$field)->format('Y-m-d');
                $rows[] = [
                    'id'              => "order-{$order->id}-{$n}",
                    'title'           => $order->address ?? 'Замовлення #' . $order->id,
                    'start'           => $extraDate,
                    'backgroundColor' => $bgColor,
                    'borderColor'     => $bgColor,
                    'textColor'       => $textColor,
                    'extendedProps'   => array_merge($baseProps, [
                        'montageDate' => \Carbon\Carbon::parse($order->$field)->format('d.m.Y'),
                    ]),
                ];
            }
        }

        return $rows;
    });

    return response()->json(array_values($events->all()));
})->middleware(['web', 'auth'])->name('api.montage-events');

// Web Push subscriptions (reminders page): the logged-in user registers / removes
// this browser. See docs/SCHEDULER.md.
Route::middleware('auth')->group(function () {
    Route::post('/push/subscribe', [\App\Http\Controllers\PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::delete('/push/subscribe', [\App\Http\Controllers\PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
});

// ── «Увійти як користувач»: повернення у свій акаунт ───────────────────────
// Вхід під користувачем стартує з Filament-дії (App\Filament\Actions\ImpersonateAction);
// повернення — POST із банера внизу екрана (CSRF-захищений).
Route::get('/impersonate/{user}/start', function (\Illuminate\Http\Request $request, \App\Models\User $user) {
    // Підписане посилання з Filament-дії; діє хвилину і лише для того, хто його створив.
    abort_unless((int) $request->query('actor') === (int) auth()->id(), 403);

    \App\Services\Impersonation\Impersonator::start(auth()->user(), $user);

    return redirect()->to(\App\Support\RolePanels::homeUrl(\App\Support\RolePanels::idForUser($user)));
})->middleware(['auth', 'signed'])->name('impersonate.start');

Route::post('/impersonate/leave', function (\Illuminate\Http\Request $request) {
    \Illuminate\Support\Facades\Log::info('impersonation.leave.request', [
        'user_id' => auth()->id(),
        'has_impersonator' => \App\Services\Impersonation\Impersonator::active(),
        'host' => $request->getHost(),
    ]);

    $actor = \App\Services\Impersonation\Impersonator::leave();

    return redirect()->to(
        $actor
            ? \App\Support\RolePanels::homeUrl(\App\Support\RolePanels::idForUser($actor))
            : url('/')
    );
})->middleware('auth')->name('impersonate.leave');

// ── Стара CRM питає, чи підключений Telegram у менеджера (лише читання, ключ X-Api-Key) ──
Route::get('/api/legacy/telegram-status', \App\Http\Controllers\LegacyTelegramStatusController::class)
    ->middleware('throttle:120,1')
    ->name('legacy.telegram-status');

// ── Стара CRM читає зарахування еквайрингу Monobank (лише читання, той самий ключ X-Api-Key) ──
Route::get('/api/legacy/monobank-acquiring', \App\Http\Controllers\LegacyMonobankAcquiringController::class)
    ->middleware('throttle:120,1')
    ->name('legacy.monobank-acquiring');

// ── Вебхук бота «Помічник БТВ» (Telegram → ERM, секрет у заголовку; без CSRF, див. bootstrap/app.php) ──
Route::post('/api/telegram/tasks-webhook', \App\Http\Controllers\TelegramTasksWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('telegram.tasks-webhook');
