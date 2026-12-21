@extends('layouts.portal')

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $tabs = ['ALL' => 'All', 'WITH_BALANCE' => 'With a balance', 'FROZEN' => 'Frozen'];
@endphp
@section('title', 'Pitaka')
@section('heading', 'Pitaka')
@section('breadcrumb', 'Money')

@section('content')
    @unless ($enabled)
        <p class="body-6 mb-6 rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-400/10 dark:text-amber-300">Pitaka is off, so passengers can’t see or use it. Turn it on in Configuration (PITAKA_ENABLED).</p>
    @endunless

    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['Held for passengers', $totals['balance'], 'Money passengers have in Pitaka. iPasada owes it to them in rides.'],
            ['Set aside for rides', $totals['held'], 'Part of the total, for rides not finished yet.'],
            ['Topped up this month', $totals['topups'], $topupEnabled ? 'Through GCash and Maya.' : 'Top-up is off.'],
            ['Paid for rides this month', $totals['fares'], 'Went to the drivers’ wallets.'],
        ] as [$label, $value, $note])
            <div class="card p-6">
                <p class="caption-4 text-muted">{{ $label }}</p>
                <p class="heading-5 mt-1 font-mono text-ink">{{ $peso($value) }}</p>
                <p class="caption-5 mt-1 text-muted">{{ $note }}</p>
            </div>
        @endforeach
    </div>

    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Filter wallets">
            @foreach ($tabs as $key => $label)
                <a href="{{ route('admin.pitaka.index', array_filter(['filter' => $key === 'ALL' ? null : $key, 'q' => $search ?: null])) }}" @if ($filter === $key) aria-current="page" @endif
                   class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $filter === $key ? 'chip-on' : 'border border-line bg-surface text-ink-2 hover:bg-surface-3' }}">
                    {{ $label }}
                    @if ($key === 'FROZEN')<span class="caption-3 font-mono {{ $filter === $key ? 'text-brand-amber' : 'text-muted' }}">{{ $frozen }}</span>@endif
                </a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route('admin.pitaka.index') }}" class="flex gap-2" role="search">
            @if ($filter !== 'ALL')<input type="hidden" name="filter" value="{{ $filter }}">@endif
            <label for="q" class="sr-only">Search passengers</label>
            <input id="q" name="q" value="{{ $search }}" class="input w-64" placeholder="Name or mobile number" autocomplete="off">
            <button class="btn-ghost"><i class="ph ph-magnifying-glass" aria-hidden="true"></i> Search</button>
        </form>
    </div>

    <div class="card overflow-hidden">
        @if ($wallets->isEmpty())
            <x-empty-state icon="ph-wallet" title="No Pitaka found" :body="$search ? 'Try another name or number.' : 'A Pitaka appears here once a passenger opens it in the app.'" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">Passenger</th><th class="table-head">Balance</th><th class="table-head">Set aside</th><th class="table-head">Status</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($wallets as $w)
                            <tr class="hover:bg-surface-2">
                                <td class="table-cell"><span class="body-5 text-ink">{{ $w->passenger?->full_name ?? 'Deleted passenger' }}</span><span class="caption-5 block text-muted">{{ $w->passenger?->phone_number }}</span></td>
                                <td class="table-cell font-mono">{{ $peso($w->balance) }}</td>
                                <td class="table-cell font-mono">{{ $peso($w->held) }}</td>
                                <td class="table-cell"><span class="caption-3 rounded-full px-2 py-0.5 {{ $w->is_frozen ? 'tone-red' : 'tone-emerald' }}">{{ $w->is_frozen ? 'Frozen' : 'Active' }}</span></td>
                                <td class="table-cell text-right">@if ($w->passenger)<a href="{{ route('admin.pitaka.show', $w->passenger_id) }}" class="btn-ghost">Open</a>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $wallets->links() }}</div>
        @endif
    </div>
@endsection
