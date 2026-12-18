@extends('layouts.portal')

@php
    $user = $driver->user;
    $kinds = [
        'WARNING' => ['ph-warning', 'text-amber-600'], 'SUSPENSION' => ['ph-prohibit', 'text-brand-crimson'],
        'LOW_RATING' => ['ph-star-half', 'text-amber-600'], 'SUPPORT' => ['ph-chats-circle', 'text-muted'], 'SOS' => ['ph-siren', 'text-brand-crimson'],
    ];
@endphp
@section('title', 'Conduct record')
@section('heading', ($user?->full_name ?? 'Driver').' · conduct')
@section('breadcrumb')
    @if ($isAdmin)<a href="{{ route('admin.drivers.show', $driver) }}" class="hover:underline">Driver</a>@else My TODA @endif
@endsection
@section('actions')<x-status-badge :status="$driver->verification_status" class="px-3 py-1" />@endsection

@section('content')
    @if ($activeSuspension)
        <div class="card mb-6 border-brand-crimson p-4">
            <p class="title-4 text-brand-crimson">Suspended until {{ $activeSuspension->suspended_until?->timezone('Asia/Manila')->format('M j, Y g:i A') }}</p>
            <p class="body-6 mt-1 text-ink-3">{{ $activeSuspension->reason }}</p>
        </div>
    @endif

    @foreach ($reviews as $review)
        <div class="card mb-6 border-l-4 border-brand-amber p-5">
            <p class="title-4 text-ink"><i class="ph ph-flag" aria-hidden="true"></i> Needs a review: {{ $review->reason }}</p>
            <p class="body-6 mt-1 text-ink-3">Opened {{ $review->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} from repeated passenger complaints. It closes when you give a warning{{ $isAdmin ? ' or suspension' : '' }}, or decide no action is needed.</p>
            {{-- Phase 37.6 --}}
            @if ($review->driver_response)
                <div class="mt-3 rounded-lg bg-surface-2 p-3">
                    <p class="caption-3 text-ink">The driver's side · {{ $review->driver_responded_at?->timezone('Asia/Manila')->format('M j, g:i A') }}</p>
                    <p class="body-6 mt-1 whitespace-pre-line text-ink-2">{{ $review->driver_response }}</p>
                </div>
            @else
                <p class="caption-5 mt-2 text-muted">The driver was told{{ $review->driver_notified_at ? ' on '.$review->driver_notified_at->timezone('Asia/Manila')->format('M j') : '' }} and can give their side in the rider app. Nothing yet.</p>
            @endif
            <form method="POST" action="{{ route($routes.'.review', $driver) }}" class="mt-3 flex flex-wrap items-end gap-2">
                @csrf
                <div class="min-w-[260px] flex-1">
                    <label for="outcome" class="label">No action needed because</label>
                    <input id="outcome" name="outcome" required minlength="10" maxlength="500" class="input" placeholder="Talked to the driver and the passengers; complaints were about traffic." value="{{ old('outcome') }}">
                    @error('outcome')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn-ghost">Close review</button>
            </form>
        </div>
    @endforeach

    {{-- Phase 27: help this driver can give; riders who need it are offered to tagged drivers first. --}}
    <section class="card mb-6 p-6">
        <h2 class="heading-6 text-ink">Help this driver can give</h2>
        <p class="body-6 mt-1 text-ink-3">Tick only what you checked in person. Passengers who ask for this help are offered to a tagged driver in the line first.</p>
        <form method="POST" action="{{ route($routes.'.assistance', $driver) }}" class="mt-4 space-y-3">
            @csrf
            @foreach (\App\Support\Assistance::TAGS as $key => $label)
                <label class="flex min-h-11 items-center gap-3 body-5 text-ink-2">
                    <input type="checkbox" name="tags[]" value="{{ $key }}" class="size-5 rounded border-line-strong" @checked(in_array($key, $driver->assistance_tags ?? [], true))>
                    {{ $label }}
                </label>
            @endforeach
            <button class="btn-secondary">Save</button>
        </form>
    </section>

    @if ($complaints->isNotEmpty())
        <section class="card mb-6 overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-ink">Complaints about this driver</h2></div>
            <table class="w-full">
                <thead class="bg-surface-2"><tr><th class="table-head">Sent</th><th class="table-head">About</th><th class="table-head">Handled by</th><th class="table-head">Status</th></tr></thead>
                <tbody class="divide-y divide-line-soft">
                    @foreach ($complaints as $c)
                        <tr>
                            <td class="table-cell caption-4">{{ $c->created_at->timezone('Asia/Manila')->format('M j, Y') }}</td>
                            <td class="table-cell caption-4">
                                @php $link = $isAdmin ? route('admin.support.show', $c) : route('toda.complaints.show', $c); @endphp
                                <a href="{{ $link }}" class="underline">{{ \App\Http\Controllers\Web\Admin\SupportTicketController::CATEGORY_LABELS[$c->category] ?? $c->category }}</a>
                            </td>
                            <td class="table-cell caption-4">{{ $c->owner === 'TODA' ? 'TODA' : 'iPasada' }}</td>
                            <td class="table-cell"><x-status-badge :status="$c->status" />{{ $c->rating ? ' '.$c->rating.'★' : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['Driver code', $driver->driver_code ?? '—', 'ph-identification-badge'],
            ['TODA · body no.', $membership ? $membership->toda?->code.' · '.$membership->body_number : '—', 'ph-users-three'],
            ['Rating', number_format((float) $driver->rating_avg, 2).' ★ · '.$driver->total_trips.' trips', 'ph-star'],
            ['Warnings · suspensions', $counts['warnings'].' · '.$counts['suspensions'], 'ph-warning'],
        ] as [$label, $value, $icon])
            <div class="card p-4">
                <p class="caption-4 flex items-center gap-1.5 text-muted"><i class="ph {{ $icon }}" aria-hidden="true"></i> {{ $label }}</p>
                <p class="title-4 mt-1 text-ink">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <section class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">Timeline</h2>
            <p class="caption-5 text-muted">Warnings and suspensions, 1–2 star ratings, support requests about this driver’s trips, and SOS alerts on them. Newest first.</p>
        </div>
        @if ($timeline->isEmpty())
            <x-empty-state icon="ph-check-circle" title="Nothing on record" body="This driver has no warnings, low ratings, complaints or SOS alerts." />
        @else
            <ul class="divide-y divide-line-soft">
                @foreach ($timeline as $item)
                    @php [$icon, $color] = $kinds[$item['kind']] ?? ['ph-dot', 'text-muted']; $a = $item['action']; @endphp
                    <li class="flex flex-wrap items-start gap-4 px-6 py-4">
                        <i class="ph {{ $icon }} {{ $color }} mt-0.5 text-xl" aria-hidden="true"></i>
                        <div class="min-w-0 flex-1">
                            <p class="title-4 text-ink">{{ $item['title'] }}</p>
                            @if ($item['detail'])<p class="body-6 mt-1 whitespace-pre-line text-ink-3">{{ Str::limit($item['detail'], 300) }}</p>@endif
                            <p class="caption-5 mt-1 text-muted">
                                {{ $item['at']->timezone('Asia/Manila')->format('M j, Y g:i A') }}
                                @if ($a) · by {{ $a->issuer?->full_name ?? 'staff' }} @endif
                                @if ($a?->suspended_until) · until {{ $a->suspended_until->timezone('Asia/Manila')->format('M j, Y g:i A') }} @endif
                                @if ($a?->lifted_at) · ended {{ $a->lifted_at->timezone('Asia/Manila')->format('M j, Y') }}{{ $a->lift_reason ? ' ('.$a->lift_reason.')' : '' }} @endif
                                @if ($a?->acknowledged_at) · seen by the driver @endif
                            </p>
                        </div>
                        <div class="flex gap-2">
                            @if ($item['booking_id'])<a href="{{ route($isAdmin ? 'admin.rides.show' : 'toda.rides.show', $item['booking_id']) }}" class="btn-ghost">Ride</a>@endif
                            @if ($item['ticket_id'] && $isAdmin)<a href="{{ route('admin.support.show', $item['ticket_id']) }}" class="btn-ghost">Request</a>@endif
                            @if (! $a && $item['booking_id'])<a href="{{ route($routes.'.show', [$driver, 'booking' => $item['booking_id'], 'ticket' => $item['ticket_id']]) }}#act" class="btn-ghost">Act on this</a>@endif
                        </div>
                        @if ($isAdmin && $a && ! $a->lifted_at && ($a->action === 'WARNING' || $a->isActiveSuspension()))
                            <form method="POST" action="{{ route('admin.conduct.lift', $a) }}" class="flex w-full flex-wrap items-center gap-2 pl-9">
                                @csrf
                                <label for="lift_{{ $a->id }}" class="sr-only">Reason</label>
                                <input id="lift_{{ $a->id }}" name="lift_reason" required minlength="10" class="input max-w-md" placeholder="{{ $a->action === 'SUSPENSION' ? 'Why end it early?' : 'Why withdraw it?' }}">
                                <button class="btn-ghost">{{ $a->action === 'SUSPENSION' ? 'End suspension' : 'Withdraw warning' }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection

@section('inspector')
    <form id="act" method="POST" action="{{ route($routes.'.store', $driver) }}" class="card space-y-4 p-6">
        @csrf
        <h2 class="heading-6 text-ink">{{ $isAdmin ? 'Warn or suspend' : 'Give a warning' }}</h2>
        @if ($isAdmin)
            <div>
                <label for="action" class="label">Action</label>
                <select id="action" name="action" class="input">
                    <option value="WARNING" @selected(old('action') !== 'SUSPENSION')>Warning</option>
                    <option value="SUSPENSION" @selected(old('action') === 'SUSPENSION')>Suspension</option>
                </select>
            </div>
            <div>
                <label for="days" class="label">Suspension length (days)</label>
                <input id="days" name="days" type="number" min="1" max="90" value="{{ old('days', 3) }}" class="input">
                <p class="caption-5 mt-1 text-muted">Only used for a suspension. It ends by itself.</p>
                @error('days')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @else
            <input type="hidden" name="action" value="WARNING">
        @endif
        <div>
            <label for="category" class="label">About</label>
            <select id="category" name="category" class="input">
                @foreach ($categories as $k => $v)<option value="{{ $k }}" @selected(old('category') === $k)>{{ $v }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="reason" class="label">Reason (the driver sees this)</label>
            <textarea id="reason" name="reason" rows="4" required minlength="10" class="input" placeholder="A passenger reported speeding on the national road on Nov 29.">{{ old('reason') }}</textarea>
            @error('reason')<p class="field-error">{{ $message }}</p>@enderror
            @error('action')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <input type="hidden" name="booking_id" value="{{ old('booking_id', $prefill['booking']) }}">
        <input type="hidden" name="support_ticket_id" value="{{ old('support_ticket_id', $prefill['ticket']) }}">
        @if ($prefill['booking'])<p class="caption-5 text-muted">Linked to the ride you picked from the timeline.</p>@endif
        <button class="{{ $isAdmin ? 'btn-danger' : 'btn-primary' }} w-full"><i class="ph ph-gavel" aria-hidden="true"></i> Save</button>
        <p class="caption-5 text-muted">The driver gets a notification. Every action is written to the audit trail.</p>
    </form>
@endsection
