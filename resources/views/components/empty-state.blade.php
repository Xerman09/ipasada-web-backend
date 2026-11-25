@props(['icon' => 'ph-sparkle', 'title', 'body' => null])
<div {{ $attributes->merge(['class' => 'flex flex-col items-center px-6 py-12 text-center']) }}>
    <span class="flex size-12 items-center justify-center rounded-xl bg-slate-100 text-slate-500">
        <i class="ph {{ $icon }} text-2xl" aria-hidden="true"></i>
    </span>
    <p class="title-3 mt-4 text-brand-navy">{{ $title }}</p>
    @if ($body)
        <p class="body-6 mt-1 max-w-sm text-slate-500">{{ $body }}</p>
    @endif
    @if (trim($slot))
        <div class="mt-4">{{ $slot }}</div>
    @endif
</div>
