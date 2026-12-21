@extends('layouts.portal')

@php $peso = fn ($v) => '₱'.number_format((float) $v, 2); @endphp
@section('title', 'Driver payouts')
@section('heading', 'Weekly driver payouts')
@section('breadcrumb', $currentToda->name)

@section('content')
    @error('payout')<p class="body-6 mb-6 rounded-lg bg-red-50 p-3 text-red-700 dark:bg-red-400/10 dark:text-red-300">{{ $message }}</p>@enderror

    <div class="space-y-6">
        <section class="card overflow-hidden">
            <div class="flex flex-wrap items-start gap-6 p-6">
                <div class="min-w-0 flex-1">
                    <h2 class="heading-6 text-ink">To pay</h2>
                    <p class="caption-5 text-muted">Fares passengers paid by Pitaka, GCash or Maya. Hand the driver the cash first, then press Paid. The driver confirms it in the app.</p>
                </div>
                <div class="text-right"><p class="caption-4 text-muted">Cash from iPasada</p><p class="heading-5 font-mono text-ink">{{ $peso($cash) }}</p></div>
            </div>
            @if ($open->isEmpty())
                <x-empty-state icon="ph-hand-coins" title="Nobody to pay now" body="A new list comes every Monday, after iPasada approves it." />
            @else
                <ul class="divide-y divide-line-soft">
                    @foreach ($open as $l)
                        @php $amount = $payable[$l->id]; @endphp
                        <li class="flex flex-wrap items-center gap-4 p-6">
                            <span class="caption-3 flex size-10 items-center justify-center rounded-lg bg-surface-3 font-mono text-ink-2">{{ $bodyNumbers[$l->driver_id] ?? '—' }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="title-3 text-ink">{{ $l->driver?->full_name }}</p>
                                <p class="caption-5 text-muted">{{ $l->payout->period() }}{{ $l->carried > 0 ? ' · '.$peso($l->carried).' from before' : '' }}{{ $amount < (float) $l->amount ? ' · less commission since Monday' : '' }}</p>
                            </div>
                            <span class="body-4 font-mono text-ink">{{ $peso($amount) }}</span>
                            @if ($l->status === 'HELD')
                                <span class="caption-3 tone-red rounded-full px-2 py-0.5">On hold by iPasada</span>
                            @elseif ($amount <= 0)
                                <span class="caption-5 text-muted">Used by commission</span>
                            @elseif ($cash + 0.004 < $amount)
                                <span class="caption-5 text-muted">Waiting for iPasada’s cash</span>
                            @else
                                <form method="POST" action="{{ route('toda.payouts.paid', $l) }}">@csrf
                                    <input type="hidden" name="amount" value="{{ $amount }}">
                                    <button class="btn-success"><i class="ph ph-check" aria-hidden="true"></i> Paid</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-ink">Paid</h2></div>
            @if ($history->isEmpty())
                <x-empty-state icon="ph-receipt" title="No payout yet" />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[600px]">
                        <thead class="bg-surface-2"><tr><th class="table-head">Paid on</th><th class="table-head">Driver</th><th class="table-head">Week</th><th class="table-head">Amount</th><th class="table-head">Status</th></tr></thead>
                        <tbody class="divide-y divide-line-soft">
                            @foreach ($history as $l)
                                <tr>
                                    <td class="table-cell caption-5 text-muted">{{ $l->paid_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }}</td>
                                    <td class="table-cell">{{ $l->driver?->full_name }}</td>
                                    <td class="table-cell caption-5 text-muted">{{ $l->payout->period() }}</td>
                                    <td class="table-cell font-mono">{{ $peso($l->amount) }}</td>
                                    <td class="table-cell"><span class="caption-3 rounded-full px-2 py-0.5 {{ $l->status === 'DISPUTED' ? 'tone-red' : 'tone-emerald' }}">{{ \App\Models\DriverPayoutLine::LABELS[$l->status] }}</span>@if ($l->dispute_note && $l->status === 'DISPUTED')<span class="caption-5 mt-1 block text-muted">“{{ $l->dispute_note }}”</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $history->links() }}</div>
            @endif
        </section>
    </div>
@endsection
