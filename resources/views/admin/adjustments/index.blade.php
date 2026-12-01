@extends('layouts.portal')

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $who = fn ($a) => $a->kind === 'PASSENGER_REFUND' ? ($a->payment?->passenger?->full_name ?? 'Passenger') : ($a->driver?->full_name ?? 'Driver');
    $sign = fn ($a) => $a->kind === 'WALLET_DEBIT' ? '−' : '+';
@endphp
@section('title', 'Wallet adjustments and refunds')
@section('heading', 'Adjustments and refunds')
@section('breadcrumb', 'Money')

@section('content')
    <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
        <div class="space-y-6">
            <section class="card overflow-hidden">
                <div class="p-6">
                    <h2 class="heading-6 text-brand-navy">Waiting for a second admin</h2>
                    <p class="caption-5 text-slate-500">Amounts of {{ $peso($threshold) }} or more need another admin to approve. You cannot approve your own.</p>
                </div>
                @forelse ($pending as $a)
                    <div class="border-t border-slate-100 p-6">
                        <div class="flex flex-wrap items-start gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="body-4 text-brand-navy">{{ $a->label() }} · <span class="font-mono">{{ $sign($a) }}{{ $peso($a->amount) }}</span> · {{ $who($a) }}</p>
                                <p class="body-6 mt-1 text-brand-navy">“{{ $a->reason }}”</p>
                                <p class="caption-5 mt-1 text-slate-500">Asked by {{ $a->requester?->full_name }} {{ $a->created_at->diffForHumans() }}{{ $a->reference ? ' · ref '.$a->reference : '' }}
                                    @if ($a->payment?->booking_id) · <a class="underline" href="{{ route('admin.rides.show', $a->payment->booking_id) }}">ride</a>@endif</p>
                            </div>
                        </div>
                        @if ($a->requested_by === $me)
                            <p class="caption-5 mt-3 text-slate-500">Waiting for another admin.</p>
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
                    <h2 class="heading-6 text-brand-navy">History</h2>
                    <p class="caption-5 text-slate-500">Refunds are started from a ride’s page in the Rides log.</p>
                </div>
                @if ($history->isEmpty())
                    <x-empty-state icon="ph-receipt" title="No adjustments yet" />
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[760px]">
                            <thead class="bg-slate-50"><tr><th class="table-head">Decided</th><th class="table-head">What</th><th class="table-head">Who</th><th class="table-head">Amount</th><th class="table-head">Reason</th><th class="table-head">Outcome</th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($history as $a)
                                    <tr>
                                        <td class="table-cell caption-5 text-slate-500">{{ $a->decided_at?->format('M j, Y g:i A') }}</td>
                                        <td class="table-cell">{{ $a->label() }}</td>
                                        <td class="table-cell">{{ $who($a) }}</td>
                                        <td class="table-cell font-mono">{{ $sign($a) }}{{ $peso($a->amount) }}</td>
                                        <td class="table-cell body-6 max-w-[260px]">{{ $a->reason }}@if ($a->reference)<span class="caption-5 block text-slate-500">ref {{ $a->reference }}</span>@endif</td>
                                        <td class="table-cell">
                                            <span class="caption-3 rounded-full px-2 py-0.5 {{ $a->status === 'APPLIED' ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-800' }}">{{ $a->status === 'APPLIED' ? 'Applied' : 'Rejected' }}</span>
                                            <span class="caption-5 block text-slate-500">{{ $a->requester?->full_name }}{{ $a->approved_by && $a->approved_by !== $a->requested_by ? ' · '.($a->status === 'APPLIED' ? 'approved' : 'rejected').' by '.$a->approver?->full_name : '' }}</span>
                                            @if ($a->decision_note)<span class="caption-5 block text-slate-500">{{ $a->decision_note }}</span>@endif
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
            <h2 class="heading-6 text-brand-navy">Adjust a driver’s wallet</h2>
            <p class="caption-5 text-slate-500">For a wrong commission, a goodwill credit or a correction. The driver gets a notification with your reason.</p>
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
                <p class="caption-5 text-slate-500">Under {{ $peso($threshold) }} it applies right away. Change the limit in Configuration (MONEY_APPROVAL_THRESHOLD).</p>
            </form>
        </section>
    </div>
@endsection
