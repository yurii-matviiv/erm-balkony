<x-filament-panels::page>
    {{-- Стандартний порядок (docs/ui/standards.md §3): бар періоду і вибору в одному рядку → таблиця --}}
    <div class="flex flex-wrap items-end gap-4">
        @include('filament.components.date-bar')

        @include('filament.components.bar-select', [
            'label' => 'Статус',
            'model' => 'statusFilter',
            'options' => $this->statusOptions(),
        ])

        @if ($this->canViewAll())
            @include('filament.components.checkbox-dropdown', [
                'label' => 'Менеджери',
                'model' => 'selectedManagers',
                'options' => $this->managerOptions(),
                'selected' => $selectedManagers,
                'toggle' => 'toggleAllManagers',
                'empty' => 'Немає менеджерів',
            ])
        @endif
    </div>

    {{ $this->table }}
</x-filament-panels::page>
