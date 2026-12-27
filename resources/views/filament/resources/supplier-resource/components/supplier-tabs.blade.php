{{-- Вкладки картки постачальника (вигляд глобальний, docs/ui/standards.md 4.1). --}}
<x-filament::tabs>
    @foreach (\App\Filament\Resources\SupplierResource\Pages\ViewSupplier::TABS as $key => $label)
        <x-filament::tabs.item :active="$this->activeTab === $key" wire:click="setTab('{{ $key }}')">
            {{ $label }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
