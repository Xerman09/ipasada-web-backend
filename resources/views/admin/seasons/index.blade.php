@extends('layouts.portal')

@section('title', 'Seasonal looks')
@section('heading', 'Seasonal looks')
@section('breadcrumb', 'System')

@php
    $day = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->format('M j, Y');
    $art = fn (string $look) => $look === 'HOLY_WEEK' ? null : asset('seasons/'.strtolower($look).'-banner.png');
@endphp

@section('content')
    <div class="space-y-6">
        @unless ($enabled)
            <div class="card flex items-start gap-3 p-6">
                <i class="ph-bold ph-info text-xl text-muted" aria-hidden="true"></i>
                <div>
                    <p class="title-4 text-ink">All seasonal looks are off</p>
                    <p class="body-6 mt-1 text-ink-3">The apps show their normal look. Set SEASONS_ENABLED to 1 in Configuration to use the list below.</p>
                </div>
            </div>
        @endunless

        <section class="card overflow-hidden" aria-labelledby="seasons-list">
            <div class="px-6 py-4">
                <h2 id="seasons-list" class="heading-6 text-ink">Seasons</h2>
                <p class="body-6 mt-1 text-ink-3">When two overlap, a town fiesta shows first, then the shorter season. Phones get changes the next time the app is opened with signal.</p>
            </div>
            @if ($seasons->isEmpty())
                <x-empty-state icon="ph-confetti" title="No seasons yet" body="Add one on the right." />
            @else
                <ul class="divide-y divide-line-soft">
                    @foreach ($seasons as ['season' => $s, 'dates' => $dates])
                        @php $now = $dates && $dates[0] <= $today; @endphp
                        <li class="flex flex-wrap items-start gap-4 px-6 py-4 {{ $s->is_active ? '' : 'opacity-60' }}">
                            <span class="flex h-12 w-16 shrink-0 items-center justify-center overflow-hidden rounded-xl" x-data x-bind:style="{ backgroundColor: @alpine($s->banner_color) }">
                                @if ($art($s->look))<img src="{{ $art($s->look) }}" alt="" class="h-12 w-16">@endif
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="title-4 text-ink">{{ $s->name }}</p>
                                    @if (! $s->is_active)<span class="caption-3 rounded-full px-2 py-0.5 tone-slate">Off</span>
                                    @elseif (! $dates)<span class="caption-3 rounded-full px-2 py-0.5 tone-red">Ended: set new dates</span>
                                    @elseif ($now)<span class="caption-3 rounded-full px-2 py-0.5 tone-emerald">Running now</span>@endif
                                    @if ($s->towns)<span class="caption-3 rounded-full px-2 py-0.5 tone-slate">{{ implode(', ', $s->towns) }} only</span>@endif
                                </div>
                                <p class="body-6 mt-1 text-ink-3">{{ $day($dates[0] ?? $s->starts_on->toDateString()) }} to {{ $day($dates[1] ?? $s->ends_on->toDateString()) }}{{ $s->repeats_yearly ? ', every year' : '' }}</p>
                                <p class="caption-5 mt-1 text-muted">“{{ $s->greeting }}”</p>
                            </div>
                            <div class="flex gap-2">
                                <a href="{{ route('admin.seasons.index', ['edit' => $s->id]) }}" class="btn-ghost">Edit</a>
                                <form method="POST" action="{{ route('admin.seasons.toggle', $s->id) }}">
                                    @csrf
                                    <button class="btn-ghost">{{ $s->is_active ? 'Switch off' : 'Switch on' }}</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection

@section('inspector')
    @php
        $looks = \App\Models\AppSeason::LOOKS;
        $look = old('look', $editing->look ?? 'FIESTA');
        $start = [
            'look' => $look,
            'greeting' => old('greeting', $editing->greeting ?? ''),
            'message' => old('message', $editing->message ?? ''),
            'colors' => [
                'banner' => old('banner_color', $editing->banner_color ?? $looks[$look][1] ?? '#FFFFFF'),
                'text' => old('text_color', $editing->text_color ?? $looks[$look][2] ?? '#000000'),
                'light' => old('accent_light', $editing->accent_light ?? $looks[$look][3] ?? '#000000'),
                'dark' => old('accent_dark', $editing->accent_dark ?? $looks[$look][4] ?? '#FFFFFF'),
            ],
            'looks' => $looks,
            'art' => collect($looks)->map(fn ($l, $key) => $art($key)),
        ];
        $chosen = old('towns', $editing->towns ?? []);
    @endphp
    <form method="POST" action="{{ $editing ? route('admin.seasons.update', $editing->id) : route('admin.seasons.store') }}" class="card space-y-4 p-6" x-data="@alpine($start)">
        @csrf
        @if ($editing) @method('PUT') @endif
        <h2 class="heading-6 text-ink">{{ $editing ? 'Edit “'.$editing->name.'”' : 'New season' }}</h2>

        <div>
            <p class="label">Preview of the home banner</p>
            <div class="flex min-h-20 items-center gap-3 overflow-hidden rounded-2xl" x-bind:style="{ backgroundColor: colors.banner, color: colors.text }">
                <div class="min-w-0 flex-1 py-3 pl-4">
                    <p class="title-4" x-text="greeting || 'Greeting'"></p>
                    <p class="caption-5 mt-1" x-text="message"></p>
                </div>
                <img x-show="art[look]" x-bind:src="art[look]" alt="" class="h-18 w-24 shrink-0 self-end">
            </div>
            <div class="mt-2 grid grid-cols-2 gap-2">
                <p class="caption-3 rounded-xl border px-3 py-2 text-center" x-bind:style="{ backgroundColor: '#FFFFFF', color: colors.light, borderColor: colors.light }">Light mode</p>
                <p class="caption-3 rounded-xl border px-3 py-2 text-center" x-bind:style="{ backgroundColor: '#101B2D', color: colors.dark, borderColor: colors.dark }">Dark mode</p>
            </div>
        </div>

        <x-field name="name" label="Name (portal only)" maxlength="60" required :value="$editing?->name" placeholder="San Pablo fiesta" />
        <div>
            <label for="look" class="label">Look</label>
            <select id="look" name="look" class="input" x-model="look" x-on:change="colors = { banner: looks[look][1], text: looks[look][2], light: looks[look][3], dark: looks[look][4] }">
                @foreach ($looks as $key => [$label])<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <p class="caption-5 mt-1 text-muted">Picking a look fills in its colors.</p>
            @error('look')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div class="grid grid-cols-2 gap-3">
            <x-field name="starts_on" label="First day" type="date" required :value="$editing?->starts_on->toDateString()" />
            <x-field name="ends_on" label="Last day" type="date" required :value="$editing?->ends_on->toDateString()" />
        </div>
        <label class="body-6 flex items-center gap-2"><input type="checkbox" name="repeats_yearly" value="1" class="accent-brand-amber" @checked(old('_token') ? old('repeats_yearly') : $editing?->repeats_yearly)> Same dates every year</label>
        <fieldset>
            <legend class="label">Only these towns (none ticked: all towns)</legend>
            <div class="max-h-40 space-y-1 overflow-y-auto">
                @foreach ($towns as $t)
                    <label class="body-6 flex items-center gap-2"><input type="checkbox" name="towns[]" value="{{ $t }}" class="accent-brand-amber" @checked(in_array($t, $chosen, true))> {{ $t }}</label>
                @endforeach
            </div>
            @error('towns')<p class="field-error">{{ $message }}</p>@enderror
        </fieldset>
        <x-field name="greeting" label="Greeting (English)" maxlength="60" required x-model="greeting" :value="$editing?->greeting" placeholder="Happy fiesta, {town}!" help="{town} is replaced with the town’s name." />
        <x-field name="greeting_fil" label="Greeting (Filipino)" maxlength="60" :value="$editing?->greeting_fil" />
        <x-field name="message" label="Message (English, optional)" maxlength="140" x-model="message" :value="$editing?->message" />
        <x-field name="message_fil" label="Message (Filipino, optional)" maxlength="140" :value="$editing?->message_fil" />
        <div class="grid grid-cols-2 gap-3">
            @foreach ([['banner_color', 'Banner', 'banner'], ['text_color', 'Banner text', 'text'], ['accent_light', 'Accent, light mode', 'light'], ['accent_dark', 'Accent, dark mode', 'dark']] as [$field, $label, $model])
                <div>
                    <label for="{{ $field }}" class="label">{{ $label }}</label>
                    <input id="{{ $field }}" name="{{ $field }}" type="color" class="input h-11 p-1" x-model="colors.{{ $model }}">
                    @error($field)<p class="field-error">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>
        <p class="caption-5 text-muted">Colors that are too hard to read are refused. SOS, warnings, prices and main buttons never change.</p>
        <button class="btn-primary w-full"><i class="ph ph-confetti" aria-hidden="true"></i> {{ $editing ? 'Save season' : 'Add season' }}</button>
        @if ($editing)<a href="{{ route('admin.seasons.index') }}" class="btn-ghost w-full justify-center">Cancel</a>@endif
    </form>
@endsection
