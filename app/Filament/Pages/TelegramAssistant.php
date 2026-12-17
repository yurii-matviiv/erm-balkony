<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TelegramReportResource;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportDispatcher;
use App\Services\Reports\Types\ManagerHintsReport;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Telegram»: короткий опис того, що робить бот. Кожне правило підказок менеджеру
 * окремим блоком (що перевіряє, що напише, кому й коли). Без налаштувань: кому й коли надсилати міняється на сторінці
 * «Звіти в Telegram». Єдина дія: тест, що надсилає підказку лише тому, хто натиснув. docs/modules/ai-assistant.md
 * Нове правило помічника: запис у ManagerHintsReport::catalog() (блок з'явиться тут сам).
 */
class TelegramAssistant extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'Помічник по заявках';

    protected static ?string $title = 'Помічник по заявках';

    protected static ?string $slug = 'telegram-assistant';

    // Відкривається зі сторінки «Telegram» (TelegramHub), у бічному меню окремого пункту немає.
    protected static bool $shouldRegisterNavigation = false;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.pages.telegram-assistant';

    /** Доступ такий самий, як до «Звіти в Telegram»: помічник — це розсилка звітів із цієї ж сторінки. */
    public static function canAccess(): bool
    {
        return TelegramReportResource::canViewAny();
    }

    public function getBreadcrumbs(): array
    {
        return [TelegramHub::getUrl() => 'Telegram', '' => 'Помічник по заявках'];
    }

    /** Звіт «підказки по заявках» (налаштування кому й коли беруться з нього). */
    private function report(): ?TelegramReport
    {
        return TelegramReport::query()->where('type', 'manager_hints')->first();
    }

    /** Дані для блоків: опис правил із коду + кому, коли, скільки (з налаштувань звіту). */
    public function rules(): array
    {
        $report = $this->report();
        $days = (int) ($report?->option('days', 10) ?? 10);

        return array_map(fn (array $r) => $r + ['days' => $days], ManagerHintsReport::catalog());
    }

    /** Загальна довідка про розсилку: стан, одержувачі, час, ліміти. */
    public function delivery(): array
    {
        $report = $this->report();

        return [
            'enabled' => (bool) $report?->enabled,
            'positions' => $report ? $report->positions()->pluck('name')->all() : [],
            'times' => $report ? implode(', ', (array) $report->times).' ('.($report->timezone ?: 'Europe/Kyiv').')' : '—',
            'max_hints' => (int) ($report?->option('max_hints', 1) ?? 1),
            'workdays_only' => (bool) ($report?->option('workdays_only', true) ?? true),
        ];
    }

    /** Тест: підказка так, як її бачить обраний менеджер (або керівник), надсилається лише тому, хто натиснув. */
    public function sendTestAction(): Action
    {
        return Action::make('sendTest')
            ->label('Надіслати тест мені')
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->modalHeading('Надіслати тест собі в Telegram')
            ->modalDescription('Повідомлення прийде лише тобі, менеджеру нічого не надсилається. Зверху буде рядок «Тест · для менеджера».')
            ->modalSubmitActionLabel('Надіслати')
            ->modalCancelActionLabel('Скасувати')
            ->schema([
                Select::make('as')
                    ->label('Як це бачить')
                    ->options(fn (): array => ['supervisor' => 'Керівник (підказки по всіх менеджерах)'] + User::query()
                        ->where('is_active', true)
                        ->whereHas('positions', fn (Builder $p) => $p->where('positions.key', 'sales_manager'))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->default('supervisor')
                    ->required(),
            ])
            ->action(function (array $data): void {
                $me = auth()->user();
                $report = $this->report();

                if (! $report) {
                    Notification::make()->title('Звіт «підказки по заявках» не знайдено')->danger()->send();

                    return;
                }
                if (blank($me->telegram_chat_id)) {
                    Notification::make()->title('Спершу підключи Telegram')->body('Це робиться на сторінці «Підтвердження менеджерів».')->warning()->send();

                    return;
                }

                // Тест: ігноруємо робочий час і показуємо рядок «для кого» (лише в цій копії звіту, у базі не міняється).
                $report->options = array_merge((array) $report->options, ['workdays_only' => false, 'test_header' => true]);

                $as = $data['as'] === 'supervisor' ? $me : User::find((int) $data['as']);
                $delivered = $as
                    ? app(ReportDispatcher::class)->send($report, CarbonImmutable::now(), 'test', null, collect([$as]), $me)
                    : 0;

                $delivered > 0
                    ? Notification::make()->title('Надіслано тобі в Telegram')->success()->send()
                    : Notification::make()->title('Зараз немає що показати')->body('По цьому менеджеру немає заявок, що підпадають під правила.')->warning()->send();
            });
    }
}
