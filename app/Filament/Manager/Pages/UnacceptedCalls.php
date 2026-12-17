<?php

namespace App\Filament\Manager\Pages;

use App\Filament\Concerns\HasDateRangeBar;
use App\Filament\Concerns\HasInstructionModal;
use App\Filament\Concerns\PersistsPageState;
use App\Filament\Concerns\RequiresViewPermission;
use App\Filament\Resources\LeadResource;
use App\Filament\Resources\OrderResource;
use App\Models\BinotelCall;
use App\Models\BinotelMissedNumber;
use App\Models\User;
use App\Support\Phone;
use App\Support\RolePanels;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Не прийняті» (стара CRM: /binotel/unsuccessful-calls) — номери, по яких лишився пропущений дзвінок без розмови.
 *
 * Один рядок на номер. Номер у списку, поки після останнього пропущеного вхідного не було розмови від 60 с
 * (MISSED_CALLS_MIN_TALK_SECONDS; будь-який напрямок). Наші спроби додзвонитись без розмови номер зі списку не прибирають.
 * Клік по рядку — історія всіх дзвінків номера (вхідні, вихідні, тривалість, співробітник).
 * Дані з binotel_missed_numbers і binotel_calls (наповнює calls:missed-sync, docs/modules/missed-calls.md): сторінка не ходить у Binotel.
 * Стандартні елементи проєкту (docs/ui/standards.md): бар дат HasDateRangeBar (за замовчуванням «Останні 30 днів»),
 * bar-select «Статус», checkbox-dropdown «Менеджери», стан у сесії PersistsPageState.
 *
 * Хто що бачить:
 *  - менеджер: свої номери (відповідальний менеджер = я) і спільні (відповідального немає);
 *  - ViewAll:UnacceptedCalls (керівник компанії, керівник відділу продажу, адмін): усі + фільтр «Менеджери»
 *    (активні менеджери + «Без менеджера»).
 * Клас живе в Manager\Pages, зареєстрований і в адмін-панелі.
 */
class UnacceptedCalls extends Page implements HasTable
{
    use HasDateRangeBar;
    use HasInstructionModal;
    use InteractsWithTable;
    use PersistsPageState;
    use RequiresViewPermission;

    /** Ключ «Без менеджера» у списку менеджерів (id реальних менеджерів ≥ 1). */
    public const NO_MANAGER = 0;

    protected static ?string $navigationLabel = 'Не прийняті';

    protected static ?string $title = 'Не прийняті';

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-phone-x-mark';

    protected static \UnitEnum|string|null $navigationGroup = 'Менеджер';

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.pages.unaccepted-calls';

    protected Width|string|null $maxContentWidth = Width::Full;

    /** Id відмічених менеджерів (0 = «Без менеджера»). */
    public array $selectedManagers = [];

    /** Фільтр «Статус»: '' — усі, 'none' — ще не передзвонили, 'tried' — передзвонили, але не додзвонились. */
    public string $statusFilter = '';

    protected function defaultDatePreset(): string
    {
        return 'last_30_days';
    }

    /** @return array<string, list<scalar>|null> */
    protected function persistedState(): array
    {
        return ['selectedManagers' => null, 'statusFilter' => ['', 'none', 'tried']];
    }

    public function mount(): void
    {
        $this->selectedManagers = array_keys($this->managerOptions());
        $this->restorePageState();

        // Забутих у сесії (вже неактивних) менеджерів прибираємо.
        $this->selectedManagers = array_values(array_intersect(
            array_map('intval', (array) $this->selectedManagers),
            array_keys($this->managerOptions()),
        ));
    }

    /** Лічильник у меню: береться з кешу, який оновлює синхронізація (без запитів до БД). */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();

        if (! $user) {
            return null;
        }

        $count = \App\Services\Binotel\MissedCallsCounter::forUser($user->id, $user->can('ViewAll:UnacceptedCalls'));

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function canViewAll(): bool
    {
        return auth()->user()?->can('ViewAll:UnacceptedCalls') ?? false;
    }

    public function getHeading(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return new \Illuminate\Support\HtmlString(e(parent::getHeading()).$this->instructionLink('unacceptedCallsInstruction')->toHtml());
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->instructionAction(
                'unacceptedCallsInstruction',
                'Не прийняті дзвінки — як це працює',
                'filament.pages.unaccepted-calls-instruction',
                ['days' => 30],
            )->extraAttributes(['class' => 'hidden']),
        ];
    }

    /** Активні менеджери (як на «Аналітиці замовлень») + «Без менеджера»: id => підпис. */
    public function managerOptions(): array
    {
        $managers = User::query()
            ->role('Менеджер')
            ->where('is_active', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('orders')->whereColumn('orders.manager_id', 'users.id'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->map(fn ($name) => trim((string) $name))
            ->all();

        return [self::NO_MANAGER => 'Без менеджера (спільні)'] + $managers;
    }

    public function statusOptions(): array
    {
        return ['' => 'Усі', 'none' => 'Ще не передзвонили', 'tried' => 'Передзвонили, але не додзвонились'];
    }

    /** «Усі» у списку менеджерів: не всі відмічені → відмічає всіх; відмічені всі → знімає всіх. */
    public function toggleAllManagers(): void
    {
        $all = array_keys($this->managerOptions());
        $selected = array_map('intval', $this->selectedManagers);

        $this->selectedManagers = array_diff($all, $selected) === [] ? [] : $all;
        $this->resetPage();
    }

    public function updatedSelectedManagers(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    /** Текст останньої події по номеру: «Вихідний, не додзвонились» тощо. */
    private static function lastEventText(BinotelMissedNumber $r): string
    {
        $dir = $r->last_event_direction === 'out' ? 'Вихідний' : 'Вхідний';
        $text = $dir.', '.mb_strtolower(BinotelCall::resultLabel($r->last_event_direction, $r->last_event_disposition));
        if ($r->last_event_talk_seconds > 0) {
            $text .= ' ('.BinotelCall::durationLabel($r->last_event_talk_seconds).')';
        }

        return $text;
    }

    public function table(Table $table): Table
    {
        $panel = RolePanels::idForUser(auth()->user());

        return $table
            ->query(function (): Builder {
                $query = BinotelMissedNumber::query()->with(['client', 'manager:id,name,last_name']);

                if (! $this->canViewAll()) {
                    $query->where(fn (Builder $q) => $q->where('manager_id', auth()->id())->orWhereNull('manager_id'));
                } else {
                    $this->applyManagerFilter($query);
                }

                if ($this->statusFilter === 'none') {
                    $query->where('callbacks_count', 0);
                } elseif ($this->statusFilter === 'tried') {
                    $query->where('callbacks_count', '>', 0);
                }

                return $this->applyDateRange($query, 'binotel_missed_numbers.last_missed_at');
            })
            ->striped()
            ->defaultSort('last_missed_at', 'desc')
            ->persistSortInSession()
            ->columns([
                TextColumn::make('last_missed_at')
                    ->label('Останній пропущений')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('client_name')
                    ->label('Клієнт')
                    ->state(fn (BinotelMissedNumber $r): string => $r->client?->full_name ?: ($r->binotel_name ?: 'Без імені'))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $w) use ($search): void {
                            $digits = preg_replace('/\D/', '', $search);
                            if (strlen($digits) >= 3) {
                                $w->orWhere('phone_key', 'like', '%'.substr($digits, -9).'%');
                            }
                            $w->orWhere('binotel_name', 'like', "%{$search}%")
                                ->orWhereHas('client', fn (Builder $c) => $c->where('first_name', 'like', "%{$search}%")
                                    ->orWhere('last_name', 'like', "%{$search}%"));
                        });
                    }),
                TextColumn::make('phone')
                    ->label('Телефон')
                    ->formatStateUsing(fn ($state): string => Phone::format($state)),
                TextColumn::make('called_number')
                    ->label('На номер')
                    ->placeholder('—')
                    ->description(fn (BinotelMissedNumber $r): ?string => $r->called_name ?: null),
                TextColumn::make('missed_count')
                    ->label('Пропущено')
                    ->badge()
                    ->color('danger')
                    ->sortable(),
                TextColumn::make('callbacks_count')
                    ->label('Наші спроби')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('last_event')
                    ->label('Остання подія')
                    ->state(fn (BinotelMissedNumber $r): string => self::lastEventText($r))
                    ->description(fn (BinotelMissedNumber $r): string => $r->last_event_at->format('d.m.Y H:i')),
                TextColumn::make('manager_name')
                    ->label('Менеджер')
                    ->state(fn (BinotelMissedNumber $r): string => $r->manager?->name ? trim($r->manager->name) : 'Без менеджера')
                    ->color(fn (BinotelMissedNumber $r): ?string => $r->manager_id ? null : 'gray'),
                TextColumn::make('crm')
                    ->label('В CRM')
                    ->state(fn (BinotelMissedNumber $r): string => match (true) {
                        (bool) $r->order_id => 'Замовлення №'.$r->order_id,
                        (bool) $r->lead_id => 'Заявка №'.$r->lead_id,
                        (bool) $r->client_id => 'Клієнт є, заявок немає',
                        default => 'Не внесений',
                    })
                    ->url(fn (BinotelMissedNumber $r): ?string => match (true) {
                        (bool) $r->order_id => OrderResource::getUrl('edit', ['record' => $r->order_id], panel: $panel),
                        (bool) $r->lead_id => LeadResource::getUrl('edit', ['record' => $r->lead_id], panel: $panel),
                        default => null,
                    })
                    ->openUrlInNewTab()
                    ->color(fn (BinotelMissedNumber $r): ?string => ($r->order_id || $r->lead_id) ? 'primary' : 'gray'),
            ])
            ->recordActions([
                Action::make('history')
                    ->label('Історія')
                    ->icon('heroicon-o-clock')
                    ->modalHeading(fn (BinotelMissedNumber $record): string => 'Історія дзвінків: '.Phone::format($record->phone))
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalContent(fn (BinotelMissedNumber $record) => view('filament.pages.unaccepted-calls-history', [
                        'calls' => BinotelCall::query()->where('phone_key', $record->phone_key)->orderByDesc('started_at')->orderByDesc('id')->limit(300)->get(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Закрити'),
            ])
            ->recordAction('history')
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Номерів без розмови за цей період немає')
            ->emptyStateDescription('Змініть період або фільтри над таблицею.');
    }

    /** Відмічені всі — без обмеження (дзвінки неактивних менеджерів теж видно); нічого — порожня таблиця. */
    private function applyManagerFilter(Builder $query): void
    {
        $ids = array_map('intval', $this->selectedManagers);
        $all = array_keys($this->managerOptions());

        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }
        if (array_diff($all, $ids) === []) {
            return;
        }

        $query->where(function (Builder $q) use ($ids): void {
            $real = array_values(array_filter($ids, fn (int $id) => $id !== self::NO_MANAGER));
            if ($real) {
                $q->orWhereIn('manager_id', $real);
            }
            if (in_array(self::NO_MANAGER, $ids, true)) {
                $q->orWhereNull('manager_id');
            }
        });
    }
}
