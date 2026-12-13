<?php

namespace App\Filament\Resources\SupplierResource\Pages;

use App\Filament\Concerns\PersistsPageState;
use App\Filament\Resources\SupplierResource;
use App\Models\Supplier;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSuppliers extends ListRecords
{
    use PersistsPageState;

    protected static string $resource = SupplierResource::class;

    /** Остання вкладка запам'ятовується в сесії (стандарт проєкту). */
    protected function persistedState(): array
    {
        return ['activeTab' => ['active', 'all']];
    }

    public function mount(): void
    {
        parent::mount();
        $this->restorePageState();
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'active';
    }

    /**
     * «Активні» — лише ті, з ким працюємо; «Усі» — разом із картками-дослідженнями.
     * Пошук завжди йде по ВСІХ постачальниках: коли щось введено в пошук, вкладка «Активні»
     * не обмежує список (активність видно за іконкою в першому стовпці).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'active' => Tab::make('Активні')
                ->icon('heroicon-o-check-circle')
                ->badge(Supplier::query()->where('is_active', true)->count())
                ->modifyQueryUsing(fn (Builder $query): Builder => filled($this->tableSearch)
                    ? $query
                    : $query->where('is_active', true)),
            'all' => Tab::make('Усі')
                ->badge(Supplier::query()->count()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            // Сторінки створення немає, тому дія відкривається модальним вікном.
            CreateAction::make()
                ->modalWidth('2xl')
                // Виконується ПІСЛЯ збереження в новій системі (див. SupplierResource::pushToLegacyIfRequested()).
                ->after(fn (Supplier $record, array $data) => SupplierResource::pushToLegacyIfRequested($record, $data))
                // Після створення одразу відкриваємо картку нового постачальника.
                ->successRedirectUrl(fn (Supplier $record): string => SupplierResource::getUrl('view', ['record' => $record])),
        ];
    }
}
