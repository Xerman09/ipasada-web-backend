@extends('layouts.portal')

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $who = fn ($a) => match ($a->kind) {
        'PASSENGER_REFUND' => $a->payment?->passenger?->full_name ?? 'Passenger',
        'ITEM_REFUND' => ($a->errandRefund?->passenger?->full_name ?? 'Passenger').($a->driver ? ' · from '.$a->driver->full_name.'’s wallet' : ' · iPasada pays'),
        'PITAKA_CREDIT', 'PITAKA_DEBIT' => $a->passenger?->full_name ?? 'Passenger',
        default => $a->driver?->full_name ?? 'Driver',
    };
    $sign = fn ($a) => in_array($a->kind, ['WALLET_DEBIT', 'PITAKA_DEBIT'], true) ? '−' : '+';
@endphp
@section('title', 'Wallet adjustments and refunds')
@section('heading', 'Adjustments and refunds')
@section('breadcrumb', 'Money')

@section('content')
    <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
        <div class="space-y-6">
            @if ($itemRefunds->isNotEmpty())
                <section class="card overflow-hidden">
                    <div class="p-6">
                        <h2 class="heading-6 text-ink">Pabili item refunds</h2>
                        <p class="caption-5 text-muted">Passengers who say their items were wrong, missing, damaged or not delivered. Check the photos, then decline, or approve and choose who pays. Pay the passenger back by GCash or cash and note the reference.</p>
                    </div>
                    @error('item_refund')<p class="caption-5 px-6 pb-3 text-red-700">{{ $message }}</p>@enderror
                    @foreach ($itemRefunds as $r)
                        @php($e = $r->errand)
                        <div class="border-t border-line-soft p-6">
                            <p class="body-4 text-ink">{{ \App\Models\ErrandRefund::REASONS[$r->reason] ?? $r->reason }} · <span class="font-mono">{{ $peso($r->amount) }}</span> of {{ $peso($e->item_cost) }} · {{ $r->passenger?->full_name }}</p>
                            <p class="body-6 mt-1 text-ink">“{{ $r->note }}”</p>
                            <p class="caption-5 mt-1 text-muted">Items: {{ $e->items }} · driver {{ $r->booking?->trip?->driver?->full_name ?? 'unknown' }} · asked {{ $r->created_at->diffForHumans() }} · <a class="underline" href="{{ route('admin.rides.show', $r->booking_id) }}">ride</a></p>
                            <div class="mt-3 flex flex-wrap gap-3">
                                @foreach (['pickup' => 'Items and receipt', 'delivery' => 'At delivery'] as $which => $label)
                                    @if ($url = $e->photoUrl($which))
                                        <a href="{{ $url }}" target="_blank" rel="noopener" class="block w-40"><img src="{{ $url }}" alt="{{ $label }}" class="h-28 w-40 rounded-lg object-cover"><span class="caption-5 text-muted">{{ $label }}</span></a>
                                    @else
                                        <span class="caption-5 flex h-28 w-40 items-center justify-center rounded-lg bg-surface-2 text-muted">{{ $label }}: no photo</span>
                                    @endif
                                @endforeach
                            </div>
                            <div class="mt-4 grid gap-3 lg:grid-cols-2">
                                <form method="POST" action="{{ route('admin.item-refunds.approve', $r) }}" class="space-y-2">@csrf
                                    <div class="flex gap-2">
                                        <input name="amount" type="number" step="0.01" min="1" max="{{ (float) $e->item_cost }}" value="{{ (float) $r->amount }}" required class="input w-32" aria-label="Refund amount">
                                        <input name="reference" maxlength="120" class="input flex-1" placeholder="GCash / cash reference" aria-label="Payment reference">
                                    </div>
                                    <fieldset class="flex gap-4">
                                        <legend class="sr-only">Who pays</legend>
                                        <label class="body-6 flex items-center gap-2"><input type="radio" name="paid_by" value="DRIVER" required class="accent-brand-amber"> Driver at fault (from wallet)</label>
                                        <label class="body-6 flex items-center gap-2"><input type="radio" name="paid_by" value="IPASADA" class="accent-brand-amber"> iPasada covers</label>
                                    </fieldset>
                                    <input name="note" required minlength="10" maxlength="400" class="input w-full" placeholder="What the photos show" aria-label="Approval reason">
                                    <button class="btn-success"><i class="ph ph-check" aria-hidden="true"></i> Approve refund</button>
                                </form>
                                <form method="POST" action="{{ route('admin.item-refunds.decline', $r) }}" class="flex h-fit gap-2">@csrf
                                    <input name="note" required minlength="5" maxlength="500" class="input flex-1" placeholder="Why it is declined (the passenger sees this)" aria-label="Decline reason">
                                    <button class="btn-danger">Decline</button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="card overflow-hidden">
                <div class="p-6">
                    <h2 class="heading-6 text-ink">Waiting for a second admin</h2>
                    <p class="caption-5 text-muted">Amounts of {{ $peso($threshold) }} or more need another admin to approve. You cannot approve your own.</p>
                </div>
                @forelse ($pending as $a)
                    <div class="border-t border-line-soft p-6">
                        <div class="flex flex-wrap items-start gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="body-4 text-ink">{{ $a->label() }} · <span class="font-mono">{{ $sign($a) }}{{ $peso($a->amount) }}</span> · {{ $who($a) }}</p>
                                <p class="body-6 mt-1 text-ink">“{{ $a->reason }}”</p>
                                <p class="caption-5 mt-1 text-muted">Asked by {{ $a->requester?->full_name }} {{ $a->created_at->diffForHumans() }}{{ $a->reference ? ' · ref '.$a->reference : '' }}
                                    @if ($a->payment?->booking_id) · <a class="underline" href="{{ route('admin.rides.show', $a->payment->booking_id) }}">ride</a>@endif</p>
                            </div>
                        </div>
                        @if ($a->requested_by === $me)
                            <p class="caption-5 mt-3 text-muted">Waiting for another admin.</p>
                        @else
                            <div class="mt-4 grid gap-3 md:grid-cols-[auto_1fr]">
                                <form method="POST" action="{{ route('admin.adjustments.approve', $a) }}">@csrf
                                    <button class="btn-success"><i class="ph ph-check" aria-hidden="true"></i> Approve and apply</button>
                                </form>
                                <form method="POST" action="{{ route('admin.adjustments.reject', $a) }}" class="flex gap-2">@csrf
                                    <input name="note" required minlength="5" maxlength="500" class="input flex-1" placeholder="Why it is rejected" aria-label="Rejection reason">
                                    <button class="btn-danger">Reject</button>
                                </form>
                            </div>
                        @endif
                    </div>
                @empty
                    <x-empty-state icon="ph-check-circle" title="Nothing waiting" />
                @endforelse
            </section>

            <section class="card overflow-hidden">
                <div class="p-6">
                    <h2 class="heading-6 text-ink">History</h2>
                    <p class="caption-5 text-muted">Refunds are started from a ride’s page in the Rides log.</p>
                </div>
                @if ($history->isEmpty())
                    <x-empty-state icon="ph-receipt" title="No adjustments yet" />
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[760px]">
                            <thead class="bg-surface-2"><tr><th class="table-head">Decided</th><th class="table-head">What</th><th class="table-head">Who</th><th class="table-head">Amount</th><th class="table-head">Reason</th><th class="table-head">Outcome</th></tr></thead>
                            <tbody class="divide-y divide-line-soft">
                                @foreach ($history as $a)
                                    <tr>
                                        <td class="table-cell caption-5 text-muted">{{ $a->decided_at?->format('M j, Y g:i A') }}</td>
                                        <td class="table-cell">{{ $a->label() }}</td>
                                        <td class="table-cell">{{ $who($a) }}</td>
                                        <td class="table-cell font-mono">{{ $sign($a) }}{{ $peso($a->amount) }}</td>
                                        <td class="table-cell body-6 max-w-[260px]">{{ $a->reason }}@if ($a->reference)<span class="caption-5 block text-muted">ref {{ $a->reference }}</span>@endif</td>
                                        <td class="table-cell">
                                            <span class="caption-3 rounded-full px-2 py-0.5 {{ $a->status === 'APPLIED' ? 'tone-emerald' : 'tone-red' }}">{{ $a->status === 'APPLIED' ? 'Applied' : 'Rejected' }}</span>
                                            <span class="caption-5 block text-muted">{{ $a->requester?->full_name }}{{ $a->approved_by && $a->approved_by !== $a->requested_by ? ' · '.($a->status === 'APPLIED' ? 'approved' : 'rejected').' by '.$a->approver?->full_name : '' }}</span>
                                            @if ($a->decision_note)<span class="caption-5 block text-muted">{{ $a->decision_note }}</span>@endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="p-4">{{ $history->links() }}</div>
                @endif
            </section>
        </div>

        <section class="card h-fit p-6">
            <h2 class="heading-6 text-ink">Adjust a driver’s wallet</h2>
            <p class="caption-5 text-muted">For a wrong commission, a goodwill credit or a correction. The driver gets a notification with your reason.</p>
            <form method="POST" action="{{ route('admin.adjustments.store') }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <label for="driver_id" class="label">Driver</label>
                    <select id="driver_id" name="driver_id" class="input" required>
                        <option value="">Choose a driver</option>
                        @foreach ($drivers as $d)<option value="{{ $d->id }}" @selected(old('driver_id') === $d->id)>{{ $d->full_name }} · {{ $peso($d->wallet?->balance) }}</option>@endforeach
                    </select>
                </div>
                <fieldset>
                    <legend class="label">Type</legend>
                    <div class="flex gap-4">
                        <label class="body-6 flex items-center gap-2"><input type="radio" name="kind" value="WALLET_CREDIT" class="accent-brand-amber" @checked(old('kind', 'WALLET_CREDIT') === 'WALLET_CREDIT')> Add money</label>
                        <label class="body-6 flex items-center gap-2"><input type="radio" name="kind" value="WALLET_DEBIT" class="accent-brand-amber" @checked(old('kind') === 'WALLET_DEBIT')> Take money</label>
                    </div>
                </fieldset>
                <x-field name="amount" label="Amount (₱)" type="number" step="0.01" min="1" max="50000" required />
                <div>
                    <label for="reason" class="label">Reason</label>
                    <textarea id="reason" name="reason" rows="3" required minlength="10" maxlength="500" class="input" placeholder="Commission charged twice on the Nov 28 trip.">{{ old('reason') }}</textarea>
                </div>
                <x-field name="reference" label="Reference (optional)" maxlength="120" />
                <button class="btn-primary w-full">Submit</button>
                <p class="caption-5 text-muted">Under {{ $peso($threshold) }} it applies right away. Change the limit in Configuration (MONEY_APPROVAL_THRESHOLD).</p>
            </form>
        </section>
    </div>
@endsection
