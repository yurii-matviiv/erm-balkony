{{--
    Поле «значення, яке перетворюється на поле вводу по кліку» (єдиний стандарт: docs/ui/standards.md, розділ 4.5).
    Показ і редагування мають ОДНАКОВУ коробку (висота, відступи, рамка, шрифт), тому при кліку нічого не стрибає.
    Збереження — одразу після завершення вводу (вийшли з поля або Enter; у багаторядковому — вийшли з поля). Esc — скасувати.

    Props:
      model, id, field — куди зберігати: викликається $wire->saveField(model, id, field, значення) на сторінці
      value            — поточне значення
      label, icon      — підпис над значенням і іконка зліва
      multiline        — багаторядкове (textarea)
      type             — text | tel | email
      mask             — 'phone' = єдина маска телефону (App\Support\Phone::MASK, стандарт 4.6); значення передавати вже у масці
      link             — необов'язкове посилання (дзвінок, пошта): маленька іконка праворуч, клік по ній НЕ відкриває редагування
      editable         — false: лише показ (без права редагування)
      readonlyHint     — підказка для поля, що не редагується
--}}
@props([
    'model' => 'supplier',
    'id' => null,
    'field',
    'value' => null,
    'label',
    'icon' => 'heroicon-o-pencil',
    'multiline' => false,
    'type' => 'text',
    'link' => null,
    'linkIcon' => 'heroicon-o-arrow-top-right-on-square',
    'linkTitle' => null,
    'editable' => true,
    'placeholder' => '—',
    // Номер, який кнопка «Скопіювати основний номер» підставить, коли поле порожнє (Viber/Telegram).
    'copyFrom' => null,
    'mask' => null,
])

@once
    <style>
        .ie-row { display: flex; gap: 12px; align-items: flex-start; padding: 8px 0; }
        .ie-ico { flex: none; width: 20px; height: 20px; margin-top: 27px; color: var(--primary-600); }
        .ie-wrap { flex: 1; min-width: 0; position: relative; }
        .ie-label { display: block; font-size: 11px; line-height: 16px; margin-bottom: 2px; letter-spacing: .03em; text-transform: uppercase; color: var(--gray-500); }
        /* Одна й та сама коробка для показу і для поля вводу — ніяких стрибків. */
        .ie-box { box-sizing: border-box; display: block; width: 100%; min-height: 38px; padding: 8px 34px 8px 10px; border: 1px solid transparent; border-radius: 3px; font: inherit; font-size: 14px; line-height: 20px; }
        .ie-view { color: var(--gray-950); white-space: pre-line; overflow-wrap: anywhere; }
        .dark .ie-view { color: #fff; }
        .ie-view.is-empty { color: var(--gray-400); }
        .ie-view.is-editable { cursor: text; }
        .ie-view.is-editable:hover { background: var(--gray-50); border-color: var(--gray-200); }
        .dark .ie-view.is-editable:hover { background: rgba(255, 255, 255, .05); border-color: rgba(255, 255, 255, .15); }
        .ie-input { background: #fff; color: var(--gray-950); border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); outline: 0; resize: none; overflow: hidden; }
        .dark .ie-input { background: var(--gray-900); color: #fff; }
        .ie-copy { position: absolute; right: 8px; top: 20px; height: 38px; display: flex; align-items: center; padding: 0 6px; font-size: 12px; color: var(--primary-600); background: transparent; border: 0; cursor: pointer; }
        .ie-copy:hover { text-decoration: underline; }
        .ie-side { position: absolute; right: 8px; top: 20px; width: 18px; height: 18px; display: flex; align-items: center; justify-content: center; }
        .ie-side a { display: flex; color: var(--primary-600); }
        .ie-side a:hover { color: var(--primary-800); }
        .ie-ok { color: var(--success-600); }
        .ie-spin { color: var(--gray-400); animation: ie-spin 1s linear infinite; }
        @keyframes ie-spin { to { transform: rotate(360deg); } }
    </style>
@endonce

<div class="ie-row" wire:key="ie-{{ $model }}-{{ $id ?? 0 }}-{{ $field }}">
    <x-filament::icon :icon="$icon" class="ie-ico" />

    <div class="ie-wrap"
         x-on:click.outside="commit()"
         data-copy="{{ $copyFrom }}"
         x-data="{
            editing: false,
            saved: false,
            busy: false,
            value: @js((string) ($value ?? '')),
            orig: @js((string) ($value ?? '')),
            start() {
                @if ($editable)
                    this.editing = true;
                    this.$nextTick(() => { const el = this.$refs.input; el.focus(); el.setSelectionRange(el.value.length, el.value.length); this.grow(); });
                @endif
            },
            grow() {
                const el = this.$refs.input;
                if (el.tagName !== 'TEXTAREA') return;
                el.style.height = 'auto';
                el.style.height = Math.max(38, el.scrollHeight + 2) + 'px';
            },
            cancel() { this.value = this.orig; this.editing = false; },
            copyPrimary() { this.value = this.$root.dataset.copy || ''; this.editing = true; this.commit(); },
            async commit() {
                if (! this.editing) return;
                this.editing = false;
                if (this.value === this.orig) return;
                this.busy = true;
                try {
                    const r = await $wire.saveField(@js($model), @js($id), @js($field), this.value);
                    if (r && r.ok) {
                        this.value = this.orig = r.value ?? '';
                        this.saved = true;
                        setTimeout(() => this.saved = false, 1500);
                    } else {
                        this.value = this.orig;
                    }
                } catch (e) {
                    this.value = this.orig;
                } finally {
                    this.busy = false;
                }
            },
         }">
        <span class="ie-label">{{ $label }}</span>

        <div class="ie-box ie-view {{ $editable ? 'is-editable' : '' }}"
             :class="{ 'is-empty': value === '' }"
             x-show="! editing"
             x-on:click="start()"
             x-text="value === '' ? @js($placeholder) : value"
             @if ($editable) title="Натисніть, щоб змінити" @endif></div>

        @if ($multiline)
            <textarea x-ref="input" x-show="editing" x-cloak rows="1" class="ie-box ie-input"
                      x-model="value"
                      x-on:input="grow()"
                      x-on:blur="commit()"
                      x-on:keydown.escape.prevent="cancel()"></textarea>
        @else
            <input x-ref="input" x-show="editing" x-cloak type="{{ $type }}" class="ie-box ie-input"
                   @if ($mask === 'phone') x-mask="{{ \App\Support\Phone::MASK }}" placeholder="+38 (0__) ___-__-__" @endif
                   x-model="value"
                   x-on:blur="commit()"
                   x-on:keydown.enter.prevent="$refs.input.blur()"
                   x-on:keydown.escape.prevent="cancel()">
        @endif

        @if ($editable && filled($copyFrom))
            {{-- Поле порожнє: або вписати вручну (клік по полю), або підставити основний номер однією кнопкою. --}}
            <button type="button" class="ie-copy" x-show="value === '' && ! editing" x-cloak x-on:click.stop="copyPrimary()">Скопіювати основний номер</button>
        @endif

        <div class="ie-side">
            <template x-if="busy"><x-filament::icon icon="heroicon-o-arrow-path" class="ie-spin" style="width:16px;height:16px;" /></template>
            <template x-if="! busy && saved"><x-filament::icon icon="heroicon-o-check" class="ie-ok" style="width:18px;height:18px;" /></template>
            @if ($link)
                <template x-if="! busy && ! saved && ! editing && value !== ''">
                    <a href="{{ $link }}" title="{{ $linkTitle }}" x-on:click.stop @if (str_starts_with($link, 'http')) target="_blank" rel="noopener" @endif><x-filament::icon :icon="$linkIcon" style="width:18px;height:18px;" /></a>
                </template>
            @endif
        </div>
    </div>
</div>
