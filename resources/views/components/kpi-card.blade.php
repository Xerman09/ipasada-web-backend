@props(['label', 'value', 'icon', 'tone' => 'amber', 'hint' => null])
@php
    $tones = [
        'amber' => 'tone-amber',
        'emerald' => 'tone-emerald',
        'sky' => 'tone-sky',
        'crimson' => 'tone-red',
    ];
@endphp
<div class="card flex items-start gap-4 p-6">
    <span class="flex size-12 shrink-0 items-center justify-center rounded-xl {{ $tones[$tone] ?? $tones['amber'] }}">
        <i class="ph-bold {{ $icon }} text-2xl" aria-hidden="true"></i>
    </span>
    <div class="min-w-0">
        <p class="caption-4 text-muted">{{ $label }}</p>
        <p class="heading-4 font-mono text-ink">{{ number_format($value) }}</p>
        @if ($hint)
            <p class="caption-5 mt-1 text-muted">{{ $hint }}</p>
        @endif
    </div>
</div>
