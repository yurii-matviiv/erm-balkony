<?php

namespace App\Filament\Pages\Finance;

use App\Filament\Concerns\HasDateRangeBar;
use App\Filament\Concerns\HasInstructionModal;
use App\Filament\Concerns\PersistsPageState;
use App\Filament\Concerns\RequiresViewPermission;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\ManagerConversion\ManagerStatsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Аналітика замовлень» — усі замовлення із сумою більше 0 за період: сума замовлення,
 * витрати на постачальників, зарплата менеджера і монтажника, прибуток. Замінює сторінку
 * «Аналітика» старої CRM (/reports/analytics).
 *
 * Період — стандартний бар дат (HasDateRangeBar, docs/ui/date-filter.md), дата — створення
 * замовлення (orders.created_at), як у списку замовлень. Менеджери — чекбокси всіх активних
 * менеджерів; за замовчуванням відмічені всі. Якщо відмічені ВСІ — фільтра по менеджеру немає
 * (видно й замовлення колишніх менеджерів та без менеджера); якщо хоч одного знято — лише відмічені.
 *
 * Формули (докладно — інструкція на сторінці):
 *  - Постачальники = виплати постачальникам по замовленню (order_payments: supplier / outgo / не скасовані);
 *  - ЗП менеджера = 7% від суми (ManagerStatsService::MANAGER_SALARY);
 *  - ЗП монтажників = монтаж + додаткова ЗП + замір (поля замовлення);
 *  - Прибуток = сума − постачальники − ЗП менеджера − ЗП монтажників.
 */
class OrdersAnalytics extends Page implements HasTable
{
    use HasDateRangeBar;
    use HasInstructionModal;
    use InteractsWithTable;
    use PersistsPageState;
    use RequiresViewPermission;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static string|\UnitEnum|null $navigationGroup = 'Фінанси';

    protected static ?string $navigationLabel = 'Аналітика замовлень';

    protected static ?string $title = 'Аналітика замовлень';

    protected static ?string $slug = 'orders-analytics';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.finance.orders-analytics';

    protected Width|string|null $maxContentWidth = Width::Full;

    /** Роль, за якою відбираються менеджери для чекбоксів. */
    public const MANAGER_ROLE = 'Менеджер';

    /** Сума виплат постачальникам по замовленню (як на «Оборот постачальників»: без скасованих). */
    private const SQL_SUPPLIER = "(SELECT COALESCE(SUM(p.amount), 0) FROM order_payments p
        WHERE p.order_id = orders.id AND p.payer_type = 'supplier' AND p.direction = 'outgo' AND p.status <> 'canceled')";

    /** ЗП монтажників: монтаж + додаткова + замір. */
    private const SQL_INSTALLER = '(COALESCE(orders.montage_salary, 0) + COALESCE(orders.additional_salary, 0) + COALESCE(orders.measuring_price, 0))';

    /** Скорочені дні тижня за ISO-номером (1 = понеділок). */
    private const WEEKDAYS = [1 => 'ПН', 2 => 'ВТ', 3 => 'СР', 4 => 'ЧТ', 5 => 'ПТ', 6 => 'СБ', 7 => 'НД'];

    /** Лише прізвище: у базі ПІБ записано «Прізвище Ім'я По батькові», беремо перше слово. */
    public static function surname(?string $fullName): string
    {
        $word = trim(explode(' ', trim((string) $fullName))[0] ?? '');

        return $word !== '' ? $word : '—';
    }

    /** Варіанти фільтра «Є відновлення». «Без» = лід без програми, з «ні» або «не вказано», а також замовлення без ліда. */
    public const RESTORATION_OPTIONS = ['yes' => 'Є відновлення', 'no' => 'Без відновлення'];

    /** Id відмічених менеджерів (рядки з чекбоксів). */
    public array $selectedManagers = [];

    /** Відмічені варіанти фільтра «Є відновлення»: 'yes' — по програмі «Відновлення», 'no' — без неї (або не вказано). */
    public array $selectedRestoration = ['yes', 'no'];

    protected function defaultDatePreset(): string
    {
        return 'current_month';
    }

    /** @return array<string, list<scalar>|null> */
    protected function persistedState(): array
    {
        return ['selectedManagers' => null, 'selectedRestoration' => null];
    }

    public function mount(): void
    {
        $this->selectedManagers = $this->managerOptions()->keys()->all();
        $this->restorePageState();

        $this->selectedRestoration = array_values(array_intersect((array) $this->selectedRestoration, array_keys(self::RESTORATION_OPTIONS)));

        // Забутих у сесії (вже неактивних) менеджерів прибираємо.
        $this->selectedManagers = array_values(array_intersect(
            array_map('intval', (array) $this->selectedManagers),
            $this->managerOptions()->keys()->all(),
        ));
    }

    /** Стандарт: «Інструкція» одразу після назви сторінки. */
    public function getHeading(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return new \Illuminate\Support\HtmlString(e(parent::getHeading()).$this->instructionLink('ordersAnalyticsInstruction')->toHtml());
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->instructionAction(
                'ordersAnalyticsInstruction',
                'Аналітика замовлень — як це працює',
                'filament.pages.finance.orders-analytics-instruction',
                ['managerPct' => ManagerStatsService::MANAGER_SALARY * 100],
            )->extraAttributes(['class' => 'hidden']),
        ];
    }

    /** Активні менеджери (роль «Менеджер» і є замовлення): id => ім'я. */
    public function managerOptions(): \Illuminate\Support\Collection
    {
        return User::query()
            ->role(self::MANAGER_ROLE)
            ->where('is_active', true)
            // Роль «Менеджер» мають і керівники/адмін технічно; справжній менеджер — той, у кого є замовлення.
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('orders')->whereColumn('orders.manager_id', 'users.id'))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    /**
     * Чекбокс «Усі» у списку менеджерів: не всі відмічені → відмічає всіх; відмічені всі → знімає всіх.
     * Якщо знято хоч одного менеджера, «Усі» знімається сам (стан береться з selectedManagers, див. blade).
     */
    public function toggleAllManagers(): void
    {
        $all = $this->managerOptions()->keys()->all();
        $selected = array_map('intval', $this->selectedManagers);

        $this->selectedManagers = array_diff($all, $selected) === [] ? [] : $all;
        $this->resetPage();
    }

    /** «Усі» у фільтрі «Є відновлення»: той самий принцип, що й у менеджерів. */
    public function toggleAllRestoration(): void
    {
        $all = array_keys(self::RESTORATION_OPTIONS);

        $this->selectedRestoration = array_diff($all, (array) $this->selectedRestoration) === [] ? [] : $all;
        $this->resetPage();
    }

    public function updatedSelectedRestoration(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedManagers(): void
    {
        $this->resetPage();
    }

    /** Замовлення із сумою > 0 за період і вибраних менеджерів + розраховані колонки. */
    protected function ordersQuery(bool $withRestorationFilter = true): Builder
    {
        $mgr = sprintf('%.4F', ManagerStatsService::MANAGER_SALARY);
        $supplier = self::SQL_SUPPLIER;
        $installer = self::SQL_INSTALLER;
        $profitFormula = "(orders.total_price - {$supplier} - ROUND(orders.total_price * {$mgr}) - {$installer})";
        // Без виплат постачальнику даних недостатньо: прибуток і % не рахуємо (NULL), рядок підсвічується.
        $profit = "(CASE WHEN {$supplier} > 0 THEN {$profitFormula} END)";

        $query = Order::query()
            ->select('orders.*')
            ->selectRaw("{$supplier} AS supplier_cost")
            ->selectRaw("ROUND(orders.total_price * {$mgr}) AS manager_salary")
            ->selectRaw("{$installer} AS installer_salary")
            ->selectRaw("{$profit} AS profit")
            ->selectRaw("ROUND({$profit} * 100 / orders.total_price, 1) AS profit_pct")
            ->where('orders.total_price', '>', 0);

        $query = $this->applyDateRange($query, 'orders.created_at');

        $ids = array_map('intval', $this->selectedManagers);
        $all = $this->managerOptions()->keys()->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            $query->whereRaw('1 = 0');
        } elseif (array_diff($all, $ids) !== []) {
            $query->whereIn('orders.manager_id', $ids);
        }

        // «Є відновлення»: програма записана в заявці замовлення (leads.is_restoration_program = 1).
        if ($withRestorationFilter) {
            $restoration = array_values(array_intersect((array) $this->selectedRestoration, array_keys(self::RESTORATION_OPTIONS)));

            if ($restoration === []) {
                $query->whereRaw('1 = 0');
            } elseif ($restoration === ['yes']) {
                $query->whereExists($this->hasRestorationProgram());
            } elseif ($restoration === ['no']) {
                $query->whereNotExists($this->hasRestorationProgram());
            }
        }

        return $query;
    }

    /** Підзапит «у заявки замовлення є програма Відновлення». */
    private function hasRestorationProgram(): \Closure
    {
        return fn ($q) => $q->selectRaw('1')->from('leads')
            ->whereColumn('leads.id', 'orders.lead_id')
            ->where('leads.is_restoration_program', 1);
    }

    /**
     * «Розумні» лічильники фільтра «Є відновлення»: скільки замовлень у кожному варіанті
     * ПРИ ПОТОЧНИХ періоді й менеджерах (сам фільтр відновлення в підрахунок не входить).
     *
     * @return array{yes: int, no: int}
     */
    protected function restorationCounts(): array
    {
        $yes = $this->ordersQuery(false)->whereExists($this->hasRestorationProgram())->toBase()->count();
        $no = $this->ordersQuery(false)->whereNotExists($this->hasRestorationProgram())->toBase()->count();

        return ['yes' => $yes, 'no' => $no];
    }

    /**
     * Підсумки для карток угорі (за тим самим відбором, що й таблиця).
     *
     * @return array{total: array<string, float|int>}
     */
    protected function getViewData(): array
    {
        $row = DB::query()
            ->fromSub($this->ordersQuery()->toBase(), 'o')
            ->selectRaw('COUNT(*) AS orders, COALESCE(SUM(total_price), 0) AS total, COALESCE(SUM(supplier_cost), 0) AS supplier,
                COALESCE(SUM(manager_salary), 0) AS manager, COALESCE(SUM(installer_salary), 0) AS installer, COALESCE(SUM(profit), 0) AS profit,
                COALESCE(SUM(CASE WHEN profit IS NOT NULL THEN total_price END), 0) AS total_with_profit,
                SUM(profit IS NULL) AS no_supplier')
            ->first();

        $total = (float) $row->total;
        $totalWithProfit = (float) $row->total_with_profit;

        return [
            'total' => [
                'orders' => (int) $row->orders,
                'avg_check' => $row->orders > 0 ? $total / (int) $row->orders : null,
                'no_supplier' => (int) $row->no_supplier,
                'total' => $total,
                'supplier' => (float) $row->supplier,
                'manager' => (float) $row->manager,
                'installer' => (float) $row->installer,
                'profit' => (float) $row->profit,
                // % — лише від замовлень, де є дані постачальника (інакше прибуток завищений).
                'profit_pct' => $totalWithProfit > 0 ? (float) $row->profit / $totalWithProfit * 100 : null,
            ],
            'restorationCounts' => $this->restorationCounts(),
            'managerOptions' => $this->managerOptions()
                ->map(fn ($name) => self::surname($name))
                ->all(),
        ];
    }

    public function table(Table $table): Table
    {
        $sortBy = fn (string $alias) => fn (Builder $query, string $direction): Builder => $query->orderBy($alias, $direction);

        return $table
            ->query(fn (): Builder => $this->ordersQuery()->with(['manager']))
            // Немає виплат постачальнику — найімовірніше, дані неповні: рядок злегка червоний (стиль у blade).
            ->recordClasses(fn (Order $record): ?string => (float) $record->supplier_cost <= 0 ? 'oa-row-no-supplier' : null)
            ->defaultSort('created_at', 'desc')
            ->persistSortInSession()
            ->deferLoading()
            ->striped()
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(100)
            ->columns([
                TextColumn::make('id')
                    ->label('№ зам.')
                    ->url(fn (Order $record): string => OrderResource::getUrl('edit', ['record' => $record->id]))
                    ->color('primary')
                    ->weight('medium')
                    ->sortable()
                    ->searchable(),

                // Рік не виводимо — період і так видно в барі дат.
                TextColumn::make('created_at')
                    ->label('Створено')
                    ->date('d.m')
                    ->sortable(),

                // Дата монтажу: «ПТ, 7.03» (день тижня скорочено, без року).
                TextColumn::make('montage_date')
                    ->label('Монтаж')
                    ->formatStateUsing(fn ($state): string => $state ? self::WEEKDAYS[$state->dayOfWeekIso].', '.$state->format('j.m') : '—')
                    ->sortable(),

                TextColumn::make('manager.name')
                    ->label('Менеджер')
                    ->formatStateUsing(fn (?string $state): string => self::surname($state))
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('address')
                    ->label('Адреса')
                    ->limit(40)
                    ->tooltip(fn (Order $record): ?string => $record->address)
                    ->searchable(),

                TextColumn::make('order_type')
                    ->label('Тип')
                    ->formatStateUsing(fn (?string $state): string => Order::orderTypeOptions()[$state] ?? ($state ?? '—'))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('stage')
                    ->label('Етап')
                    ->formatStateUsing(fn (?string $state): string => Order::stageOptions()[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color('gray')
                    ->toggleable(),

                TextColumn::make('total_price')
                    ->label('Сума')
                    ->money('UAH', locale: 'uk')
                    ->alignRight()
                    ->sortable()
                    ->summarize(Sum::make()->label('Разом')->money('UAH', locale: 'uk')),

                TextColumn::make('supplier_cost')
                    ->label('Постачальники')
                    ->money('UAH', locale: 'uk')
                    ->alignRight()
                    ->sortable(query: $sortBy('supplier_cost'))
                    ->summarize(Sum::make()->label('Разом')->money('UAH', locale: 'uk')),

                TextColumn::make('manager_salary')
                    ->label('ЗП менеджера')
                    ->money('UAH', locale: 'uk')
                    ->alignRight()
                    ->sortable(query: $sortBy('manager_salary'))
                    ->summarize(Sum::make()->label('Разом')->money('UAH', locale: 'uk')),

                TextColumn::make('installer_salary')
                    ->label('ЗП монтажників')
                    ->money('UAH', locale: 'uk')
                    ->alignRight()
                    ->sortable(query: $sortBy('installer_salary'))
                    ->summarize(Sum::make()->label('Разом')->money('UAH', locale: 'uk')),

                TextColumn::make('profit')
                    ->label('Прибуток')
                    ->money('UAH', locale: 'uk')
                    ->alignRight()
                    ->weight('medium')
                    ->placeholder('—')
                    ->color(fn ($state): string => (float) $state < 0 ? 'danger' : 'success')
                    ->sortable(query: $sortBy('profit'))
                    ->summarize(Sum::make()->label('Разом')->money('UAH', locale: 'uk')),

                TextColumn::make('profit_pct')
                    ->label('Прибуток %')
                    ->formatStateUsing(fn ($state): ?string => $state === null ? null : number_format((float) $state, 1, ',', ' ') . '%')
                    ->placeholder('—')
                    ->alignRight()
                    ->sortable(query: $sortBy('profit_pct')),
            ])
            ->emptyStateHeading('Замовлень із сумою за цей період немає')
            ->emptyStateDescription('Змініть період або вибір менеджерів.');
    }
}
