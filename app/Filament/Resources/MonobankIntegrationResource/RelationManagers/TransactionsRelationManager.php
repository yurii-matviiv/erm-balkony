<?php

namespace App\Filament\Resources\MonobankIntegrationResource\RelationManagers;

use App\Models\MonobankTransaction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    protected static ?string $title = 'Операції';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_at')->label('Дата')->dateTime('d.m.Y H:i', 'Europe/Kyiv')->sortable(),
                TextColumn::make('type')
                    ->label('Тип')
                    ->badge()
                    ->state(fn (MonobankTransaction $record): string => $record->amount > 0 ? 'Прихід' : 'Списання')
                    ->color(fn (MonobankTransaction $record): string => $record->amount > 0 ? 'success' : 'danger'),
                TextColumn::make('amount')
                    ->label('Сума')
                    ->state(fn (MonobankTransaction $record): float => $record->amount / 100)
                    ->money('UAH', locale: 'uk')
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('counter_name')->label('Контрагент')->searchable()->placeholder('—')->wrap(),
                TextColumn::make('description')
                    ->label('Призначення платежу')
                    ->description(fn (MonobankTransaction $record): ?string => $record->comment)
                    ->searchable(['description', 'comment'])
                    ->wrap(),
                TextColumn::make('counter_iban')->label('IBAN контрагента')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->persistSortInSession()
            ->striped()
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Операцій ще немає')
            ->emptyStateDescription('Вставте ключ і натисніть «Оновити з банку».');
    }
}
