{{-- Вкладка «Спосіб і ресурс». Списки беруться з тих самих довідників, що й поля картки (Lead::sourceOptions, Lead::siteSourceOptions). --}}
<div style="{{ $h }}">Спосіб звернення</div>
<p style="{{ $p }}">Це те, <strong>яким чином</strong> клієнт до нас звернувся. Часто система ставить його сама (за дзвінком або формою сайту) — перевірте й виправте, якщо не так.</p>
@php
    $sourceHints = [
        'call' => 'клієнт нам подзвонив (найчастіший варіант)',
        'site' => 'клієнт залишив заявку на сайті',
        'office_visit' => 'клієнт прийшов в офіс',
        'referral' => 'контакт клієнта нам передали',
        'binotel_chat' => 'клієнт написав у чат на сайті',
        'binotel_call' => 'клієнт замовив зворотний дзвінок, і подзвонив робот',
        'fb_lead_ads' => 'заявка з форми у фейсбуку',
        'fb_chat' => 'клієнт написав у чат фейсбуку',
    ];
@endphp
<ul style="padding-left:1.4rem;list-style:disc;">
    @foreach (\App\Models\Lead::sourceOptions() as $key => $label)
        <li style="{{ $li }}"><strong>{{ $label }}</strong>@isset($sourceHints[$key]) — {{ $sourceHints[$key] }}@endisset</li>
    @endforeach
</ul>

<div style="{{ $h }}">Ресурс</div>
<p style="{{ $p }}">Це <strong>місце, де клієнт був, коли звернувся</strong>, і з якого нашого сайту чи бренду він до нас прийшов. Є дві групи — «Балкони та Вікна» і «Авікон». У кожній однакові варіанти:</p>
<ul style="padding-left:1.4rem;list-style:disc;">
    @foreach (\App\Models\Lead::siteSourceOptions() as $group => $options)
        <li style="{{ $li }}"><strong>{{ $group }}:</strong> {{ implode('; ', array_values($options)) }}</li>
    @endforeach
</ul>
<p style="{{ $p }}"><strong>Приклад 1.</strong> Клієнт подав заявку на нашому сайті «Балкони та Вікна» — ресурс «Заявка з сайту "Балкони та Вікна"».</p>
<p style="{{ $p }}"><strong>Приклад 2.</strong> Клієнт писав у чат на сайті «Авікон» — ресурс «чат з сайту "Авікон"».</p>
<p style="{{ $p }}"><strong>Клієнт подзвонив.</strong> Запитайте, звідки він узяв наш номер, і оберіть відповідний ресурс.</p>
<p style="{{ $p }}"><strong>Візит в офіс.</strong> Спитайте, звідки клієнт про нас дізнався (сайт, фейсбук, реклама, рекомендація), і оберіть ресурс.</p>
<div style="{{ $stripe('#dc3545') }}"><strong>Не знаєте, як заповнити — краще подзвоніть і запитайте!</strong></div>
