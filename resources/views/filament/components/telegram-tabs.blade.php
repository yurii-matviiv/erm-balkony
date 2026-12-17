{{-- Вкладки-посилання між сторінками Telegram. Дані: App\Support\TelegramTabs. --}}
<x-filament::tabs>
    @foreach (\App\Support\TelegramTabs::items($current) as $tab)
        <x-filament::tabs.item tag="a" :href="$tab['url']" :active="$tab['active']">
            {{ $tab['label'] }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
