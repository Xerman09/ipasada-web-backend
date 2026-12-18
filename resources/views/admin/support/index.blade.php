@extends('layouts.portal')

@section('title', 'Support inbox')
@section('heading', 'Support inbox')
@section('breadcrumb', 'Overview')

@section('content')
    <section class="mb-6 grid gap-4 sm:grid-cols-2 2xl:grid-cols-4" aria-label="Last 30 days">
        @foreach ([
            ['Late now', $lateCount, $lateCount ? 'text-brand-crimson' : 'text-ink'],
            ['Resolved on time (30 days)', $handled['on_time'] !== null ? $handled['on_time'].'%' : '—', 'text-ink'],
            ['Average time to resolve', $handled['hours'] !== null ? $handled['hours'].' h' : '—', 'text-ink'],
            ['Passengers\' rating', $handled['rating'] ? $handled['rating'].' of 5 ('.$handled['ratings'].')' : '—', 'text-ink'],
        ] as [$label, $value, $tone])
            <div class="card p-4"><p class="caption-4 text-muted">{{ $label }}</p><p class="title-3 mt-1 {{ $tone }}">{{ $value }}</p></div>
        @endforeach
    </section>

    @if ($reviews->isNotEmpty())
        <section class="card mb-6 border-l-4 border-brand-amber p-6">
            <h2 class="heading-6 text-ink">Drivers to review</h2>
            <p class="caption-5 text-muted">Repeated complaints about one driver. The TODA can act too; it closes when someone warns, suspends or decides no action is needed.</p>
            <ul class="mt-3 space-y-2">
                @foreach ($reviews as $r)
                    <li class="body-6 flex flex-wrap items-center gap-2">
                        <span class="font-semibold text-ink">{{ $r->driver?->full_name }}</span>
                        <span class="text-muted">{{ $r->toda?->code }} · {{ $r->reason }}</span>
                        @if ($r->driver_response)<span class="caption-4 rounded-full bg-surface-3 px-2 py-0.5 text-ink-3">Driver gave their side</span>@endif
                        @if ($r->driver?->driverProfile)<a href="{{ route('admin.conduct.show', $r->driver->driverProfile) }}" class="caption-3 text-brand-sky hover:underline">Open record</a>@endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <div class="card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-ink">Requests from passengers and drivers</h2>
                <p class="caption-5 text-muted">Safety concerns first, then by deadline. Ride problems go to the driver's TODA first; iPasada takes over if it runs late.</p>
                <p class="caption-5 mt-1 text-muted">On call now: <span class="{{ $onCallNow ? 'font-semibold text-ink' : 'font-semibold text-brand-crimson' }}">{{ $onCallNow?->full_name ?? 'no one' }}</span> · <a href="{{ route('admin.support.on-call.index') }}" class="text-brand-sky hover:underline">On-call rota</a></p>
            </div>
            <nav class="flex flex-wrap gap-2" aria-label="Filter">
                @foreach ([null => 'All open', 'LATE' => 'Late', 'IPASADA' => 'With iPasada', 'TODA' => 'With a TODA', 'IN_PROGRESS' => 'In progress', 'RESOLVED' => 'Resolved'] as $value => $label)
                    <a href="{{ route('admin.support.index', $value ? ['status' => $value] : []) }}"
                       class="btn-ghost {{ ($status ?? null) === ($value ?: null) ? 'bg-surface-3' : '' }}">{{ $label }}{{ $value === 'LATE' && $lateCount ? ' ('.$lateCount.')' : '' }}</a>
                @endforeach
            </nav>
        </div>
        @if ($tickets->isEmpty())
            <x-empty-state icon="ph-tray" title="No requests here" body="New messages from passengers show up here." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">Topic</th><th class="table-head">From</th><th class="table-head">Message</th><th class="table-head">Handled by</th><th class="table-head">Status</th><th class="table-head">Deadline</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($tickets as $t)
                            <tr>
                                <td class="table-cell">
                                    @if ($t->category === 'SAFETY')<i class="ph ph-warning text-brand-crimson" aria-hidden="true"></i>@endif
                                    {{ $labels[$t->category] ?? $t->category }}
                                </td>
                                <td class="table-cell">{{ $t->user?->full_name ?? 'Deleted account' }} @if ($t->user?->role)<x-status-badge :status="$t->user->role->value" />@endif<br><span class="caption-5 text-muted">{{ $t->user?->phone_number }}</span></td>
                                <td class="table-cell max-w-xs">{{ Str::limit($t->message, 90) }}</td>
                                <td class="table-cell caption-4">{{ $t->owner === 'TODA' ? ($t->toda?->code ?? 'TODA') : 'iPasada' }}</td>
                                <td class="table-cell"><x-status-badge :status="$t->status" />{{ $t->rating ? ' '.$t->rating.'★' : '' }}</td>
                                <td class="table-cell">@include('partials.ticket-deadline', ['t' => $t])</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.support.show', $t) }}" class="btn-ghost">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $tickets->links() }}</div>
        @endif
    </div>
@endsection
