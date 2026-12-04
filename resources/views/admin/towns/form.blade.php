@extends('layouts.portal')

@php
    $editing = $town->exists;
    $own = $town->settings ?? [];
@endphp
@section('title', $editing ? 'Edit '.$town->name : 'Add town')
@section('heading', $editing ? 'Edit '.$town->name : 'Add town')
@section('breadcrumb')<a href="{{ route('admin.towns.index') }}" class="hover:underline">Towns</a>@endsection

@section('content')
<form method="POST" action="{{ $editing ? route('admin.towns.update', $town) : route('admin.towns.store') }}" class="grid gap-6 2xl:grid-cols-2">
    @csrf
    @if ($editing) @method('PUT') @endif

    <div class="card space-y-4 p-6">
        <h2 class="heading-6 text-brand-navy">Town</h2>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="name" label="Town or city" :value="$town->name" required maxlength="100" placeholder="San Pablo" :help="$editing ? 'Renaming updates its TODAs, ordinances, roads, LGU accounts and ads.' : null" />
            <x-field name="province" label="Province" :value="$town->province" maxlength="100" placeholder="Laguna" />
        </div>
        <div>
            <label for="status" class="label">Status</label>
            <select id="status" name="status" class="input">
                @foreach (\App\Models\Town::STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected(old('status', $town->status) === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="caption-5 mt-1 text-slate-500">Passengers can book only when the town is open. While it is being set up or paused, they are told iPasada is not open there.</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="hotline_phone" label="Town hotline" :value="$town->hotline_phone" maxlength="20" placeholder="0917 000 0000" />
            <x-field name="support_email" label="Support email" type="email" :value="$town->support_email" maxlength="150" />
            <x-field name="launched_on" label="Opened on" type="date" :value="$town->launched_on?->toDateString()" help="Set when the town first opens, if left blank." />
        </div>
        <x-field name="notes" label="Notes (optional)" :value="$town->notes" maxlength="500" placeholder="MOA with the LGU signed on ..." />
    </div>

    <div class="space-y-6">
        @unless ($editing)
            <section class="card space-y-4 p-6">
                <h2 class="heading-6 text-brand-navy">Start from another town (optional)</h2>
                <div>
                    <label for="copy_from" class="label">Copy setup from</label>
                    <select id="copy_from" name="copy_from" class="input">
                        <option value="">Start empty</option>
                        @foreach ($sources as $s)<option value="{{ $s->id }}" @selected(old('copy_from', $copyFrom) === $s->id)>{{ $s->name }}</option>@endforeach
                    </select>
                    <p class="caption-5 mt-1 text-slate-500">Copies its own settings (when you leave them blank below) and the fare ordinances in effect, marked to be replaced with this town's own. TODAs, terminals and roads are not copied.</p>
                </div>
                <label class="flex items-start gap-2">
                    <input type="hidden" name="copy_ads" value="0">
                    <input type="checkbox" name="copy_ads" value="1" class="mt-1" @checked(old('copy_ads'))>
                    <span class="body-6">Also show that town's town-wide ads here</span>
                </label>
            </section>
        @endunless

        <section class="card space-y-4 p-6">
            <h2 class="heading-6 text-brand-navy">This town's own settings</h2>
            <p class="caption-5 text-slate-500">Leave blank to use the system setting from Configuration.</p>
            <div class="grid gap-4 sm:grid-cols-3">
                @foreach (\App\Models\Town::SETTINGS as $key => [$label, $rules, $help])
                    <x-field :name="'settings['.$key.']'" :label="$label" type="number" :step="$key === 'DEFAULT_COMMISSION_RATE' ? '0.005' : '1'" min="0" :value="$own[$key] ?? null" :help="$help" />
                @endforeach
            </div>
        </section>

        <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn-primary">{{ $editing ? 'Save changes' : 'Add town' }}</button>
            <a href="{{ route('admin.towns.index') }}" class="btn-ghost">Cancel</a>
        </div>
    </div>
</form>
@endsection
