<div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;">
        @foreach ($blocks as $block)
            <button type="button" wire:click="choose(@js($block['role']))"
                style="text-align:left;cursor:pointer;padding:22px 20px;border-radius:3px;border:2px solid {{ $block['active'] ? '#2874a6' : '#cfd8de' }};background:{{ $block['active'] ? '#eef6fb' : '#fff' }};">
                <div style="font-size:1.05rem;font-weight:600;color:#1d425d;">{{ $block['title'] }}</div>
                <div style="margin-top:6px;font-size:.85rem;color:#5b6b78;">{{ $block['description'] }}</div>
                @if ($block['active'])
                    <div style="margin-top:12px;font-size:.78rem;font-weight:600;color:#2874a6;">✓ Зараз відкрита</div>
                @endif
            </button>
        @endforeach
    </div>
</div>
