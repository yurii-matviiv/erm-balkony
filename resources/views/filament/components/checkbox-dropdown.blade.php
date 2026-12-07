{{-- Стандартний вибір КІЛЬКОХ значень над таблицею (docs/ui/standards.md §4.3в): випадаючий список із чекбоксами.
     Вигляд — як у барі дат: підпис малим сірим текстом над полем, поле 2.5rem, межа 1px, радіус 3px, без тіні.
     Логіка: перший чекбокс «Усі» відмічає всіх, а якщо відмічені всі — знімає всіх; знято будь-кого — «Усі» знімається сам.
     Params: $label, $model (публічна масивна властивість Livewire зі ключами), $options [ключ => підпис],
             $selected (масив ключів, що відмічені), $toggle (метод сторінки, що перемикає «Усі»), $empty (текст, якщо options порожні),
             $counts (необов'язково: [ключ => кількість] — показується біля кожного варіанта, біля «Усі» — сума, це 100%; біля варіантів «кількість / частка від суми»). --}}
@php
    $dbStyle = 'border:1px solid #cfd8de;border-radius:3px;box-shadow:none;height:2.5rem;';
    $options = collect($options);
    $selectedKeys = collect($selected)->map(fn ($k) => (string) $k);
    $picked = $options->filter(fn ($text, $key) => $selectedKeys->contains((string) $key));
    $counts = isset($counts) ? collect($counts) : null;
    // Сума всіх варіантів = 100%; біля кожного варіанта «кількість / частка».
    $countsTotal = $counts ? (int) $counts->sum() : 0;
    $countText = fn (int $n): string => number_format($n, 0, ',', ' ') . ' / '
        . ($countsTotal > 0 ? number_format($n / $countsTotal * 100, 1, ',', ' ') : '0') . '%';
    $allSelected = $options->isNotEmpty() && $picked->count() === $options->count();
    $summary = match (true) {
        $options->isEmpty() => $empty ?? 'Немає варіантів',
        $allSelected => 'Усі',
        $picked->isEmpty() => 'Ніхто не вибраний',
        $picked->count() <= 2 => $picked->implode(', '),
        default => $picked->count() . ' з ' . $options->count(),
    };
@endphp
<div class="flex flex-col gap-1">
    <label class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</label>
    <x-filament::dropdown placement="bottom-start">
        <x-slot name="trigger">
            <button type="button" class="flex items-center justify-between gap-3 bg-white px-3 text-sm text-gray-950 dark:bg-gray-800 dark:text-gray-200" style="{{ $dbStyle }}min-width:13rem;cursor:pointer;">
                <span>{{ $summary }}</span>
                <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4" />
            </button>
        </x-slot>

        <div style="padding:.5rem .75rem;min-width:14rem;">
            <label class="flex items-center gap-2 text-sm font-medium text-gray-950 dark:text-gray-200" style="cursor:pointer;padding:.25rem 0;">
                <input type="checkbox" wire:click="{{ $toggle }}" @checked($allSelected) style="border-radius:3px;">
                <span class="flex-1">Усі</span>
                @if ($counts)
                    <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ $countText($countsTotal) }}</span>
                @endif
            </label>
            <div style="border-top:1px solid rgba(128,128,128,.22);margin:.35rem 0;"></div>
            @foreach ($options as $key => $text)
                <label class="flex items-center gap-2 text-sm text-gray-950 dark:text-gray-200" style="cursor:pointer;padding:.25rem 0;" wire:key="{{ $model }}-{{ $key }}">
                    <input type="checkbox" wire:model.live="{{ $model }}" value="{{ $key }}" style="border-radius:3px;">
                    <span class="flex-1">{{ $text }}</span>
                    @if ($counts)
                        <span class="text-xs text-gray-500 dark:text-gray-400" style="{{ (int) ($counts[$key] ?? 0) === 0 ? 'opacity:.5;' : '' }}">{{ $countText((int) ($counts[$key] ?? 0)) }}</span>
                    @endif
                </label>
            @endforeach
        </div>
    </x-filament::dropdown>
</div>
