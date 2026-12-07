@php
    // Українські числа: пробіл між тисячами.
    $money = fn (float $v): string => number_format($v, 0, ',', ' ') . ' ₴';
    $pct   = fn (?float $v): string => $v === null ? '—' : number_format($v, 1, ',', ' ') . '%';
    $share = fn (float $v): string => $total['total'] > 0 ? number_format($v / $total['total'] * 100, 1, ',', ' ') . '% від суми' : '—';

    // Інлайн-стилі навмисно (як на «Оборот постачальників»): Tailwind-збірка не містить довільних утиліт.
    $label = 'font-size:.7rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase;opacity:.6;';
    // Поля — пласкі, як у барі дат (docs/ui/date-filter.md).
    $dbStyle = 'border:1px solid #cfd8de;border-radius:3px;box-shadow:none;height:2.5rem;';
@endphp
<x-filament-panels::page>

    {{-- Рядок без виплат постачальнику: легкий червоний фон (дані, імовірно, неповні). --}}
    <style>
        .fi-ta-table tr.oa-row-no-supplier > td { background-color: color-mix(in srgb, var(--danger-500) 10%, transparent); }
    </style>

    {{-- 1. Період (стандартний бар дат) --}}
    @include('filament.components.date-bar')

    {{-- 2. Менеджери: усі активні, за замовчуванням усі відмічені --}}
    <div>
        <div class="flex flex-wrap items-end gap-4">
            <div class="flex flex-col gap-1">
                <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Менеджери</label>
                <div class="flex flex-wrap items-center gap-2 bg-white dark:bg-gray-800" style="{{ $dbStyle }}padding:0 .75rem;">
                    @foreach ($managers as $id => $name)
                        <label class="flex items-center gap-2 text-sm text-gray-950 dark:text-gray-200" style="cursor:pointer;margin-right:.75rem;" wire:key="mgr-{{ $id }}">
                            <input type="checkbox" wire:model.live="selectedManagers" value="{{ $id }}" style="border-radius:3px;">
                            {{ \App\Filament\Pages\Finance\OrdersAnalytics::surname($name) }}
                        </label>
                    @endforeach
                    @if ($managers->isEmpty())
                        <span class="text-sm text-gray-500 dark:text-gray-400">Активних менеджерів немає</span>
                    @endif
                </div>
            </div>
            <div class="flex items-center gap-3" style="height:2.5rem;">
                <x-filament::link tag="button" wire:click="selectAllManagers" size="sm">Усі</x-filament::link>
                <x-filament::link tag="button" wire:click="clearManagers" size="sm" color="gray">Зняти всіх</x-filament::link>
            </div>
        </div>
    </div>

    {{-- 3. Підсумки за вибраним відбором: рядок 1 — результат, рядок 2 — витрати (колонки однакової ширини) --}}
    @php
        $rows = [
            [
                ['label' => 'Замовлень', 'value' => number_format($total['orders'], 0, ',', ' '), 'sub' => 'із сумою більше 0', 'hero' => false],
                ['label' => 'Сума замовлень', 'value' => $money($total['total']), 'sub' => 'оборот', 'hero' => true],
                ['label' => 'Середній чек', 'value' => $total['avg_check'] ? $money($total['avg_check']) : '—', 'sub' => 'сума ÷ кількість замовлень', 'hero' => false],
                ['label' => 'Прибуток', 'value' => $money($total['profit']), 'sub' => $pct($total['profit_pct']) . ' від суми' . ($total['no_supplier'] ? ' · без даних постачальника: ' . $total['no_supplier'] : ''), 'hero' => true],
            ],
            [
                ['label' => 'Постачальники', 'value' => $money($total['supplier']), 'sub' => $share($total['supplier']), 'hero' => false],
                ['label' => 'ЗП менеджерів', 'value' => $money($total['manager']), 'sub' => $share($total['manager']), 'hero' => false],
                ['label' => 'ЗП монтажників', 'value' => $money($total['installer']), 'sub' => $share($total['installer']), 'hero' => false],
            ],
        ];
    @endphp
    @foreach ($rows as $cards)
        {{-- auto-fill (не auto-fit): у рядку з меншою кількістю карток колонки лишаються тієї ж ширини, що й угорі --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(13rem,1fr));gap:1rem;">
            @foreach ($cards as $k)
                <div class="bg-white dark:bg-gray-900" style="border:1px solid rgba(128,128,128,.22);border-radius:6px;padding:1rem 1.15rem;{{ $k['hero'] ? 'border-left:4px solid var(--primary-500);' : '' }}">
                    <span style="{{ $label }}" class="text-gray-950 dark:text-white">{{ $k['label'] }}</span>
                    <div style="font-size:1.6rem;line-height:1.15;font-weight:700;margin-top:.5rem;{{ $k['hero'] ? 'color:var(--primary-600);' : '' }}" class="{{ $k['hero'] ? '' : 'text-gray-950 dark:text-white' }}">{{ $k['value'] }}</div>
                    <div style="font-size:.75rem;margin-top:.25rem;" class="text-gray-500 dark:text-gray-400">{{ $k['sub'] }}</div>
                </div>
            @endforeach
        </div>
    @endforeach

    {{-- 4. Таблиця замовлень --}}
    {{ $this->table }}

</x-filament-panels::page>
