<x-filament-panels::page>
    @php($u = $this->record())
    @php($s = $this->summary())

    <x-filament::section heading="Підключення і активність за {{ \App\Filament\Pages\TelegramUserActivity::DAYS }} днів">
        @if (! $u)
            <p class="text-sm text-gray-500">Користувача не знайдено.</p>
        @else
            <dl class="grid grid-cols-2 gap-4 text-sm md:grid-cols-4">
                <div>
                    <dt class="text-gray-500">Ролі</dt>
                    <dd class="font-medium">{{ $u->roles->pluck('name')->implode(', ') ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Бот АІ-помічник</dt>
                    <dd class="font-medium">{{ $u->telegram_linked_at ? 'підключено '.$u->telegram_linked_at->timezone('Europe/Kyiv')->format('d.m.Y H:i') : 'не підключено' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Остання активність</dt>
                    <dd class="font-medium">{{ $s['last_click'] ? $s['last_click']->format('d.m.Y H:i').' ('.$s['last_click']->diffForHumans().')' : 'ще не натискав' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Повідомлень / натискань</dt>
                    <dd class="font-medium {{ $s['messages'] > 0 && $s['clicks'] === 0 ? 'text-danger-600' : '' }}">{{ $s['messages'] }} / {{ $s['clicks'] }}</dd>
                </div>
            </dl>
        @endif
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
