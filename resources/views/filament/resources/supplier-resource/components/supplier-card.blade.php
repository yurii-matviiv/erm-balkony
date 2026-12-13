@php
    /** @var \App\Models\Supplier|null $supplier */
    $supplier = $getRecord();
    $supplier->loadMissing(['contacts' => fn ($q) => $q->orderBy('id'), 'paymentProfiles' => fn ($q) => $q->orderBy('id')]);
    $can = \App\Filament\Resources\SupplierResource::canEdit($supplier);

    $words = preg_split('/\s+/u', trim((string) $supplier->name)) ?: [];
    $initials = mb_strtoupper(mb_substr($words[0] ?? '', 0, 1).mb_substr($words[1] ?? '', 0, 1));

    $digits = fn (?string $v): string => \App\Support\Phone::digits($v);
    // Telegram: @нік -> t.me/нік; номер телефону -> t.me/+номер; інакше без посилання.
    $tgLink = function (?string $v) use ($digits): ?string {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^@?([A-Za-z0-9_]{4,})$/', $v, $m) && ! ctype_digit($m[1])) {
            return 'https://t.me/'.$m[1];
        }
        return $digits($v) !== '' ? 'https://t.me/+'.$digits($v) : null;
    };
    $block = 'border:1px solid var(--gray-200);border-radius:3px;padding:6px 16px 10px;margin-bottom:12px;';
    $grid = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));column-gap:24px;';
@endphp

<div style="max-width:1100px;">
    {{-- Шапка: хто це, коли створено. Назва теж редагується на місці. --}}
    <div style="display:flex;gap:14px;align-items:center;padding-bottom:12px;border-bottom:1px solid var(--gray-200);">
        <div style="flex:none;width:48px;height:48px;display:flex;align-items:center;justify-content:center;background:var(--primary-100);color:var(--primary-700);font-weight:600;font-size:16px;">{{ $initials ?: '—' }}</div>
        <div style="min-width:0;">
            <span class="font-semibold text-gray-950 dark:text-white" style="font-size:16px;">{{ $supplier->name ?: '—' }}</span>
            <div class="text-xs text-gray-500">
                постачальник #{{ $supplier->id }} · створено {{ $supplier->created_at?->format('d.m.Y H:i') ?? '—' }}
            </div>
        </div>

        {{-- Працюємо з ним / лише картка (дослідження). Зберігається одразу. --}}
        <div style="margin-left:auto;display:flex;align-items:center;gap:10px;flex:none;">
            @if ($supplier->is_active)
                <x-filament::icon icon="heroicon-s-check-circle" style="width:22px;height:22px;color:var(--success-600);" />
            @else
                <x-filament::icon icon="heroicon-o-minus-circle" style="width:22px;height:22px;color:var(--gray-400);" />
            @endif
            <span class="text-sm" style="color:{{ $supplier->is_active ? 'var(--success-700)' : 'var(--gray-500)' }};">
                {{ $supplier->is_active ? 'Працюємо з ним' : 'Не працюємо (дослідження)' }}
            </span>
            @if ($can)
                <button type="button" role="switch" aria-checked="{{ $supplier->is_active ? 'true' : 'false' }}"
                        title="{{ $supplier->is_active ? 'Позначити як неактивного' : 'Позначити, що працюємо з ним' }}"
                        wire:click="setActive({{ $supplier->is_active ? 'false' : 'true' }})"
                        style="position:relative;width:40px;height:22px;border-radius:11px;border:0;cursor:pointer;background:{{ $supplier->is_active ? 'var(--success-600)' : 'var(--gray-300)' }};">
                    <span style="position:absolute;top:2px;left:{{ $supplier->is_active ? '20px' : '2px' }};width:18px;height:18px;border-radius:50%;background:#fff;transition:left .15s;"></span>
                </button>
            @endif
        </div>
    </div>

    {{-- Основне --}}
    <h3 class="text-sm font-semibold text-gray-950 dark:text-white" style="margin:18px 0 6px;">Основне</h3>
    <div style="{{ $block }}">
        <div style="{{ $grid }}">
            <x-inline-edit model="supplier" :id="$supplier->id" field="name" :value="$supplier->name" label="Назва постачальника" icon="heroicon-o-building-office-2" :editable="$can" />
            <x-inline-edit model="supplier" :id="$supplier->id" field="website" :value="$supplier->website" label="Сайт" icon="heroicon-o-globe-alt" type="url" :editable="$can"
                :link="$supplier->website" link-title="Відкрити сайт" />
            <x-inline-edit model="supplier" :id="$supplier->id" field="request_form_url" :value="$supplier->request_form_url" label="Форма запиту" icon="heroicon-o-document-text" type="url" :editable="$can"
                :link="$supplier->request_form_url" link-title="Відкрити форму запиту" />
            <x-inline-edit model="supplier" :id="$supplier->id" field="notes" :value="$supplier->notes" label="Нотатки" icon="heroicon-o-chat-bubble-bottom-center-text" :multiline="true" :editable="$can" />
        </div>
    </div>

    {{-- Контакти --}}
    <div style="display:flex;align-items:center;justify-content:space-between;margin:22px 0 6px;">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Контакти <span class="text-gray-500" style="font-weight:400;">· {{ $supplier->contacts->count() }}</span></h3>
        @if ($can)
            <button type="button" wire:click="mountAction('addContact')" class="text-sm text-primary-600 hover:underline" style="display:inline-flex;gap:4px;align-items:center;">
                <x-filament::icon icon="heroicon-o-plus" style="width:16px;height:16px;" /> Додати контакт
            </button>
        @endif
    </div>

    @forelse ($supplier->contacts as $contact)
        <div style="{{ $block }}" wire:key="contact-{{ $contact->id }}">
            <div style="display:flex;align-items:center;justify-content:space-between;padding:8px 0 0;">
                <span class="text-xs text-gray-500">Контакт #{{ $loop->iteration }}</span>
                @if ($can)
                    <button type="button" title="Видалити контакт" wire:click="mountAction('deleteContact', { id: {{ $contact->id }} })" class="text-gray-400 hover:text-danger-600">
                        <x-filament::icon icon="heroicon-o-trash" style="width:18px;height:18px;" />
                    </button>
                @endif
            </div>
            <div style="{{ $grid }}">
                <x-inline-edit model="contact" :id="$contact->id" field="name" :value="$contact->name" label="Ім'я" icon="heroicon-o-user" :editable="$can" />
                <x-inline-edit model="contact" :id="$contact->id" field="position" :value="$contact->position" label="Посада" icon="heroicon-o-briefcase" :editable="$can" />
                <x-inline-edit model="contact" :id="$contact->id" field="phone" :value="\App\Support\Phone::format($contact->phone)" mask="phone" label="Основний телефон" icon="heroicon-o-phone" type="tel" :editable="$can"
                    :link="$digits($contact->phone) !== '' ? 'tel:+'.$digits($contact->phone) : null" link-icon="heroicon-o-phone-arrow-up-right" link-title="Подзвонити" />
                <x-inline-edit model="contact" :id="$contact->id" field="phone2" :value="\App\Support\Phone::format($contact->phone2)" mask="phone" label="Додатковий телефон" icon="heroicon-o-device-phone-mobile" type="tel" :editable="$can"
                    :link="$digits($contact->phone2) !== '' ? 'tel:+'.$digits($contact->phone2) : null" link-icon="heroicon-o-phone-arrow-up-right" link-title="Подзвонити" />
                <x-inline-edit model="contact" :id="$contact->id" field="email" :value="$contact->email" label="Електронна пошта" icon="heroicon-o-envelope" type="email" :editable="$can"
                    :link="filled($contact->email) ? 'mailto:'.$contact->email : null" link-icon="heroicon-o-paper-airplane" link-title="Написати листа" />
                <x-inline-edit model="contact" :id="$contact->id" field="viber" :value="\App\Support\Phone::format($contact->viber)" mask="phone" label="Viber (номер телефону)" icon="heroicon-o-chat-bubble-left-right" type="tel" :editable="$can" :copy-from="\App\Support\Phone::format($contact->phone)"
                    :link="$digits($contact->viber) !== '' ? 'viber://chat?number=%2B'.$digits($contact->viber) : null" link-icon="heroicon-o-chat-bubble-oval-left" link-title="Відкрити Viber" />
                <x-inline-edit model="contact" :id="$contact->id" field="telegram" :value="\App\Support\Phone::format($contact->telegram)" label="Telegram (номер або @нік)" icon="heroicon-o-at-symbol" :editable="$can" :copy-from="\App\Support\Phone::format($contact->phone)"
                    :link="$tgLink($contact->telegram)" link-icon="heroicon-o-paper-airplane" link-title="Відкрити Telegram" />
                <x-inline-edit model="contact" :id="$contact->id" field="comment" :value="$contact->comment" label="Коментар" icon="heroicon-o-chat-bubble-bottom-center-text" :multiline="true" :editable="$can" />
            </div>
        </div>
    @empty
        <div class="text-sm text-gray-500" style="{{ $block }}padding-top:12px;">Контактів ще немає.</div>
    @endforelse

    {{-- Платіжні профілі --}}
    <div style="display:flex;align-items:center;justify-content:space-between;margin:22px 0 6px;">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Платіжні профілі <span class="text-gray-500" style="font-weight:400;">· {{ $supplier->paymentProfiles->count() }}</span></h3>
        @if ($can)
            <button type="button" wire:click="mountAction('addPaymentProfile')" class="text-sm text-primary-600 hover:underline" style="display:inline-flex;gap:4px;align-items:center;">
                <x-filament::icon icon="heroicon-o-plus" style="width:16px;height:16px;" /> Додати платіжний профіль
            </button>
        @endif
    </div>

    @forelse ($supplier->paymentProfiles as $profile)
        <div style="{{ $block }}" wire:key="profile-{{ $profile->id }}">
            <div style="display:flex;align-items:center;justify-content:space-between;padding:8px 0 0;">
                <span class="text-xs text-gray-500">Профіль #{{ $loop->iteration }}</span>
                @if ($can)
                    <button type="button" title="Видалити платіжний профіль" wire:click="mountAction('deletePaymentProfile', { id: {{ $profile->id }} })" class="text-gray-400 hover:text-danger-600">
                        <x-filament::icon icon="heroicon-o-trash" style="width:18px;height:18px;" />
                    </button>
                @endif
            </div>
            <div style="{{ $grid }}">
                <x-inline-edit model="profile" :id="$profile->id" field="payer_name" :value="$profile->payer_name" label="Платник (ФОП/юр. особа)" icon="heroicon-o-building-library" :editable="$can" />
                <x-inline-edit model="profile" :id="$profile->id" field="tax_id" :value="$profile->tax_id" label="ЄДРПОУ/ІПН" icon="heroicon-o-identification" :editable="$can" />
                <x-inline-edit model="profile" :id="$profile->id" field="bank_name" :value="$profile->bank_name" label="Банк" icon="heroicon-o-banknotes" :editable="$can" />
                <x-inline-edit model="profile" :id="$profile->id" field="iban" :value="$profile->iban" label="IBAN" icon="heroicon-o-credit-card" :editable="$can" />
                <x-inline-edit model="profile" :id="$profile->id" field="mfo" :value="$profile->mfo" label="МФО" icon="heroicon-o-hashtag" :editable="$can" />
                <x-inline-edit model="profile" :id="$profile->id" field="comment" :value="$profile->comment" label="Коментар" icon="heroicon-o-chat-bubble-bottom-center-text" :multiline="true" :editable="$can" />
            </div>
        </div>
    @empty
        <div class="text-sm text-gray-500" style="{{ $block }}padding-top:12px;">Платіжних профілів ще немає.</div>
    @endforelse

    {{-- Службове: зв'язок зі старою CRM (лише перегляд) --}}
    @if ($supplier->legacy_id !== null)
        <div class="text-xs text-gray-500" style="margin-top:14px;">Номер у старій CRM: {{ $supplier->legacy_id }}</div>
    @endif
</div>
