<x-filament-panels::page>
    {{-- Вхід у розділи Telegram. Нова сторінка додається в TelegramHub::sections(). --}}
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:1.5rem;">
        @foreach ($this->sections() as $section)
            <x-filament::section :heading="$section['title']">
                <div class="space-y-4">
                    <p class="text-sm text-gray-700 dark:text-gray-200">{{ $section['text'] }}</p>
                    <x-filament::button tag="a" :href="$section['url']">{{ $section['button'] }}</x-filament::button>
                </div>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
