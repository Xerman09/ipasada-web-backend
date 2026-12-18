@extends('layouts.portal')

@section('title', 'On-call rota')
@section('heading', 'On-call rota')
@section('breadcrumb')<a href="{{ route('admin.support.index') }}" class="hover:underline">Support inbox</a>@endsection

@php
    $hour = fn (int $h) => $h === 0 ? '12 AM (midnight)' : ($h === 12 ? '12 PM (noon)' : ($h % 12).($h < 12 ? ' AM' : ' PM'));
@endphp

@section('content')
    <section class="mb-6 grid gap-4 sm:grid-cols-2" aria-label="Right now">
        <div class="card p-4">
            <p class="caption-4 text-muted">On call now</p>
            <p class="title-3 mt-1 {{ $now ? 'text-ink' : 'text-brand-crimson' }}">{{ $now?->full_name ?? 'No one' }}</p>
        </div>
        <div class="card p-4">
            <p class="caption-4 text-muted">Hours a week with no one on call</p>
            <p class="title-3 mt-1 {{ $gapHours ? 'text-brand-crimson' : 'text-ink' }}">{{ $gapHours }} of 168</p>
        </div>
    </section>

    <div class="grid gap-6 2xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <div class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-ink">This week</h2>
                <p class="caption-5 text-muted">When an iPasada request goes past its deadline, and again when it is still open hours later, the person on call is emailed and notified, as well as the support lead. Times are Philippine time; the rota repeats every week.</p>
            </div>
            <ul class="divide-y divide-line-soft">
                @foreach (\App\Models\SupportOnCallShift::DAYS as $day => $label)
                    <li class="grid gap-2 px-6 py-4 sm:grid-cols-[120px_minmax(0,1fr)]">
                        <p class="title-4 text-ink">{{ $label }}</p>
                        <div class="space-y-2">
                            @forelse ($shifts->get($day, collect()) as $s)
                                <div class="body-6 flex flex-wrap items-center gap-3">
                                    <span class="font-semibold text-ink">{{ $s->hoursLabel() }}</span>
                                    <span class="text-ink-2">{{ $s->user?->full_name ?? 'Removed account' }}</span>
                                    @if ($s->user && ! $s->user->email)<span class="caption-4 text-brand-amber">no email: notified in the portal only</span>@endif
                                    <form method="POST" action="{{ route('admin.support.on-call.destroy', $s) }}" data-confirm="Remove this on-call block?" class="ml-auto">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn-ghost caption-3">Remove</button>
                                    </form>
                                </div>
                            @empty
                                <p class="caption-5 text-brand-crimson">No one on call.</p>
                            @endforelse
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>

        <form method="POST" action="{{ route('admin.support.on-call.store') }}" class="card space-y-4 self-start p-6">
            @csrf
            <h2 class="heading-6 text-ink">Add someone to the rota</h2>
            <div>
                <label for="user_id" class="label">Staff member</label>
                <select id="user_id" name="user_id" class="input" required>
                    <option value="">Pick a person</option>
                    @foreach ($staff as $u)
                        <option value="{{ $u->id }}" @selected(old('user_id') === $u->id)>{{ $u->full_name }}{{ $u->staff_role ? ' · Support agent' : '' }}</option>
                    @endforeach
                </select>
                @error('user_id')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <fieldset>
                <legend class="label">Days</legend>
                <div class="flex flex-wrap gap-3">
                    @foreach (\App\Models\SupportOnCallShift::DAYS as $day => $label)
                        <label class="body-6 flex items-center gap-2 text-ink-2">
                            <input type="checkbox" name="days[]" value="{{ $day }}" class="size-4 accent-brand-amber" @checked(in_array($day, old('days', []), false))> {{ substr($label, 0, 3) }}
                        </label>
                    @endforeach
                </div>
                @error('days')<p class="field-error">{{ $message }}</p>@enderror
            </fieldset>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="start_hour" class="label">From</label>
                    <select id="start_hour" name="start_hour" class="input" required>
                        @for ($h = 0; $h < 24; $h++)<option value="{{ $h }}" @selected((int) old('start_hour', 8) === $h)>{{ $hour($h) }}</option>@endfor
                    </select>
                </div>
                <div>
                    <label for="end_hour" class="label">Until</label>
                    <select id="end_hour" name="end_hour" class="input" required>
                        @for ($h = 1; $h <= 24; $h++)<option value="{{ $h }}" @selected((int) old('end_hour', 20) === $h)>{{ $h === 24 ? '12 AM (midnight)' : $hour($h) }}</option>@endfor
                    </select>
                    @error('end_hour')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <p class="caption-5 text-muted">For a night shift, add one block until midnight and one from midnight the next day.</p>
            <button type="submit" class="btn-primary">Add to rota</button>
        </form>
    </div>
@endsection
