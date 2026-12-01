@extends('layouts.portal')

@php
    $docs = \App\Models\LegalDocument::DOCS;
    $base = $draft ?? $current;
@endphp
@section('title', 'Terms and privacy')
@section('heading', 'Terms and Privacy Policy')
@section('breadcrumb', 'System')

@section('content')
    <nav class="mb-4 flex gap-2" aria-label="Document">
        @foreach ($docs as $key => $label)
            <a href="{{ route('admin.content.legal', ['doc' => $key]) }}" @if ($doc === $key) aria-current="page" @endif
               class="button-sm rounded-lg px-3 py-2 {{ $doc === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">{{ $label }}</a>
        @endforeach
    </nav>

    <section class="card mb-6 p-6">
        @if ($current)
            <h2 class="heading-6 text-brand-navy">Live: version {{ $current->version }}</h2>
            <p class="caption-5 text-slate-500">Effective {{ $current->effective_on->format('M j, Y') }} · published {{ $current->published_at?->format('M j, Y') }}{{ $current->publisher ? ' by '.$current->publisher->full_name : '' }} · accepted by {{ number_format($accepted) }} {{ $accepted === 1 ? 'person' : 'people' }}</p>
        @else
            <h2 class="heading-6 text-brand-navy">Nothing published yet</h2>
            <p class="caption-5 text-slate-500">The apps show the text they shipped with.</p>
        @endif
    </section>

    <div class="grid gap-6 xl:grid-cols-[1fr_360px]">
        <form method="POST" action="{{ route('admin.content.legal.draft') }}" class="card space-y-4 p-6">
            @csrf
            <input type="hidden" name="doc" value="{{ $doc }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="heading-6 text-brand-navy">{{ $draft ? 'Draft: version '.$draft->version : 'Write a new version' }}</h2>
                @if ($draft)<button form="discard" class="btn-ghost text-brand-crimson" onclick="return confirm('Discard this draft?')">Discard draft</button>@endif
            </div>
            <p class="caption-5 text-slate-500">{{ $draft ? 'Keep editing, then publish it on the right.' : 'This starts from the live text. Saving makes a draft that users do not see.' }}</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-field name="version" label="Version" :value="old('version', $draft?->version ?? ($current ? (string) round((float) $current->version + 0.1, 1) : '1.0'))" required maxlength="20" help="A new number, like 1.2 or 2.0." />
                <x-field name="effective_on" label="Effective date" type="date" :value="old('effective_on', ($draft?->effective_on ?? now())->toDateString())" required />
            </div>
            <x-field name="change_summary" label="What changed (shown to users)" :value="old('change_summary', $draft?->change_summary)" required maxlength="500" placeholder="We now keep trip GPS points for 180 days." />
            <div><label class="label" for="intro">Introduction</label><textarea id="intro" name="intro" rows="3" required class="input">{{ old('intro', $base?->intro) }}</textarea></div>
            <div>
                <label class="label" for="sections_text">Sections</label>
                <textarea id="sections_text" name="sections_text" rows="22" required class="input font-mono text-[13px] leading-5">{{ old('sections_text', $base?->sectionsText()) }}</textarea>
                <p class="caption-5 mt-1 text-slate-500">Start each section with a line beginning “## ”. Every other line is a paragraph; a line starting with “• ” shows as a bullet.</p>
            </div>
            <button class="btn-primary">{{ $draft ? 'Save draft' : 'Create draft' }}</button>
        </form>
        @if ($draft)<form id="discard" method="POST" action="{{ route('admin.content.legal.discard', $draft) }}" class="hidden">@csrf @method('DELETE')</form>@endif

        <div class="space-y-6">
            @if ($draft)
                <form method="POST" action="{{ route('admin.content.legal.publish', $draft) }}" class="card space-y-4 p-6">
                    @csrf
                    <h2 class="heading-6 text-brand-navy">Publish version {{ $draft->version }}</h2>
                    <p class="caption-5 text-slate-500">It replaces version {{ $current?->version ?? '—' }} in both apps and is what new users accept at sign-up.</p>
                    <label class="flex items-start gap-2"><input type="checkbox" name="requires_reaccept" value="1" class="mt-1 size-4 accent-brand-amber" checked>
                        <span><span class="body-5 text-brand-navy">Ask everyone to accept it again</span><span class="caption-5 block text-slate-500">For important changes. Signed-in users see the change summary and must agree before they continue. Leave off for typo fixes.</span></span></label>
                    <div><label class="label" for="confirm_version">Type {{ $draft->version }} to confirm</label><input id="confirm_version" name="confirm_version" required class="input" autocomplete="off"></div>
                    <button class="btn-danger w-full">Publish</button>
                </form>
            @endif

            <section class="card overflow-hidden">
                <div class="p-6"><h2 class="heading-6 text-brand-navy">Versions</h2></div>
                <ul class="divide-y divide-slate-100">
                    @foreach ($versions as $v)
                        <li class="px-6 py-3">
                            <p class="body-5 text-brand-navy">{{ $v->version }} <span class="caption-3 ml-1 rounded-full px-2 py-0.5 {{ ['PUBLISHED' => 'bg-emerald-50 text-emerald-800', 'DRAFT' => 'bg-amber-50 text-amber-800', 'RETIRED' => 'bg-slate-100 text-slate-600'][$v->status] }}">{{ ucfirst(strtolower($v->status)) }}</span>@if ($v->requires_reaccept)<span class="caption-5 ml-1 text-slate-500">· asked again</span>@endif</p>
                            <p class="caption-5 text-slate-500">{{ $v->change_summary }}{{ $v->published_at ? ' · '.$v->published_at->format('M j, Y') : '' }}</p>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>
    </div>
@endsection
