<x-filament-panels::page>
    @php($delivery = $this->delivery())

    <div class="space-y-6">
        <x-filament::section heading="Як працює помічник по заявках">
            <div class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                <p>Бот «Помічник БТВ» переглядає заявки менеджерів за простими правилами (без штучного інтелекту) і пише в Telegram, що менеджер може зробити, щоб покращити продажі. Нижче кожне правило окремим блоком.</p>
                <p>
                    <span class="font-medium">Стан:</span> {{ $delivery['enabled'] ? 'увімкнено' : 'вимкнено' }}.
                    <span class="font-medium">Кому:</span> {{ $delivery['positions'] ? implode(', ', $delivery['positions']) : 'нікому' }} (менеджер бачить свої заявки, керівник бачить заявки всіх менеджерів).
                    <span class="font-medium">Коли:</span> {{ $delivery['times'] }}, {{ $delivery['workdays_only'] ? 'лише в робочий час компанії (пн–пт 10:00–18:00, сб 10:00–15:00)' : 'без обмеження робочим часом' }}.
                    <span class="font-medium">Скільки:</span> по {{ $delivery['max_hints'] }} заявці за раз на кожне правило, окремим повідомленням на правило (одне про «На потім», інше про скасовані); найсвіжіша заявка першою. Менеджер виправила її, наступного разу приходить наступна, так поступово розбирається вся черга. Якщо підказок немає, повідомлення не йде.
                </p>
                <p class="text-xs text-gray-500">Кому й коли надсилати, змінюється на сторінці «Звіти в Telegram» (рядок «Менеджеру: підказки по заявках»). Тут налаштувань немає.</p>
                <p>
                    <span class="font-medium">Що пропускає (для всіх правил):</span> заявки з типом замовлення
                    {{ implode(', ', array_map(fn ($t) => '«'.$t.'»', \App\Services\Reports\Types\ManagerHintsReport::IGNORED_SERVICE_TYPES)) }},
                    підказок по них немає. Якщо в заявки кілька типів і серед них є такий, вона теж пропускається.
                </p>
            </div>
        </x-filament::section>

        @foreach ($this->rules() as $rule)
            <x-filament::section :heading="$rule['title']">
                <x-slot name="afterHeader">
                    <x-filament::button color="gray" size="sm" icon="heroicon-o-paper-airplane" wire:click="mountAction('sendTest')">
                        Надіслати тест мені
                    </x-filament::button>
                </x-slot>

                <div class="space-y-4 text-sm text-gray-700 dark:text-gray-200">
                    <div>
                        <p class="font-medium">Коли спрацьовує</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach ($rule['checks'] as $check)
                                <li>{{ str_replace('N днів', $rule['days'].' днів', $check) }}</li>
                            @endforeach
                        </ul>
                    </div>

                    <div>
                        <p class="font-medium">Що отримує менеджер</p>
                        <p class="mt-1">Спершу коротка довідка про заявку (номер, клієнт, адреса), потім виділений рядок із проблемою:</p>
                        <p class="mt-1 font-semibold">🕒 {{ $rule['problem'] }}</p>
                        <p class="mt-1">Нижче окремим абзацом порада, що зробити. Формулювання чергуються, щоб тексти не повторювались:</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach ($rule['actions'] as $action)
                                <li>{{ $action }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-1">Під текстом дві кнопки: «➕ Додати нагадування» і перегляд заявки (обидві ведуть у стару CRM). Керівнику приходить те саме без поради й без кнопки нагадування, окремим повідомленням на кожного менеджера.</p>
                    </div>

                    <div>
                        <p class="font-medium">Навіщо</p>
                        <p class="mt-1">{{ $rule['why'] }}</p>
                    </div>
                </div>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
