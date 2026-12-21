@extends('layouts.portal')

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $tones = ['READY' => 'tone-amber', 'HELD' => 'tone-red', 'PAID' => 'tone-emerald', 'CONFIRMED' => 'tone-emerald', 'DISPUTED' => 'tone-red', 'CARRIED' => 'bg-surface-3 text-muted'];
@endphp
@section('title', 'Payout '.$payout->period())
@section('heading', $payout->period())
@section('breadcrumb')<a href="{{ route('admin.payouts.index') }}" class="hover:underline">Driver payouts</a>@endsection

@section('content')
    @if ($errors->any())<p class="body-6 mb-6 rounded-lg bg-red-50 p-3 text-red-700 dark:bg-red-400/10 dark:text-red-300">{{ $errors->first() }}</p>@endif

    <div class="space-y-6">
        <section class="card flex flex-wrap items-center gap-4 p-6">
            @if ($payout->status === 'DRAFT')
                <p class="body-6 min-w-64 flex-1 text-ink">Check the amounts and the drivers on hold, then approve. Nobody can be paid before that.</p>
                <form method="POST" action="{{ route('admin.payouts.approve', $payout) }}">@csrf<button class="btn-success"><i class="ph ph-check" aria-hidden="true"></i> Approve this list</button></form>
            @else
                <p class="body-6 text-ink">Approved by {{ $payout->approver?->full_name }} on {{ $payout->approved_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }}.</p>
            @endif
        </section>

        @forelse ($groups as $g)
            <section class="card overflow-hidden">
                <div class="flex flex-wrap items-start gap-4 p-6">
                    <div class="min-w-0 flex-1">
                        <h2 class="heading-6 text-ink">{{ $g['toda']?->name ?? 'Drivers in no TODA' }}</h2>
                        @if ($g['toda'])<p class="caption-5 text-muted">Payout cash at this TODA: {{ $peso($g['cash']) }}</p>@endif
                    </div>
                    @if ($latest && $payout->status === 'APPROVED' && $g['toda'] && $g['due'] > 0)
                        <form method="POST" action="{{ route('admin.payouts.send', [$payout, $g['toda']]) }}" class="flex flex-wrap items-end gap-2">@csrf
                            <input type="hidden" name="amount" value="{{ $g['due'] }}">
                            <input name="reference" required maxlength="120" class="input w-56" placeholder="Receipt or transfer number" aria-label="Receipt or transfer number">
                            <button class="btn-primary">Record {{ $peso($g['due']) }} sent</button>
                        </form>
                    @endif
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[720px]">
                        <thead class="bg-surface-2"><tr><th class="table-head">Driver</th><th class="table-head">Fares</th><th class="table-head">From before</th><th class="table-head">Payout</th><th class="table-head">Status</th></tr></thead>
                        <tbody class="divide-y divide-line-soft">
                            @foreach ($g['lines'] as $l)
                                <tr>
                                    <td class="table-cell"><span class="body-5 text-ink">{{ $l->driver?->full_name }}</span><span class="caption-5 block text-muted">{{ $l->driver?->phone_number }}</span></td>
                                    <td class="table-cell font-mono">{{ $peso($l->fares) }}</td>
                                    <td class="table-cell font-mono">{{ $peso($l->carried) }}</td>
                                    <td class="table-cell font-mono">{{ $peso($l->amount) }}</td>
                                    <td class="table-cell">
                                        <span class="caption-3 rounded-full px-2 py-0.5 {{ $tones[$l->status] }}">{{ \App\Models\DriverPayoutLine::LABELS[$l->status] }}</span>
                                        @if ($l->status === 'HELD')
                                            <span class="caption-5 mt-1 block text-muted">{{ $l->hold_reason }}</span>
                                            <form method="POST" action="{{ route('admin.payouts.release', $l) }}" class="mt-2 flex gap-2">@csrf
                                                <input name="note" required minlength="10" maxlength="500" class="input w-56" placeholder="Why it can be paid" aria-label="Why it can be paid">
                                                <button class="btn-ghost">Release</button>
                                            </form>
                                        @elseif ($l->resolution)
                                            <span class="caption-5 mt-1 block text-muted">{{ $l->resolution }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @empty
            <section class="card"><x-empty-state icon="ph-hand-coins" title="Nobody to pay this week" body="No fare was paid by Pitaka, GCash or Maya, or commission used it all." /></section>
        @endforelse

        @if ($sends->isNotEmpty())
            <section class="card p-6">
                <h2 class="heading-6 text-ink">Cash sent</h2>
                <ul class="mt-3 space-y-2">
                    @foreach ($sends as $s)
                        <li class="body-6 text-ink">{{ $peso($s->amount) }} to {{ $s->toda?->name }}<span class="caption-5 text-muted"> · ref {{ $s->reference }} · {{ $s->sender?->full_name }}, {{ $s->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }}</span></li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
@endsection
