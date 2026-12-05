<x-filament-panels::page>
    <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
        Тестовий режим: сторінку бачиш лише ти. Повідомлення надсилається тільки коли ти натискаєш «Тест» у рядку користувача.
    </div>

    <div @if ($this->needsPolling() && $this->service()->enabled()) wire:poll.5s="refreshStatus" @endif class="space-y-6">
        <x-filament::section heading="1. Підключення Telegram">
            @if (! $this->service()->enabled())
                <p class="flex items-center gap-2 text-sm text-danger-600">
                    <x-filament::icon icon="heroicon-o-x-circle" class="h-5 w-5" />
                    Бот не налаштований: перевір TELEGRAM_ENABLED і TELEGRAM_TASKS_BOT_TOKEN у .env.
                </p>
            @elseif ($this->isLinked())
                <div class="flex items-center justify-between gap-3">
                    <p class="flex items-center gap-2 text-sm font-medium text-success-600">
                        <x-filament::icon icon="heroicon-o-check-circle" class="h-6 w-6" />
                        Бот активний: Telegram підключено {{ auth()->user()->telegram_linked_at?->timezone('Europe/Kyiv')->format('d.m.Y H:i') }}
                    </p>
                    <x-filament::link tag="button" color="gray" size="sm" wire:click="unlink">Відключити</x-filament::link>
                </div>
                @if ($url = $this->linkUrl())
                    <div class="mt-4 space-y-2 border-t border-gray-200 pt-3 dark:border-white/10">
                        <p class="text-xs text-gray-500">Твоє посилання для підключення (для перевірки, як воно виглядає й працює):</p>
                        <x-filament::button tag="a" :href="$url" target="_blank" icon="heroicon-o-paper-airplane">Підключитись</x-filament::button>
                        <p class="select-all break-all text-xs text-gray-500">{{ $url }}</p>
                    </div>
                @endif
            @else
                <p class="flex items-center gap-2 text-sm text-warning-600">
                    <x-filament::icon icon="heroicon-o-clock" class="h-6 w-6" />
                    Очікую підключення. Сторінка сама побачить його.
                </p>
                @if ($url = $this->linkUrl())
                    <div class="mt-3">
                        <x-filament::button tag="a" :href="$url" target="_blank" icon="heroicon-o-paper-airplane">Підключитись</x-filament::button>
                    </div>
                @endif
            @endif
        </x-filament::section>

        <x-filament::section heading="2. Користувачі (керівники й менеджери)">
            {{ $this->table }}
        </x-filament::section>
    </div>
</x-filament-panels::page>
