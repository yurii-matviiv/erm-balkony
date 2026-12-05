<div class="space-y-3 text-sm">
    @if ($url)
        <p>Надішли людині це посилання. Вона натискає «Підключитись» і <b>Start</b> у боті, після чого статус у таблиці зміниться сам.</p>
        <x-filament::button tag="a" :href="$url" target="_blank" icon="heroicon-o-paper-airplane">Підключитись</x-filament::button>
        <p class="select-all break-all rounded-lg bg-gray-100 p-3 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">{{ $url }}</p>
    @else
        <p class="text-danger-600">Бот не налаштований.</p>
    @endif
</div>
