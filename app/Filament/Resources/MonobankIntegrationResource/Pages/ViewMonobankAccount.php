<?php

namespace App\Filament\Resources\MonobankIntegrationResource\Pages;

use App\Filament\Resources\MonobankIntegrationResource;
use App\Models\MonobankAccount;
use App\Services\Monobank\MonobankSync;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ViewMonobankAccount extends ViewRecord
{
    protected static string $resource = MonobankIntegrationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync')
                ->label('Оновити з банку')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (MonobankAccount $record): bool => $record->hasToken() && $record->is_active && MonobankIntegrationResource::canManage())
                ->action(function (MonobankAccount $record) {
                    if (! app(MonobankSync::class)->sync($record)) {
                        Notification::make()->title('Зачекайте хвилину: банк не дозволяє частіше')->warning()->send();

                        return;
                    }

                    MonobankIntegrationResource::notifyResult($record);

                    return redirect(MonobankIntegrationResource::getUrl('view', ['record' => $record]));
                }),
            MonobankIntegrationResource::tokenAction(),
            EditAction::make()
                ->label('Редагувати')
                ->modalHeading('Редагувати акаунт Monobank')
                ->visible(fn (): bool => MonobankIntegrationResource::canManage()),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Дані акаунту')->columns(3)->schema([
                TextEntry::make('display_name')->label('Назва'),
                TextEntry::make('user.name')->label('Менеджер / ФОП'),
                TextEntry::make('edrpou')->label('ЄДРПОУ')->placeholder('—'),
                TextEntry::make('status')
                    ->label('Стан')
                    ->badge()
                    ->state(fn (MonobankAccount $record): string => $record->statusLabel())
                    ->color(fn (MonobankAccount $record): string => $record->statusColor()),
                TextEntry::make('iban')
                    ->label('IBAN')
                    ->state(fn (MonobankAccount $record): array => array_filter(array_column($record->accounts ?? [], 'iban')))
                    ->listWithLineBreaks()
                    ->copyable()
                    ->placeholder('—'),
                TextEntry::make('client_name')->label('Власник за даними банку')->placeholder('—'),
                TextEntry::make('bank_accounts_list')
                    ->label('Рахунки за цим ключем')
                    ->state(fn (MonobankAccount $record): array => $record->bankAccountLines())
                    ->listWithLineBreaks()
                    ->placeholder('—'),
                TextEntry::make('last_error')->label('Помилка')->color('danger')->placeholder('—'),
            ]),
            Section::make('Баланс і обороти')->columns(3)->schema([
                TextEntry::make('balance')
                    ->label('Залишок')
                    ->state(fn (MonobankAccount $record): ?float => $record->balanceUah())
                    ->money('UAH', locale: 'uk')
                    ->placeholder('—'),
                TextEntry::make('income')
                    ->label('Надійшло за 30 днів')
                    ->state(fn (MonobankAccount $record): float => $record->turnoverUah(true))
                    ->money('UAH', locale: 'uk'),
                TextEntry::make('expense')
                    ->label('Списано за 30 днів')
                    ->state(fn (MonobankAccount $record): float => $record->turnoverUah(false))
                    ->money('UAH', locale: 'uk'),
            ]),
        ]);
    }
}
