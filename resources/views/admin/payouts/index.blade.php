@extends('layouts.portal')

@php $peso = fn ($v) => '₱'.number_format((float) $v, 2); @endphp
@section('title', 'Driver payouts')
@section('heading', 'Driver payouts')
@section('breadcrumb', 'Money')

@section('content')
    @unless ($enabled)
        <p class="body-6 mb-6 rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-400/10 dark:text-amber-300">Weekly payouts are off, so no new list is made. Turn them on in Configuration (DRIVER_PAYOUT_ENABLED).</p>
    @endunless
    @if ($errors->any())<p class="body-6 mb-6 rounded-lg bg-red-50 p-3 text-red-700 dark:bg-red-400/10 dark:text-red-300">{{ $errors->first() }}</p>@endif

    <div class="space-y-6">
        @if ($disputed->isNotEmpty())
            <section class="card overflow-hidden">
                <div class="p-6">
                    <h2 class="heading-6 text-ink">Drivers who say they were not paid</h2>
                    <p class="caption-5 text-muted">Ask the driver and the TODA president, then decide. “Not paid” puts the money back in the driver’s wallet and the TODA has to pay it again.</p>
                </div>
                @foreach ($disputed as $l)
                    <div class="border-t border-line-soft p-6">
                        <p class="body-4 text-ink">{{ $l->driver?->full_name }} · <span class="font-mono">{{ $peso($l->amount) }}</span> · {{ $l->toda?->name }}</p>
                        <p class="body-6 mt-1 text-ink">“{{ $l->dispute_note }}”</p>
                        <p class="caption-5 mt-1 text-muted">{{ $l->payout->period() }} · marked paid by {{ $l->payer?->full_name }} on {{ $l->paid_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }} · {{ $l->driver?->phone_number }}</p>
                        <form method="POST" action="{{ route('admin.payouts.resolve', $l) }}" class="mt-3 flex flex-wrap gap-2">@csrf
                            <input name="note" required minlength="10" maxlength="500" class="input min-w-64 flex-1" placeholder="What you found out" aria-label="What you found out">
                            <button name="outcome" value="PAID" class="btn-ghost">It was paid</button>
                            <button name="outcome" value="NOT_PAID" class="btn-danger">Not paid, put it back</button>
                        </form>
                    </div>
                @endforeach
            </section>
        @endif

        <section class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-ink">Weekly lists</h2>
                <p class="caption-5 text-muted">Every Monday, a list is made of the fares passengers paid by Pitaka, GCash or Maya in the week that ended on Sunday. What a driver did not claim moves to the next list.</p>
            </div>
            @if ($payouts->isEmpty())
                <x-empty-state icon="ph-hand-coins" title="No list yet" body="The first list is made once payouts are turned on." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px]">
                        <thead class="bg-surface-2"><tr><th class="table-head">Week</th><th class="table-head">Status</th><th class="table-head">Paid</th><th class="table-head">Not paid yet</th><th class="table-head"></th></tr></thead>
                        <tbody class="divide-y divide-line-soft">
                            @foreach ($payouts as $p)
                                <tr class="hover:bg-surface-2">
                                    <td class="table-cell body-5 text-ink">{{ $p->period() }}</td>
                                    <td class="table-cell"><span class="caption-3 rounded-full px-2 py-0.5 {{ $p->status === 'APPROVED' ? 'tone-emerald' : 'tone-amber' }}">{{ $p->status === 'APPROVED' ? 'Approved' : 'To approve' }}</span></td>
                                    <td class="table-cell font-mono">{{ $peso($p->paid_total) }}</td>
                                    <td class="table-cell font-mono">{{ $peso($p->unpaid_total) }}<span class="caption-5 block font-sans text-muted">{{ $p->unpaid_count }} {{ Str::plural('driver', $p->unpaid_count) }}</span></td>
                                    <td class="table-cell text-right"><a href="{{ route('admin.payouts.show', $p) }}" class="btn-ghost">Open</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $payouts->links() }}</div>
            @endif
        </section>
    </div>
@endsection
