{{--
    ІНСТРУКЦІЯ ДЛЯ МЕНЕДЖЕРА (одна на список заявок і картку заявки). Тут лише те, що має знати менеджер.
    Адміністраторська логіка (журнал кроків, Google, синхронізація) — НЕ тут: див. docs/STAGES.md і «i» у списку для адміна.
    Вкладки: додати файл у цю папку + один рядок у $tabs нижче. Тексти правити в окремих файлах вкладок.
    Правила змінюємо разом із docs/STAGES.md (розділ «Інструкція для менеджера»).
--}}
@php
    $tabs = [
        'steps'   => ['Заявка по кроках', 'filament.resources.lead-resource.manager-instruction.steps'],
        'type'    => ['Тип звернення', 'filament.resources.lead-resource.manager-instruction.appeal-type'],
        'source'  => ['Спосіб і ресурс', 'filament.resources.lead-resource.manager-instruction.appeal-source'],
        'fields'  => ['Поля картки', 'filament.resources.lead-resource.manager-instruction.fields'],
        'rules'   => ['Правила', 'filament.resources.lead-resource.manager-instruction.rules'],
    ];
    // Спільні стилі вкладок (inline, як у решті інструкцій: Tailwind-класи, яких немає в збірці, у модалці не спрацюють).
    $h  = 'font-size:1.2rem;font-weight:600;margin:1.6rem 0 .5rem;';
    $p  = 'font-size:1rem;line-height:1.6;margin:.4rem 0;';
    $li = 'font-size:1rem;line-height:1.6;margin:.25rem 0;';
    $stripe = fn (string $color) => "border-left:4px solid {$color};padding:.5rem 1rem;margin:.8rem 0;";
@endphp
<div x-data="{ tab: 'steps' }" style="max-width:60rem;margin:0 auto;padding:.5rem 1rem 2rem;">
    <div style="display:flex;flex-wrap:wrap;gap:.4rem;border-bottom:1px solid #cfd8de;margin-bottom:1rem;">
        @foreach ($tabs as $key => [$label])
            <button type="button" x-on:click="tab = '{{ $key }}'"
                    x-bind:style="tab === '{{ $key }}' ? 'font-weight:600;border-bottom:3px solid #2e86c1;color:#1b2631;' : 'color:#566573;border-bottom:3px solid transparent;'"
                    style="padding:.5rem .9rem;font-size:1rem;background:none;border:none;cursor:pointer;">
                {{ $label }}
            </button>
        @endforeach
    </div>
    <div style="max-height:calc(100vh - 14rem);overflow-y:auto;padding-right:.5rem;">
        @foreach ($tabs as $key => [$label, $view])
            <div x-show="tab === '{{ $key }}'" @if (! $loop->first) x-cloak @endif>
                @include($view)
            </div>
        @endforeach
    </div>
</div>
