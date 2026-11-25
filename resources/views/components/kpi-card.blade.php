@props(['label', 'value', 'icon', 'tone' => 'amber', 'hint' => null])
@php
    $tones = [
        'amber' => 'bg-amber-100 text-amber-700',
        'emerald' => 'bg-emerald-100 text-emerald-700',
        'sky' => 'bg-sky-100 text-sky-700',
        'crimson' => 'bg-red-100 text-brand-crimson',
    ];
@endphp
<div class="card flex items-start gap-4 p-6">
    <span class="flex size-12 shrink-0 items-center justify-center rounded-xl {{ $tones[$tone] ?? $tones['amber'] }}">
        <i class="ph-bold {{ $icon }} text-2xl" aria-hidden="true"></i>
    </span>
    <div class="min-w-0">
        <p class="caption-4 text-slate-500">{{ $label }}</p>
        <p class="heading-4 font-mono text-brand-navy">{{ number_format($value) }}</p>
        @if ($hint)
            <p class="caption-5 mt-1 text-slate-500">{{ $hint }}</p>
        @endif
    </div>
</div>
