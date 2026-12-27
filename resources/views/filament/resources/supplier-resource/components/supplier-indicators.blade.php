{{-- Показники постачальника над вкладками (вигляд — як на «Обороті постачальників»).
     Інлайн-стилі: Tailwind-збірка проєкту не містить довільних утиліт. --}}
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(15rem,1fr));gap:1rem;max-width:1100px;">
    @foreach ($this->indicators() as $k)
        <div class="bg-white dark:bg-gray-900" style="border:1px solid rgba(128,128,128,.22);border-radius:6px;padding:.9rem 1.1rem;{{ $k['main'] ? 'border-left:3px solid var(--primary-500);' : '' }}">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;">
                <span class="text-gray-500 dark:text-gray-400" style="font-size:.7rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase;">{{ $k['label'] }}</span>
                <x-filament::icon :icon="$k['icon']" class="h-5 w-5" style="color:var(--primary-600);" />
            </div>
            <div class="{{ $k['main'] ? '' : 'text-gray-950 dark:text-white' }}" style="font-size:1.6rem;line-height:1.2;font-weight:700;margin-top:.4rem;{{ $k['main'] ? 'color:var(--primary-600);' : '' }}">{{ $k['value'] }} ₴</div>
            <div class="text-gray-500 dark:text-gray-400" style="font-size:.75rem;margin-top:.15rem;">{{ $k['sub'] }}</div>
        </div>
    @endforeach
</div>
