@extends('layouts.portal')

@php
    $tabs = ['ALL' => 'All', 'SUSPENDED' => 'Suspended', 'PENALTY' => 'Unpaid penalty', 'VERIFIED' => 'Verified (Tier 2)'];
    $discounts = ['SENIOR' => 'Senior', 'PWD' => 'PWD', 'STUDENT' => 'Student'];
@endphp
@section('title', 'Passengers')
@section('heading', 'Passengers')
@section('breadcrumb', 'People')

@section('content')
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Filter passengers">
            @foreach ($tabs as $key => $label)
                <a href="{{ route('admin.passengers.index', array_filter(['filter' => $key === 'ALL' ? null : $key, 'q' => $search ?: null])) }}" @if ($filter === $key) aria-current="page" @endif
                   class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $filter === $key ? 'chip-on' : 'border border-line bg-surface text-ink-2 hover:bg-surface-3' }}">
                    {{ $label }}
                    @isset($counts[$key])<span class="caption-3 font-mono {{ $filter === $key ? 'text-brand-amber' : 'text-muted' }}">{{ $counts[$key] }}</span>@endisset
                </a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route('admin.passengers.index') }}" class="flex gap-2" role="search">
            @if ($filter !== 'ALL')<input type="hidden" name="filter" value="{{ $filter }}">@endif
            <label for="q" class="sr-only">Search passengers</label>
            <input id="q" name="q" value="{{ $search }}" class="input w-64" placeholder="Name or mobile number" autocomplete="off">
            <button class="btn-ghost"><i class="ph ph-magnifying-glass" aria-hidden="true"></i> Search</button>
        </form>
    </div>

    <div class="card overflow-hidden">
        @if ($passengers->isEmpty())
            <x-empty-state icon="ph-users" title="No passengers found" :body="$search ? 'Try another name or number.' : 'Passengers appear here once they sign up in the app.'" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px]">
                    <thead class="bg-surface-2">
                        <tr>
                            <th class="table-head">Passenger</th><th class="table-head">Identity</th><th class="table-head">Discount</th>
                            <th class="table-head">Rides</th><th class="table-head">Standing</th><th class="table-head">Joined</th><th class="table-head"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($passengers as $p)
                            @php $pp = $p->passengerProfile; @endphp
                            <tr class="hover:bg-surface-2">
                                <td class="table-cell"><span class="body-5 text-ink">{{ $p->full_name ?? 'Unnamed' }}</span><span class="caption-5 block text-muted">{{ $p->phone_number }}</span></td>
                                <td class="table-cell">{{ $pp?->kyc_tier === 'TIER_2_VERIFIED' ? 'Verified' : 'Basic' }}</td>
                                <td class="table-cell">{{ $discounts[$pp?->discount_type] ?? '—' }}</td>
                                <td class="table-cell font-mono">{{ $p->passenger_bookings_count }}</td>
                                <td class="table-cell">
                                    @if ($pp?->is_suspended)<x-status-badge status="SUSPENDED" />@endif
                                    @if ((float) $pp?->unpaid_penalty_balance > 0)<span class="caption-3 rounded-full bg-amber-100 dark:bg-amber-400/15 px-2 py-0.5 text-amber-800 dark:text-amber-300">₱{{ number_format($pp->unpaid_penalty_balance, 2) }} due</span>@endif
                                    @if (! $pp?->is_suspended && (float) $pp?->unpaid_penalty_balance <= 0)<x-status-badge status="ACTIVE" />@endif
                                </td>
                                <td class="table-cell caption-5 text-muted">{{ $p->created_at?->format('M j, Y') }}</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.passengers.show', $p) }}" class="btn-ghost">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $passengers->links() }}</div>
        @endif
    </div>
@endsection
