{{-- Історія дзвінків номера (вікно дії «Історія» на сторінці «Не прийняті»). Проста таблиця всередині модального вікна:
     у Filament немає вбудованого елемента «список рядків у модалці», тому власна розмітка. --}}
@php
    $th = 'padding:.4rem .6rem;border-bottom:1px solid #cfd8de;background:#f4f8fb;text-align:left;font-weight:600;';
    $td = 'padding:.4rem .6rem;border-bottom:1px solid #e6ecf0;vertical-align:top;';
    $min = (int) config('missed_calls.min_talk_seconds', 60);
@endphp
<div style="max-height:calc(100vh - 14rem);overflow-y:auto;font-size:.9rem;">
    @if ($calls->isEmpty())
        <p style="padding:1rem;">Дзвінків по цьому номеру в базі немає.</p>
    @else
        <table style="border-collapse:collapse;width:100%;">
            <thead>
                <tr>
                    <th style="{{ $th }}">Дата й час</th>
                    <th style="{{ $th }}">Напрямок</th>
                    <th style="{{ $th }}">Результат</th>
                    <th style="{{ $th }}">Розмова</th>
                    <th style="{{ $th }}">Співробітник</th>
                    <th style="{{ $th }}">На номер</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($calls as $c)
                    @php
                        $missed = $c->direction === 'in' && $c->disposition !== 'ANSWER';
                        $counted = $c->disposition === 'ANSWER' && $c->talk_seconds >= $min;
                    @endphp
                    <tr style="{{ $missed ? 'background:rgba(239,68,68,.07);' : ($counted ? 'background:rgba(34,197,94,.09);' : '') }}">
                        <td style="{{ $td }}">{{ $c->started_at->format('d.m.Y H:i:s') }}</td>
                        <td style="{{ $td }}">{{ $c->direction === 'in' ? 'Вхідний' : 'Вихідний' }}</td>
                        <td style="{{ $td }}">{{ \App\Models\BinotelCall::resultLabel($c->direction, $c->disposition) }}</td>
                        <td style="{{ $td }}">{{ \App\Models\BinotelCall::durationLabel($c->talk_seconds) }}@if ($counted) <span title="Розмова від {{ $min }} с — закриває пропущені">✓</span>@endif</td>
                        <td style="{{ $td }}">{{ $c->employee_name ?: '—' }}</td>
                        <td style="{{ $td }}">{{ $c->called_number ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p style="margin:.75rem .25rem 0;color:#6b7280;">Червоний рядок — пропущений вхідний; зелений — розмова від {{ $min }} с (після неї раніші пропущені не рахуються). Показано до 300 останніх дзвінків за ~62 дні.</p>
    @endif
</div>
