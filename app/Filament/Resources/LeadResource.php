<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LeadResource\Pages\EditLead;
use App\Filament\Resources\LeadResource\Pages\ListLeads;
use App\Models\Client;
use App\Models\Lead;
use BackedEnum;
use App\Support\RolePanels;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconSize;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Заявки" (leads) — the start of the sales pipeline.
 *
 * Mixed pattern, per explicit request: CREATE still happens in a modal
 * (no `create` page registered — see ListLeads), but VIEW/EDIT happens on
 * a dedicated page (EditLead) — not a modal. A lead is something you keep
 * coming back to (reminders, history, etc. planned), so it deserves real
 * page real estate, including the "Документація сторінки" block — see
 * EditLead::getFooter(). Registering the `edit` page below is what makes
 * the table's edit action navigate there instead of opening a modal (the
 * opposite of the trick described in SupplierResource's docblock).
 *
 * Deliberately does NOT collect name/phone/address as flat fields on this
 * form — that data belongs to Client (see that model). The `client_id`
 * select below IS the phone-search step described in the request: typing
 * searches existing clients by phone/name, picking one reuses that client
 * (and auto-flags this as a "Повторне звернення"); the "+" button creates
 * a brand-new Client inline without leaving this modal.
 */
class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Заявки';

    protected static ?string $navigationLabel = 'Лід - заявка';

    protected static ?string $modelLabel = 'заявка';

    protected static ?string $pluralModelLabel = 'заявки';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('client_id')
                ->label('Телефон / клієнт')
                ->prefixIcon('heroicon-o-phone')
                ->placeholder('Введіть телефон або ім\'я')
                ->columnSpanFull()
                ->relationship('client', 'phone')
                ->searchable(['phone', 'last_name', 'first_name'])
                ->getOptionLabelFromRecordUsing(fn (Client $record): string => \App\Support\Phone::format($record->phone)." — {$record->full_name}")
                ->preload()
                ->required()
                ->live()
                ->afterStateUpdated(function (?string $state, callable $set): void {
                    // The only way a lead can be "повторне звернення" is if
                    // this client already has at least one EARLIER lead in
                    // the new system — not merely "exists in clients",
                    // since ~12k legacy clients were synced from the old
                    // CRM and would otherwise never count as "нова заявка".
                    $hasPriorLead = $state && Lead::where('client_id', $state)->exists();
                    $set('application_type', $hasPriorLead ? 'repeat' : 'new');
                    // Тип контакту підтягується з вибраного клієнта (порожній = «Клієнт», як за замовчуванням у старій CRM).
                    $set('client_caller_type', ($state ? Client::whereKey($state)->value('caller_type') : null) ?: 'client');
                })
                ->createOptionForm([
                    // Як у старій CRM: тип контакту першим; за замовчуванням «Клієнт».
                    Select::make('caller_type')
                        ->label('Тип контакту')
                        ->options(\App\Models\Client::callerTypeOptions())
                        ->default('client')
                        ->required(),

                    \App\Support\Phone::field('phone', 'Телефон')
                        ->required()
                        // Унікальність — за збереженим форматом (380XXXXXXXXX), а не за текстом у масці.
                        ->rules([fn (): \Closure => function (string $attribute, $value, \Closure $fail): void {
                            if (\App\Models\Client::query()->where('phone', \App\Support\Phone::normalize($value))->exists()) {
                                $fail('Клієнт із таким телефоном уже є.');
                            }
                        }]),

                    TextInput::make('last_name')->label('Прізвище')->maxLength(255),
                    TextInput::make('first_name')->label("Ім'я")->required()->maxLength(255),
                    TextInput::make('middle_name')->label('По батькові')->maxLength(255),
                    TextInput::make('email')->label('Email')->email()->maxLength(255),

                    TextInput::make('street')->label('Вулиця')->maxLength(255),
                    TextInput::make('house_number')->label('Будинок')->maxLength(20),
                    TextInput::make('apartment_number')->label('Квартира')->maxLength(20),
                    TextInput::make('floor')->label('Поверх')->maxLength(20),
                    TextInput::make('city')->label('Місто')->default('Київ')->required()->maxLength(255),
                ])
                ->createOptionModalHeading('Новий клієнт')
                ->rule(function (?Lead $record): \Closure {
                    // $record is the lead being edited (null when
                    // creating). Without excluding it by id, editing an
                    // existing lead created today would trip over its own
                    // row and refuse to save.
                    return function (string $attribute, $value, \Closure $fail) use ($record): void {
                        $query = Lead::where('client_id', $value)->whereDate('created_at', today());

                        if ($record) {
                            $query->whereKeyNot($record->getKey());
                        }

                        if ($query->exists()) {
                            $fail('У цього клієнта вже є заявка сьогодні. Додайте потрібну послугу до існуючої заявки замість створення нової.');
                        }
                    };
                }),

            Select::make('application_type')
                ->label('Тип заявки')
                ->prefixIcon('heroicon-o-arrow-path')
                ->options(Lead::applicationTypeOptions())
                ->default('new')
                ->disabled()
                ->dehydrated(),

            // Тип контакту (як у старій CRM). Це поле КЛІЄНТА, а не заявки: не зберігається в leads,
            // при створенні заявки записується клієнту (див. ListLeads).
            Select::make('client_caller_type')
                ->label('Тип контакту')
                ->prefixIcon('heroicon-o-user')
                ->options(Client::callerTypeOptions())
                ->default('client')
                ->native(false)
                ->required(),

            Select::make('source')
                ->label('Звідки заявка')
                ->prefixIcon('heroicon-o-inbox-arrow-down')
                ->options(Lead::sourceOptions())
                ->default('call')
                ->required(),

            Select::make('serviceTypes')
                ->label('Послуги')
                ->prefixIcon('heroicon-o-wrench-screwdriver')
                ->placeholder('Оберіть одну чи кілька')
                ->columnSpanFull()
                ->relationship('serviceTypes', 'name')
                ->multiple()
                ->preload()
                ->required(),

            // Етап і статус менеджер не вибирає: нова заявка завжди «Новий» / «В роботі», далі це робить автоматика.
            \Filament\Forms\Components\Hidden::make('stage')->default('new'),
            \Filament\Forms\Components\Hidden::make('status')->default('open'),

            Textarea::make('comment')
                ->label('Коментар')
                ->rows(3)
                ->columnSpanFull(),
        ]);
    }

    /**
     * Visibility rule copied from the old CRM (Views/Enquiry/index.php: a row is
     * rendered only when `$user_name == manager_name || empty(manager_name)`,
     * and the admin role sees everything): in the manager panel a manager sees
     * their OWN leads plus the still UNASSIGNED ones (new leads anybody may
     * accept). Once somebody accepts a lead it disappears for everyone else.
     * Other panels/roles keep the full list.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user && RolePanels::idForUser($user) === RolePanels::MANAGER) {
            $query->where(fn (Builder $q) => $q->where('manager_id', $user->getKey())->orWhereNull('manager_id'));
        }

        return $query;
    }

    /** Count of unaccepted leads (old CRM: `who_added_user_id IS NULL AND date > 2024-01-01`). */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();

        if (! $user || RolePanels::idForUser($user) !== RolePanels::MANAGER) {
            return null;
        }

        $count = Lead::query()->whereNull('manager_id')->where('created_at', '>', '2024-01-01')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /**
     * Roles that oversee all leads and therefore see the manager column and
     * the "Менеджер" filter (checked against the ACTIVE role).
     */
    public static function canSeeManagers(): bool
    {
        return in_array(
            auth()->user()?->getActiveRoleName(),
            ['Адмін', 'Керівник відділу продажу', 'Керівник компанії', 'super_admin'],
            true,
        );
    }

    /**
     * Панель менеджера: заявка без менеджера ще «не прийнята». Менеджер бачить у списку лише дату й кнопку «Прийняти»,
     * решта рядка розмита й неактивна, а відкрити саму заявку не можна (див. canEdit), доки він її не прийме.
     */
    public static function hiddenUntilAccepted(Lead $record): bool
    {
        $user = auth()->user();

        return $record->manager_id === null && $user && RolePanels::idForUser($user) === RolePanels::MANAGER;
    }

    /** Текст-заглушка замість даних заявки, яку ще не прийнято (дані не віддаємо в сторінку, а не лише розмиваємо). */
    private static function mask(Lead $record, ?string $value): ?string
    {
        return static::hiddenUntilAccepted($record) ? '••••••••' : $value;
    }

    /** Розмиваємо всі комірки, крім дати та кнопки «Прийняти», у ще не прийнятих заявок. */
    private static function blurUnaccepted(array $columns): array
    {
        foreach ($columns as $column) {
            if (in_array($column->getName(), ['created_at', 'stage'], true)) {
                continue;
            }

            $column->extraCellAttributes(fn (Lead $record): array => static::hiddenUntilAccepted($record)
                ? ['style' => 'filter:blur(5px);opacity:.6;pointer-events:none;user-select:none;']
                : []);
        }

        return $columns;
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if ($record instanceof Lead && static::hiddenUntilAccepted($record)) {
            return false;
        }

        return parent::canEdit($record);
    }

    /** Кнопка «Прийняти» у списку: закріплює заявку за менеджером (атомарно), пише крок «Прийнято» й відкриває заявку. */
    public static function acceptAction(Lead $record, $livewire): void
    {
        $user = auth()->user();

        if (! $user || $record->manager_id !== null) {
            return;
        }

        $taken = Lead::query()->whereKey($record->getKey())->whereNull('manager_id')->update(['manager_id' => $user->getKey()]);

        if (! $taken) {
            Notification::make()->title('Заявку вже прийняв інший менеджер')->warning()->send();

            return;
        }

        $record->refresh();
        \App\Services\Leads\ProcessSteps::reach($record, 'assigned', 'manual', $user->getKey(), 'Менеджер прийняв заявку зі списку');
        $livewire->redirect(static::getUrl('edit', ['record' => $record]));
    }

    public static function table(Table $table): Table
    {
        return $table
            // Column order (set by the owner 2026-11-17): date, client, type, address,
            // status, contact method, manager's comment, head's comment; then the
            // rest. The list is view-only:
            // clicking anywhere on a row opens the lead (recordUrl below);
            // stage changes happen on the lead page.
            ->columns(static::blurUnaccepted([
                TextColumn::make('created_at')
                    ->toggleable()
                    ->label('Дата')
                    ->formatStateUsing(fn ($state): string => $state->locale('uk')->isoFormat('dd DD.MM'))
                    ->description(fn (Lead $record): string => $record->created_at->format('H:i'))
                    ->sortable(),

                TextColumn::make('client.full_name')
                    ->toggleable()
                    ->label('Клієнт')
                    // Ім'я — не більше 20 символів, далі «...» (щоб колонка не розтягувалась); повне ім'я — у підказці.
                    ->formatStateUsing(fn ($state, Lead $record): ?string => ($v = static::mask($record, $state)) === null ? null : \Illuminate\Support\Str::limit($v, 20, '...'))
                    ->tooltip(fn (Lead $record): ?string => static::mask($record, $record->client?->full_name))
                    ->description(fn (Lead $record): ?string => static::mask($record, \App\Support\Phone::format($record->client?->phone)))
                    // The row opens the lead; THIS cell opens the client card (link colour shows it).
                    ->url(fn (Lead $record): ?string => ! static::hiddenUntilAccepted($record) && $record->client && ClientResource::canEdit($record->client)
                        ? ClientResource::getUrl('view', ['record' => $record->client_id])
                        : null)
                    ->color(fn (Lead $record): ?string => $record->client && ClientResource::canEdit($record->client) ? 'primary' : null)
                    ->searchable(['last_name', 'first_name', 'phone']),

                TextColumn::make('serviceTypes.name')
                    ->toggleable()
                    ->label('Тип звернення')
                    ->badge()
                    ->separator(','),

                TextColumn::make('site_address')
                    ->toggleable()
                    ->label('Адреса об\'єкта')
                    ->state(fn (Lead $record): ?string => static::mask($record, $record->site_address))
                    ->placeholder('—')
                    ->wrap()
                    ->searchable(['site_city', 'site_street']),

                // Old CRM had ONE merged status; the new model splits it into
                // stage + status. Show the final outcome when there is one,
                // otherwise the funnel stage.
                TextColumn::make('stage')
                    ->toggleable()
                    ->label('Статус')
                    ->view('filament.tables.columns.lead-stage-cell')
                    ->state(fn (Lead $record): string => match ($record->status) {
                        'won' => 'Угода укладена',
                        'lost' => 'Втрачено',
                        default => Lead::stageOptions()[$record->stage] ?? '—',
                    })
                    ->extraCellAttributes(fn (Lead $record): array => static::hiddenUntilAccepted($record)
                        ? []
                        : ['class' => 'filled-badge-cell', 'style' => '--badge-color: var(--'.match ($record->status) {
                            'won' => 'success',
                            'lost' => 'danger',
                            default => 'info',
                        }.'-500);']),

                // Вузька колонка: замість тексту — іконка способу звернення (Heroicons), назва — у підказці при наведенні.
                // Заголовок переноситься на два рядки («Спосіб» / «звернення»), бо колонка вузька.
                IconColumn::make('source')
                    ->toggleable()
                    ->label('Спосіб звернення')
                    ->wrapHeader()
                    ->alignCenter()
                    ->size(IconSize::Medium)
                    ->color('primary')
                    ->icon(fn (?string $state): ?string => match ($state) {
                        'call' => 'heroicon-o-phone',
                        'site' => 'heroicon-o-envelope',
                        'office_visit' => 'heroicon-o-building-office',
                        'referral' => 'heroicon-o-user-plus',
                        'binotel_chat' => 'heroicon-o-chat-bubble-left-right',
                        'binotel_call' => 'heroicon-o-phone-arrow-down-left',
                        'fb_lead_ads' => 'heroicon-o-megaphone',
                        'fb_chat' => 'heroicon-o-chat-bubble-oval-left',
                        default => null,
                    })
                    ->tooltip(fn (?string $state): ?string => Lead::sourceOptions()[$state] ?? null),

                TextColumn::make('comment')
                    ->toggleable()
                    ->label('Коментар')
                    ->formatStateUsing(fn ($state, Lead $record): ?string => static::mask($record, $state))
                    // Ширина обмежена, текст переноситься на кілька рядків (максимум 4, повний текст — у підказці).
                    ->wrap()
                    ->lineClamp(4)
                    ->extraAttributes(['style' => 'width:20rem; max-width:20rem; min-width:14rem;'])
                    ->tooltip(fn (Lead $record): ?string => static::mask($record, $record->comment))
                    ->placeholder('—'),

                TextColumn::make('comment_sales_head')
                    ->toggleable()
                    ->label('Коментар керівника')
                    ->formatStateUsing(fn ($state, Lead $record): ?string => static::mask($record, $state))
                    ->color('danger')
                    // Ширина обмежена, текст переноситься на кілька рядків (максимум 4, повний текст — у підказці).
                    ->wrap()
                    ->lineClamp(4)
                    ->extraAttributes(['style' => 'width:20rem; max-width:20rem; min-width:14rem;'])
                    ->tooltip(fn (Lead $record): ?string => static::mask($record, $record->comment_sales_head))
                    ->placeholder('—'),


                // Who owns the lead — surname only (names are stored surname-first),
                // right after the date. Hidden in the manager panel: a manager
                // already sees only their own (and unassigned) leads.
                TextColumn::make('manager.name')
                    ->toggleable()
                    ->label('Менеджер')
                    ->formatStateUsing(fn (?string $state): string => $state ? (explode(' ', trim($state))[0] ?: $state) : '')
                    ->placeholder('—')
                    ->visible(fn (): bool => static::canSeeManagers()),

                // Auto-detected city (old CRM «Автовизначення»): never shown to managers.
                TextColumn::make('auto_address')
                    ->label('Автовизначена адреса')
                    ->wrapHeader()
                    ->placeholder('—')
                    ->visible(fn (): bool => static::canSeeManagers())
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('comment_call')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Що планую робити далі')
                    ->formatStateUsing(fn ($state, Lead $record): ?string => static::mask($record, $state))
                    // Ширина обмежена, текст переноситься на кілька рядків (максимум 4, повний текст — у підказці).
                    ->wrap()
                    ->lineClamp(4)
                    ->extraAttributes(['style' => 'width:20rem; max-width:20rem; min-width:14rem;'])
                    ->tooltip(fn (Lead $record): ?string => static::mask($record, $record->comment_call))
                    ->placeholder('—'),

                TextColumn::make('application_type')
                    ->label('Тип заявки')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'repeat' ? 'warning' : 'success')
                    ->formatStateUsing(fn (?string $state): string => Lead::applicationTypeOptions()[$state] ?? '—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ]))
            ->filters([
                // Manager multi-select (a normal dropdown like every other filter):
                // pick one or several ACTIVE managers, or "Не призначено". Only for
                // roles that oversee all leads.
                SelectFilter::make('managers')
                    ->label('Менеджер')
                    ->multiple()
                    ->visible(fn (): bool => static::canSeeManagers())
                    ->options(function (): array {
                        $users = User::query()
                            ->where('is_active', true)
                            ->whereHas('roles', fn (Builder $q) => $q->whereIn('name', config('panels.manager_roles', [])))
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (User $u): array => [
                                $u->id => implode(' ', array_slice(preg_split('/\s+/u', trim($u->name)), 0, 2)),
                            ])
                            ->all();

                        return ['none' => 'Не призначено'] + $users;
                    })
                    ->query(function (Builder $query, array $data): Builder {
                        $ids = array_filter((array) ($data['values'] ?? []), fn ($v): bool => filled($v));

                        if ($ids === []) {
                            return $query;
                        }

                        $withNone = in_array('none', $ids, true);
                        $real = array_values(array_diff($ids, ['none']));

                        return $query->where(function (Builder $q) use ($real, $withNone): void {
                            if ($real !== []) {
                                $q->whereIn('leads.manager_id', $real);
                            }

                            if ($withNone) {
                                $q->orWhereNull('leads.manager_id');
                            }
                        });
                    }),

                // Same name as the column (and the same values it shows).
                SelectFilter::make('source')
                    ->label('Спосіб звернення')
                    ->options(Lead::sourceOptions()),

                // Mirrors the "Статус" column exactly: a final outcome
                // (Угода укладена / Втрачено) when there is one, otherwise
                // the funnel stage — so what you pick is what you see.
                SelectFilter::make('lead_status')
                    ->label('Статус')
                    ->options(Lead::stageOptions() + [
                        'won' => Lead::statusOptions()['won'],
                        'lost' => Lead::statusOptions()['lost'],
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (blank($value)) {
                            return $query;
                        }

                        if (in_array($value, ['won', 'lost'], true)) {
                            return $query->where('leads.status', $value);
                        }

                        return $query
                            ->where('leads.stage', $value)
                            ->where(fn (Builder $q) => $q->whereNull('leads.status')->orWhereNotIn('leads.status', ['won', 'lost']));
                    }),

                SelectFilter::make('serviceTypes')
                    ->label('Тип звернення')
                    ->relationship('serviceTypes', 'name'),
            ])
            ->recordUrl(fn (Lead $record): ?string => static::hiddenUntilAccepted($record) ? null : static::getUrl('edit', ['record' => $record]))
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginationPageOptions([20, 100])
            ->defaultPaginationPageOption(100)
            ->defaultSort('created_at', 'desc')
            ->persistColumnsInSession();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'edit' => EditLead::route('/{record}/edit'),
        ];
    }
}
