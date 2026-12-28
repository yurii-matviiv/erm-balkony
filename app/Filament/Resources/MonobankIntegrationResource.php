<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MonobankIntegrationResource\Pages\ListMonobankAccounts;
use App\Filament\Resources\MonobankIntegrationResource\Pages\ViewMonobankAccount;
use App\Filament\Resources\MonobankIntegrationResource\RelationManagers\TransactionsRelationManager;
use App\Models\MonobankAccount;
use App\Models\User;
use App\Services\Monobank\MonobankSync;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Підключення Monobank — по одному на ФОПа; той самий вигляд, що й «ПриватБанк». Група «Інтеграції». */
class MonobankIntegrationResource extends Resource
{
    protected static ?string $model = MonobankAccount::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $navigationLabel = 'Monobank';

    protected static string|\UnitEnum|null $navigationGroup = 'Інтеграції';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'акаунт Monobank';

    protected static ?string $pluralModelLabel = 'акаунти Monobank';

    public static function canManage(): bool
    {
        return auth()->user()?->getActiveRoleName() !== 'Керівник компанії';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('user_id')
                ->label('Менеджер / ФОП')
                ->options(fn () => User::orderBy('name')->pluck('name', 'id'))
                ->searchable()
                ->required(),

            TextInput::make('display_name')->label('Назва')->required()->maxLength(255),

            TextInput::make('edrpou')->label('ЄДРПОУ')->maxLength(20),

            self::tokenField()->helperText('Залиште порожнім, щоб не міняти збережений ключ.'),

            Toggle::make('is_active')->label('Активний')->default(true)->inline(false),
        ]);
    }

    /** Збережений ключ у форму не підставляється і порожнім значенням не затирається. */
    private static function tokenField(): TextInput
    {
        return TextInput::make('token')
            ->label('Ключ Monobank (X-Token)')
            ->password()
            ->revealable()
            ->autocomplete('new-password')
            ->maxLength(200)
            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
            ->dehydrated(fn (?string $state): bool => filled($state));
    }

    public static function tokenAction(): Action
    {
        return Action::make('token')
            ->label(fn (MonobankAccount $record): string => $record->hasToken() ? 'Замінити ключ' : 'Вставити ключ')
            ->icon('heroicon-o-key')
            ->modalHeading(fn (MonobankAccount $record): string => 'Ключ Monobank — '.$record->display_name)
            ->schema([
                self::tokenField()->required()->helperText('Ключ видає сам власник рахунку на api.monobank.ua. Зберігається зашифрованим.'),
            ])
            ->visible(fn (MonobankAccount $record): bool => self::canManage() && self::canEdit($record))
            ->action(function (MonobankAccount $record, array $data): void {
                $record->update(['token' => trim($data['token']), 'is_active' => true]);
                app(MonobankSync::class)->sync($record);
                self::notifyResult($record);
            });
    }

    public static function notifyResult(MonobankAccount $record): void
    {
        filled($record->last_error)
            ? Notification::make()->title($record->last_error)->danger()->send()
            : Notification::make()->title('Дані з Monobank отримано')->success()->send();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('display_name')->label('Назва')->searchable()->sortable(),
                TextColumn::make('user.name')->label('Менеджер')->sortable(),
                TextColumn::make('client_name')->label('Власник за даними банку')->placeholder('—'),
                TextColumn::make('status')
                    ->label('Стан')
                    ->badge()
                    ->state(fn (MonobankAccount $record): string => $record->statusLabel())
                    ->color(fn (MonobankAccount $record): string => $record->statusColor())
                    ->tooltip(fn (MonobankAccount $record): ?string => $record->last_error),
                TextColumn::make('balance')
                    ->label('Залишок')
                    ->state(fn (MonobankAccount $record): ?float => $record->balanceUah())
                    ->money('UAH', locale: 'uk')
                    ->placeholder('—'),
                TextColumn::make('synced_at')->label('Оновлено')->since()->placeholder('—'),
            ])
            ->striped()
            ->persistSortInSession()
            ->recordUrl(fn (MonobankAccount $record): string => static::getUrl('view', ['record' => $record]))
            ->recordActions([
                self::tokenAction(),
                ViewAction::make(),
                EditAction::make()->visible(fn (MonobankAccount $record): bool => self::canManage() && self::canEdit($record)),
            ]);
    }

    public static function getRelations(): array
    {
        return [TransactionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMonobankAccounts::route('/'),
            'view' => ViewMonobankAccount::route('/{record}'),
        ];
    }
}
