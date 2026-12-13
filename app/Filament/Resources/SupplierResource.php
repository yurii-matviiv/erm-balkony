<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SupplierResource\Pages\ListSuppliers;
use App\Filament\Resources\SupplierResource\Pages\ViewSupplier;
use App\Models\Supplier;
use App\Services\Sync\LegacySupplierBridge;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Постачальники: список (index) + картка (view). Створення — коротке модальне вікно зі списку
 * (після збереження відкривається картка). Редагування — прямо в картці: клік по значенню
 * перетворює його на поле, зберігається одразу після вводу (ViewSupplier + <x-inline-edit>).
 * Окремої сторінки редагування й модального редагування більше немає.
 *
 * Контакти й платіжні профілі — блоки в тій самій картці. Форма нижче (form()) використовується
 * лише для створення.
 */
class SupplierResource extends Resource
{
    protected static ?string $model = Supplier::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationLabel = 'Постачальники';

    protected static ?string $modelLabel = 'постачальник';

    protected static ?string $pluralModelLabel = 'постачальники';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Назва постачальника')
                ->required()
                ->maxLength(255)
                ->columnSpanFull(),

            Toggle::make('is_active')
                ->label('Працюємо з ним')
                ->helperText('Вимкнено — це лише картка для дослідження (ми з цією компанією ще не працюємо).')
                ->default(false)
                ->columnSpanFull(),

            TextInput::make('website')
                ->label('Сайт')
                ->url()
                ->maxLength(500),

            TextInput::make('request_form_url')
                ->label('Форма запиту')
                ->url()
                ->maxLength(500),

            Textarea::make('notes')
                ->label('Нотатки')
                ->columnSpanFull(),

            // Temporary bridge while managers still work in the old CRM in
            // parallel (see App\Services\Sync\LegacySupplierBridge for the
            // full explanation and why this is a deliberate, single-purpose
            // exception to "new code never writes to legacy"). Works on
            // BOTH create and edit — gated on legacy_id being empty, not on
            // the operation: a supplier with no legacy_id yet has never
            // been pushed (whether it's brand new or was created earlier
            // without ticking the box), so editing it is a valid second
            // chance to push it. Once legacy_id is set, the toggle hides —
            // pushing again would create a duplicate old-CRM row.
            // Not dehydrated=false on purpose — the after() hooks below
            // read this value from the submitted form data; Supplier's
            // Fillable list doesn't include it, so Eloquent silently
            // ignores it when saving the record itself.
            Toggle::make('_sync_to_legacy_crm')
                ->label('Також додати в стару CRM')
                ->helperText('Тимчасово, поки менеджери ще працюють у старій системі. Прибрати після повного переходу на нову.')
                ->default(false)
                ->visible(fn (?Supplier $record): bool => ($record?->legacy_id) === null)
                ->columnSpanFull(),

            Repeater::make('contacts')
                ->relationship()
                ->label('Контакти')
                ->addActionLabel('Додати контакт')
                ->collapsible()
                ->defaultItems(0)
                ->columnSpanFull()
                ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                ->schema([
                    TextInput::make('name')
                        ->label("Ім'я")
                        ->required()
                        ->maxLength(255),

                    TextInput::make('position')
                        ->label('Посада')
                        ->maxLength(255),

                    TextInput::make('phone')
                        ->label('Телефон')
                        ->tel()
                        ->maxLength(30),

                    TextInput::make('email')
                        ->label('Email')
                        ->email()
                        ->maxLength(255),

                    TextInput::make('viber')
                        ->label('Viber')
                        ->maxLength(30),

                    Textarea::make('comment')
                        ->label('Коментар')
                        ->columnSpanFull(),
                ])
                ->columns(2),

            // One supplier can bill through several payers (different FOPs
            // / legal sub-divisions within the same company) — see the
            // migration comment on supplier_payment_profiles for why.
            Repeater::make('paymentProfiles')
                ->relationship()
                ->label('Платіжні профілі')
                ->addActionLabel('Додати платіжний профіль')
                ->collapsible()
                ->defaultItems(0)
                ->columnSpanFull()
                ->itemLabel(fn (array $state): ?string => $state['payer_name'] ?? null)
                ->schema([
                    TextInput::make('payer_name')
                        ->label('Платник (ФОП/юр. особа)')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('tax_id')
                        ->label('ЄДРПОУ/ІПН')
                        ->maxLength(50),

                    TextInput::make('bank_name')
                        ->label('Банк')
                        ->maxLength(255),

                    TextInput::make('iban')
                        ->label('IBAN')
                        ->maxLength(34),

                    TextInput::make('mfo')
                        ->label('МФО')
                        ->maxLength(10),

                    Textarea::make('comment')
                        ->label('Коментар')
                        ->columnSpanFull(),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Зелена галочка — працюємо з постачальником; сіра риска — лише картка (дослідження).
                IconColumn::make('is_active')
                    ->label('Працюємо')
                    ->boolean()
                    ->trueIcon('heroicon-s-check-circle')
                    ->trueColor('success')
                    ->falseIcon('heroicon-o-minus-circle')
                    ->falseColor('gray')
                    ->tooltip(fn (Supplier $record): string => $record->is_active ? 'Працюємо з ним' : 'Не працюємо (дослідження)')
                    ->sortable()
                    // На вкладці «Активні» всі активні — стовпець зайвий. Показуємо його на «Усі» і коли йде пошук
                    // (пошук там шукає по всіх, тож треба відрізняти).
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) !== 'active' || filled($livewire->tableSearch ?? null)),

                TextColumn::make('name')
                    ->label('Назва')
                    ->searchable(),

                TextColumn::make('contacts_count')
                    ->label('Контактів')
                    ->counts('contacts')
                    ->badge(),

                TextColumn::make('payment_profiles_count')
                    ->label('Платіжних профілів')
                    ->counts('paymentProfiles')
                    ->badge(),

                TextColumn::make('website')
                    ->label('Сайт')
                    ->limit(40)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Створено')
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(fn (Supplier $record): string => static::getUrl('view', ['record' => $record]))
            ->recordActions([
                ViewAction::make()->label('Відкрити картку'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSuppliers::route('/'),
            'view' => ViewSupplier::route('/{record}'),
        ];
    }

    /** Картка: усі поля з іконками, редагування на місці. */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            SchemaView::make('filament.resources.supplier-resource.components.supplier-card')->columnSpanFull(),
        ]);
    }

    /** Хто може редагувати — може й відкрити картку (як у клієнтів). */
    public static function canView(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return static::canEdit($record) || parent::canView($record);
    }

    /**
     * Shared by CreateAction::after() (ListSuppliers); у картці то окрема дія «Додати в стару CRM»
     * (ViewSupplier) — the "Також додати в стару CRM" toggle behaves
     * identically regardless of which modal triggered the save.
     */
    public static function pushToLegacyIfRequested(Supplier $record, array $data): void
    {
        if (! ($data['_sync_to_legacy_crm'] ?? false)) {
            return;
        }

        app(LegacySupplierBridge::class)->pushToLegacy($record);
    }
}
