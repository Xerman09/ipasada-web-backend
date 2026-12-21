@extends('layouts.portal')

@php
    $trip = $ride->trip;
    $discounts = ['NONE' => 'None', 'SENIOR' => 'Senior citizen', 'PWD' => 'PWD', 'STUDENT' => 'Student'];
    $map = fn ($point) => 'https://www.google.com/maps?q='.$point->latitude.','.$point->longitude;
    $payment = $ride->payments->sortByDesc('created_at')->first();
    $others = $trip ? $trip->bookings->where('id', '!=', $ride->id) : collect();
@endphp
@section('title', 'Ride')
@section('heading', ($ride->dropoff_address ?? 'Pinned drop-off'))
@section('breadcrumb')<a href="{{ route($routes.'.index') }}" class="hover:underline">Rides log</a>@endsection
@section('actions')
    <x-status-badge :status="$ride->trip_type" class="px-3 py-1" />
    <x-status-badge :status="$ride->status" class="px-3 py-1" />
@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-ink">Route and fare</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                <div class="col-span-2"><dt class="caption-4 text-muted">Pickup</dt>
                    <dd class="body-5 mt-1 text-ink">{{ $ride->pickup_address ?? 'Pinned pickup' }} · <a class="underline" href="{{ $map($ride->pickup_location) }}" target="_blank" rel="noopener">map</a>
                        @if ($ride->pickup_note)<span class="caption-5 block text-muted">Note for driver: “{{ $ride->pickup_note }}”</span>@endif</dd></div>
                <div class="col-span-2"><dt class="caption-4 text-muted">Drop-off</dt>
                    <dd class="body-5 mt-1 text-ink">{{ $ride->dropoff_address ?? 'Pinned drop-off' }} · <a class="underline" href="{{ $map($ride->dropoff_location) }}" target="_blank" rel="noopener">map</a></dd></div>
                @foreach ([
                    'Fare' => '₱'.number_format($ride->calculated_fare, 2),
                    'Discount' => ($discounts[$ride->discount_type] ?? $ride->discount_type).((float) $ride->discount_amount_applied > 0 ? ' (−₱'.number_format($ride->discount_amount_applied, 2).')' : ''),
                    'Payment' => $payment ? (['CASH' => 'Cash', 'GCASH' => 'GCash', 'MAYA' => 'Maya', 'WALLET_CREDIT' => 'Wallet credit', 'PITAKA' => 'Pitaka'][$payment->payment_method] ?? $payment->payment_method).' · '.ucfirst(strtolower($payment->status)) : '—',
                    'Baggage' => $ride->has_baggage ? 'Yes' : 'No',
                    'Needs help' => \App\Support\Assistance::label($ride->assistance) ?? 'No',
                    ...($isAdmin ? [
                        'Booking risk score' => $ride->origin_risk_score.' / 100',
                        'Booked from' => collect([$ride->origin_barangay, $ride->origin_municipality])->filter()->join(', ') ?: '—',
                    ] : []),
                ] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>

        @if ($ride->errand)
            @php $e = $ride->errand; @endphp
            <section class="card p-6 lg:col-span-2">
                <h2 class="heading-6 text-ink">{{ $e->kind === 'PABILI' ? 'Pabili (buy and bring)' : 'Padala (parcel)' }}</h2>
                <dl class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="sm:col-span-2 lg:col-span-4"><dt class="caption-4 text-muted">{{ $e->kind === 'PABILI' ? 'Items to buy' : 'Parcel' }}</dt><dd class="body-5 mt-1 whitespace-pre-line text-ink">{{ $e->items }}</dd></div>
                    <div><dt class="caption-4 text-muted">Errand fee (in the fare)</dt><dd class="body-5 mt-1 text-ink">₱{{ number_format($e->errand_fee, 2) }}</dd></div>
                    @if ($e->kind === 'PABILI')
                        <div><dt class="caption-4 text-muted">Item budget</dt><dd class="body-5 mt-1 text-ink">₱{{ number_format($e->budget, 2) }}</dd></div>
                        <div><dt class="caption-4 text-muted">Items cost (receipt)</dt><dd class="body-5 mt-1 text-ink">{{ $e->item_cost !== null ? '₱'.number_format($e->item_cost, 2) : 'Not bought yet' }}</dd></div>
                        <div><dt class="caption-4 text-muted">Passenger pays at delivery</dt><dd class="body-5 mt-1 text-ink">₱{{ number_format($e->amountDue($ride), 2) }}</dd></div>
                    @else
                        <div><dt class="caption-4 text-muted">Receiver</dt><dd class="body-5 mt-1 text-ink">{{ $e->recipient_name }}<span class="caption-5 block text-muted">{{ $e->recipient_phone }}</span></dd></div>
                    @endif
                </dl>
                <div class="mt-6 grid gap-4 sm:grid-cols-2">
                    @foreach (['pickup' => ['Pickup photo', $e->picked_up_at], 'delivery' => ['Delivery photo', $e->delivered_at]] as $which => [$label, $at])
                        <figure>
                            <figcaption class="caption-4 text-muted">{{ $label }}{{ $at ? ' · '.$at->timezone('Asia/Manila')->format('M j, g:i A') : '' }}</figcaption>
                            @if ($url = $e->photoUrl($which))
                                <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="{{ $label }}" class="mt-2 max-h-72 w-full rounded-lg border border-line object-contain bg-surface-2"></a>
                            @else
                                <p class="body-5 mt-2 rounded-lg border border-dashed border-line-strong p-6 text-center text-muted">Not taken yet</p>
                            @endif
                        </figure>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="card p-6">
            <h2 class="heading-6 text-ink">People</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                <div><dt class="caption-4 text-muted">Passenger</dt>
                    <dd class="body-5 mt-1 text-ink">
                        @if ($ride->passenger && $isAdmin)<a class="underline" href="{{ route('admin.passengers.show', $ride->passenger) }}">{{ $ride->passenger->full_name }}</a><span class="caption-5 block text-muted">{{ $ride->passenger->phone_number }}</span>
                        @elseif ($ride->passenger){{ $ride->passenger->full_name }}
                        @else Deleted passenger @endif
                    </dd></div>
                <div><dt class="caption-4 text-muted">Driver</dt>
                    <dd class="body-5 mt-1 text-ink">{{ $trip?->driver?->full_name ?? 'Not assigned' }}<span class="caption-5 block text-muted">{{ $trip?->driver?->phone_number }}</span></dd></div>
                @foreach ([
                    'Tricycle' => $trip?->vehicle ? $trip->vehicle->plate_number.($trip->vehicle->make_model ? ' · '.$trip->vehicle->make_model : '') : '—',
                    'TODA' => $trip?->toda ? $trip->toda->code.' · '.$trip->toda->name : '—',
                    'Terminal' => $trip?->terminal?->name ?? '—',
                    'Commission' => $trip?->commissionRecord ? '₱'.number_format($trip->commissionRecord->commission_amount, 2).' of ₱'.number_format($trip->commissionRecord->gross_fare, 2) : '—',
                ] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
                @if ($others->isNotEmpty())
                    <div class="col-span-2"><dt class="caption-4 text-muted">Shared with</dt>
                        <dd class="body-5 mt-1 text-ink">
                            @foreach ($others as $o)<a class="underline" href="{{ route($routes.'.show', $o) }}">{{ $o->passenger?->full_name ?? 'Passenger' }}</a>@if (! $loop->last), @endif @endforeach
                        </dd></div>
                @endif
            </dl>
        </section>
    </div>

    @if ($isAdmin && $payment && in_array($payment->status, ['PAID', 'REFUNDED'], true) && \App\Support\StaffAccess::allows(auth()->user(), 'admin.rides.refund'))
        @php
            $refund = \App\Models\MoneyAdjustment::where('payment_id', $payment->id)->whereIn('status', ['PENDING', 'APPLIED'])->latest()->first();
            $online = \App\Models\GatewayPayment::where('payable_type', $payment->getMorphClass())->where('payable_id', $payment->id)->whereIn('status', ['PAID', 'REFUNDED'])->latest('paid_at')->first();
            $methodName = ['GCASH' => 'GCash', 'MAYA' => 'Maya'][$online?->method] ?? null;
        @endphp
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-ink">Refund</h2>
            @if ($refund?->status === 'APPLIED' || $payment->status === 'REFUNDED')
                <p class="body-6 mt-2 text-ink-3">The ₱{{ number_format($payment->amount, 2) }} fare was refunded{{ $refund?->refund_to === 'PITAKA' ? ' to the passenger\'s Pitaka' : '' }}{{ $refund?->decided_at ? ' on '.$refund->decided_at->format('M j, Y') : '' }}.{{ $refund?->reason ? ' Reason: '.$refund->reason : '' }}</p>
                @foreach ($online?->refunds ?? [] as $back)
                    <p class="caption-5 mt-1 text-muted">₱{{ number_format($back->amount, 2) }} sent back to {{ $methodName }} through {{ ucfirst($online->gateway) }} on {{ $back->created_at->format('M j, Y g:i A') }} (ref. {{ $back->refund_ref }}). Reason: {{ $back->reason }}</p>
                @endforeach
            @elseif ($refund)
                <p class="body-6 mt-2 text-ink-3">A ₱{{ number_format($refund->amount, 2) }} refund is waiting for a second admin. <a class="underline" href="{{ route('admin.adjustments.index') }}">Open adjustments</a></p>
            @else
                @php $toPitaka = $payment->payment_method === 'PITAKA'; $canPitaka = ! $toPitaka && \App\Services\PitakaService::enabled(); @endphp
                @if ($toPitaka)
                    <p class="caption-5 text-muted">This fare was paid with Pitaka, so the ₱{{ number_format($payment->amount, 2) }} goes back to the passenger's Pitaka at once. The passenger is told.</p>
                @elseif ($online)
                    <p class="caption-5 text-muted">Sends the ₱{{ number_format($payment->amount, 2) }} fare back to the passenger's {{ $methodName }} through {{ ucfirst($online->gateway) }}, keeps the reason, and tells the passenger.</p>
                @else
                    <p class="caption-5 text-muted">Marks the ₱{{ number_format($payment->amount, 2) }} fare as refunded and tells the passenger. Send the money back yourself (GCash, Maya or cash) and put its reference here.</p>
                @endif
                <form method="POST" action="{{ route('admin.rides.refund', $ride) }}" class="mt-4 grid gap-3 md:grid-cols-[1fr_220px_auto] md:items-end">
                    @csrf
                    <div><label for="refund_reason" class="label">Reason</label><input id="refund_reason" name="reason" required minlength="10" maxlength="500" class="input" value="{{ old('reason') }}" placeholder="Driver never arrived but the fare was charged."></div>
                    <div><label for="refund_reference" class="label">Reference (optional)</label><input id="refund_reference" name="reference" maxlength="120" class="input" value="{{ old('reference') }}"></div>
                    <button class="btn-danger"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i> Refund</button>
                    @if ($canPitaka)
                        <fieldset class="md:col-span-3">
                            <legend class="label">Refund to</legend>
                            <div class="mt-1 flex flex-wrap gap-4">
                                <label class="body-6 flex items-center gap-2"><input type="radio" name="refund_to" value="PITAKA" class="accent-brand-amber" @checked(old('refund_to', 'PITAKA') === 'PITAKA')> The passenger's Pitaka, at once</label>
                                <label class="body-6 flex items-center gap-2"><input type="radio" name="refund_to" value="SOURCE" class="accent-brand-amber" @checked(old('refund_to') === 'SOURCE')> {{ $online ? 'Back to '.$methodName : 'By hand (cash, GCash or Maya)' }}, if the passenger prefers</label>
                            </div>
                        </fieldset>
                    @endif
                </form>
            @endif
        </section>
    @endif

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-ink">Timeline</h2>
            <ol class="mt-4 space-y-3">
                @foreach ($timeline as [$label, $at])
                    <li class="flex items-start gap-3">
                        <span class="mt-1.5 size-2.5 shrink-0 rounded-full bg-brand-amber" aria-hidden="true"></span>
                        <div><p class="body-5 text-ink">{{ $label }}</p><p class="caption-5 text-muted">{{ $at->format('M j, Y g:i:s A') }}</p></div>
                    </li>
                @endforeach
                @if (in_array($ride->status, ['CANCELLED', 'NO_SHOW'], true))
                    <li class="flex items-start gap-3">
                        <span class="mt-1.5 size-2.5 shrink-0 rounded-full bg-brand-crimson" aria-hidden="true"></span>
                        <div><p class="body-5 text-ink">{{ $ride->status === 'NO_SHOW' ? 'Marked as a missed pickup' : 'Cancelled' }}</p><p class="caption-5 text-muted">Last update {{ $ride->updated_at->format('M j, Y g:i:s A') }}</p></div>
                    </li>
                @endif
            </ol>
        </section>

        <section class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-ink">Driver offers</h2>
                <p class="caption-5 text-muted">Each driver this ride was offered to, in order.</p>
            </div>
            @if ($ride->dispatchLogs->isEmpty())
                <p class="body-6 px-6 pb-6 text-muted">No offers were sent.</p>
            @else
                <ul class="divide-y divide-line-soft">
                    @foreach ($ride->dispatchLogs->sortBy('offered_at') as $log)
                        <li class="flex items-center gap-3 px-6 py-3">
                            <p class="body-5 flex-1 text-ink">{{ $log->driver?->full_name ?? 'Driver' }}<span class="caption-5 block text-muted">Offered {{ $log->offered_at?->format('g:i:s A') }}{{ $log->responded_at ? ' · answered '.$log->responded_at->format('g:i:s A') : '' }}</span></p>
                            <span class="caption-3 rounded-full bg-surface-3 px-2 py-0.5 text-ink-2">{{ $log->outcome ? ucfirst(strtolower(str_replace('_', ' ', $log->outcome))) : 'No answer yet' }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-ink">Rating</h2>
            @if ($ride->rating)
                <p class="heading-6 mt-3 text-ink">{{ str_repeat('★', $ride->rating->rating) }}<span class="text-slate-300 dark:text-slate-600">{{ str_repeat('★', 5 - $ride->rating->rating) }}</span></p>
                @if ($ride->rating->feedback_text)<p class="body-5 mt-2 whitespace-pre-line text-ink">“{{ $ride->rating->feedback_text }}”</p>@endif
            @else
                <p class="body-6 mt-2 text-muted">Not rated.</p>
            @endif
        </section>

        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-ink">{{ $isAdmin ? 'SOS alerts and support requests' : 'SOS alerts' }}</h2></div>
            <ul class="divide-y divide-line-soft">
                @forelse ($sos as $s)
                    <li class="flex items-center gap-3 px-6 py-3">
                        <i class="ph ph-siren text-xl text-brand-crimson" aria-hidden="true"></i>
                        <p class="body-5 flex-1 text-ink">SOS by {{ $s->reporter?->full_name ?? 'someone on the trip' }}<span class="caption-5 block text-muted">{{ $s->created_at->format('M j, Y g:i A') }}</span></p>
                        <x-status-badge :status="$s->status" />
                    </li>
                @empty
                    <li class="body-6 px-6 py-3 text-muted">No SOS alerts on this trip.</li>
                @endforelse
                @foreach ($tickets as $t)
                    <li class="flex items-center gap-3 px-6 py-3">
                        <i class="ph ph-chats-circle text-xl text-muted" aria-hidden="true"></i>
                        <p class="body-5 flex-1 text-ink">{{ $topics[$t->category] ?? $t->category }}<span class="caption-5 block text-muted">{{ Str::limit($t->message, 60) }}</span></p>
                        <x-status-badge :status="$t->status" />
                        <a href="{{ route('admin.support.show', $t) }}" class="btn-ghost">Open</a>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>

    <p class="caption-5 mt-6 text-muted">Booking {{ $ride->id }}{{ $trip ? ' · trip '.$trip->id : '' }}. Opening this page is written to the audit trail. The boarding PIN is never shown here.</p>
@endsection
