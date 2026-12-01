@extends('layouts.portal')

@php
    $tabs = \App\Http\Controllers\Web\Admin\PrivacyController::TABS;
    $types = \App\Models\DataRequest::TYPES;
    $channels = \App\Models\DataRequest::CHANNELS;
@endphp
@section('title', 'Privacy')
@section('heading', 'Privacy (RA 10173)')
@section('breadcrumb', 'Compliance')

@section('content')
    <nav class="mb-6 flex gap-2 overflow-x-auto pb-1" aria-label="Sections">
        @foreach ($tabs as $key => $label)
            @php $badge = $key === 'requests' ? $openRequests->count() : ($key === 'breaches' ? $breachesOwed : 0); @endphp
            <a href="{{ route('admin.privacy.index', ['tab' => $key]) }}" @if ($tab === $key) aria-current="page" @endif
               class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 {{ $tab === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">
                {{ $label }}@if ($badge)<span class="caption-3 font-mono {{ $tab === $key ? 'text-brand-amber' : 'text-brand-crimson' }}">{{ $badge }}</span>@endif
            </a>
        @endforeach
    </nav>

    @if ($tab === 'requests')
        <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
            <div class="space-y-6">
                <section class="card overflow-hidden">
                    <div class="p-6">
                        <h2 class="heading-6 text-brand-navy">Open requests</h2>
                        <p class="caption-5 text-slate-500">People may ask for a copy of their data, a correction, erasure, or to stop a use of it. Answer within {{ \App\Models\DataRequest::DUE_DAYS }} days.</p>
                    </div>
                    @if ($openRequests->isEmpty())
                        <x-empty-state icon="ph-check-circle" title="No open requests" />
                    @else
                        <ul class="divide-y divide-slate-100">
                            @foreach ($openRequests as $r)
                                @php $late = $r->due_on->isPast() && ! $r->due_on->isToday(); @endphp
                                <li class="flex flex-wrap items-center gap-3 px-6 py-3">
                                    <div class="min-w-0 flex-1">
                                        <p class="body-5 text-brand-navy">{{ $types[$r->type] }} · {{ $r->requester_name }}</p>
                                        <p class="caption-5 text-slate-500">Received {{ $r->received_at->format('M j') }} by {{ strtolower($channels[$r->channel]) }}{{ $r->user ? ' · account '.$r->user->phone_number : '' }}</p>
                                    </div>
                                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $late ? 'bg-red-50 text-red-800' : 'bg-slate-100 text-slate-700' }}">{{ $late ? 'Late, was due' : 'Due' }} {{ $r->due_on->format('M j') }}</span>
                                    <a href="{{ route('admin.privacy.requests.show', $r) }}" class="btn-ghost">Open</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                <section class="card overflow-hidden">
                    <div class="p-6"><h2 class="heading-6 text-brand-navy">Recently closed</h2></div>
                    @if ($closedRequests->isEmpty())
                        <x-empty-state icon="ph-clock-counter-clockwise" title="None yet" />
                    @else
                        <ul class="divide-y divide-slate-100">
                            @foreach ($closedRequests as $r)
                                <li class="flex flex-wrap items-center gap-3 px-6 py-3">
                                    <p class="body-6 min-w-0 flex-1 text-brand-navy">{{ $types[$r->type] }} · {{ $r->requester_name }}<span class="caption-5 block text-slate-500">{{ $r->status === 'DONE' ? 'Done' : 'Denied' }} {{ $r->closed_at?->format('M j, Y') }} by {{ $r->closer?->full_name }}</span></p>
                                    <a href="{{ route('admin.privacy.requests.show', $r) }}" class="btn-ghost">Open</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>

            <form method="POST" action="{{ route('admin.privacy.requests.store') }}" class="card h-fit space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Record a request</h2>
                <div>
                    <label for="type" class="label">What they ask for</label>
                    <select id="type" name="type" class="input" required>@foreach ($types as $k => $l)<option value="{{ $k }}" @selected(old('type') === $k)>{{ $l }}</option>@endforeach</select>
                </div>
                <x-field name="requester_name" label="Their name" required maxlength="150" />
                <x-field name="contact" label="How to reach them" required maxlength="150" help="Email or phone, to send the answer." />
                <x-field name="account_phone" label="Account mobile number (optional)" type="tel" placeholder="+639171234567" help="Links the request to their iPasada account." />
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="channel" class="label">Came by</label>
                        <select id="channel" name="channel" class="input">@foreach ($channels as $k => $l)<option value="{{ $k }}" @selected(old('channel', 'EMAIL') === $k)>{{ $l }}</option>@endforeach</select>
                    </div>
                    <x-field name="received_at" label="Received" type="date" :value="old('received_at', now()->toDateString())" required />
                </div>
                <div>
                    <label for="details" class="label">Details</label>
                    <textarea id="details" name="details" rows="3" required minlength="5" maxlength="2000" class="input" placeholder="Wants the wrong birthday on her account fixed.">{{ old('details') }}</textarea>
                </div>
                <button class="btn-primary w-full">Record</button>
                <p class="caption-5 text-slate-500">Check who they are before you send data or erase anything, for example with a code texted to the account’s number.</p>
            </form>
        </div>
    @elseif ($tab === 'breaches')
        <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
            <div class="space-y-4">
                <p class="caption-5 text-slate-500">Record every personal data breach. When it could seriously harm people, tell the National Privacy Commission and the people affected within {{ \App\Models\DataBreach::NOTIFY_HOURS }} hours of finding it. All breaches go in the yearly report.</p>
                @forelse ($breaches as $b)
                    <section class="card p-6 {{ $b->npcNoticeOwed() ? 'border-l-4 border-brand-crimson' : '' }}">
                        <div class="flex flex-wrap items-start gap-3">
                            <div class="min-w-0 flex-1">
                                <h2 class="body-4 text-brand-navy">{{ $b->title }}</h2>
                                <p class="caption-5 text-slate-500">Found {{ $b->discovered_at->format('M j, Y g:i A') }}{{ $b->occurred_at ? ' · happened '.$b->occurred_at->format('M j, Y') : '' }} · {{ $b->people_affected !== null ? number_format($b->people_affected).' people' : 'number of people not known' }} · recorded by {{ $b->recorder?->full_name }}</p>
                            </div>
                            <span class="caption-3 rounded-full px-2 py-0.5 {{ $b->status === 'OPEN' ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-700' }}">{{ $b->status === 'OPEN' ? 'Open' : 'Closed' }}</span>
                        </div>
                        <p class="body-6 mt-3 whitespace-pre-line text-brand-navy">{{ $b->description }}</p>
                        <p class="caption-5 mt-2 text-slate-500">Data involved: {{ $b->data_involved }}</p>
                        @if ($b->npcNoticeOwed())
                            <p class="body-6 mt-3 rounded-lg bg-red-50 p-3 text-red-900">Serious harm is likely. Notify the NPC and the people affected {{ $b->notifyBy()->isPast() ? 'now: it was due' : 'by' }} {{ $b->notifyBy()->format('M j, Y g:i A') }}.</p>
                        @elseif (! $b->serious_harm_likely)
                            <p class="caption-5 mt-3 text-slate-500">Serious harm not likely: no 72-hour notice needed; include it in the yearly report.</p>
                        @endif
                        <form method="POST" action="{{ route('admin.privacy.breaches.update', $b) }}" class="mt-4 grid gap-3 border-t border-slate-100 pt-4 md:grid-cols-2">
                            @csrf
                            <div class="md:col-span-2"><label class="label" for="measures_{{ $b->id }}">What was done</label>
                                <textarea id="measures_{{ $b->id }}" name="measures" rows="2" class="input">{{ $b->measures }}</textarea></div>
                            <div><label class="label" for="npc_{{ $b->id }}">NPC notified on</label><input id="npc_{{ $b->id }}" type="datetime-local" name="npc_notified_at" value="{{ $b->npc_notified_at?->format('Y-m-d\TH:i') }}" class="input"></div>
                            <div><label class="label" for="ppl_{{ $b->id }}">People notified on</label><input id="ppl_{{ $b->id }}" type="datetime-local" name="people_notified_at" value="{{ $b->people_notified_at?->format('Y-m-d\TH:i') }}" class="input"></div>
                            <div class="flex items-center gap-3 md:col-span-2">
                                <select name="status" class="input w-auto" aria-label="Status"><option value="OPEN" @selected($b->status === 'OPEN')>Open</option><option value="CLOSED" @selected($b->status === 'CLOSED')>Closed</option></select>
                                <button class="btn-navy">Save</button>
                            </div>
                        </form>
                    </section>
                @empty
                    <div class="card"><x-empty-state icon="ph-shield-check" title="No breaches recorded" /></div>
                @endforelse
            </div>

            <form method="POST" action="{{ route('admin.privacy.breaches.store') }}" class="card h-fit space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Record a breach</h2>
                <x-field name="title" label="Short title" required maxlength="200" placeholder="Driver list emailed to the wrong address" />
                <div><label for="description" class="label">What happened</label><textarea id="description" name="description" rows="3" required class="input">{{ old('description') }}</textarea></div>
                <x-field name="data_involved" label="Data involved" required maxlength="500" placeholder="Names and mobile numbers of 40 drivers" />
                <x-field name="people_affected" label="People affected (if known)" type="number" min="0" />
                <div class="grid grid-cols-2 gap-3">
                    <x-field name="discovered_at" label="Found on" type="datetime-local" :value="old('discovered_at', now()->format('Y-m-d\TH:i'))" required />
                    <x-field name="occurred_at" label="Happened on" type="datetime-local" />
                </div>
                <fieldset>
                    <legend class="label">Could it seriously harm the people affected?</legend>
                    <p class="caption-5 mb-2 text-slate-500">For example sensitive data, or data that allows identity fraud, and likely misuse.</p>
                    <label class="body-6 mr-4"><input type="radio" name="serious_harm_likely" value="1" class="accent-brand-amber" @checked(old('serious_harm_likely') === '1')> Yes</label>
                    <label class="body-6"><input type="radio" name="serious_harm_likely" value="0" class="accent-brand-amber" @checked(old('serious_harm_likely', '0') === '0')> No</label>
                </fieldset>
                <div><label for="measures" class="label">What was done so far</label><textarea id="measures" name="measures" rows="2" class="input">{{ old('measures') }}</textarea></div>
                <button class="btn-primary w-full">Record breach</button>
            </form>
        </div>
    @else
        <form method="POST" action="{{ route('admin.privacy.retention.update') }}" class="card max-w-3xl p-6">
            @csrf
            <h2 class="heading-6 text-brand-navy">How long personal data is kept</h2>
            <p class="caption-5 text-slate-500">Data older than this is removed every night at 3 AM. Enter 0 to keep it forever. Ride, payment and account records are not removed here.</p>
            <div class="mt-4 divide-y divide-slate-100">
                @foreach ($retention as $key => $r)
                    <div class="grid gap-3 py-4 sm:grid-cols-[1fr_160px] sm:items-center">
                        <div>
                            <label for="days_{{ $key }}" class="body-5 text-brand-navy">{{ $r['label'] }}</label>
                            <p class="caption-5 text-slate-500">{{ $r['what'] }} Default {{ number_format($r['default']) }} days, at least {{ $r['minimum'] }}.</p>
                            <p class="caption-5 {{ ($preview[$key] ?? 0) ? 'text-amber-700' : 'text-slate-500' }}">{{ number_format($preview[$key] ?? 0) }} {{ ($preview[$key] ?? 0) === 1 ? 'record' : 'records' }} would be removed tonight.</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <input id="days_{{ $key }}" name="days[{{ $key }}]" type="number" min="0" max="36500" value="{{ old("days.$key", $r['days']) }}" class="input" required>
                            <span class="caption-5 text-slate-500">days</span>
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="caption-5 mb-4 text-slate-500">Decided 2026-12-01: erasing an account does not edit past audit-log entries; they leave with the audit trail’s retention period.</p>
            <button class="btn-primary">Save</button>
        </form>
    @endif
@endsection
