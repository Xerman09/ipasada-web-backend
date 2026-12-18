@extends('layouts.portal')

@section('title', 'Complaints')
@section('heading', 'Complaints')
@section('breadcrumb', $currentToda->name)

@section('content')
    @if ($reviews->isNotEmpty())
        <section class="card mb-6 border-l-4 border-brand-amber p-6">
            <h2 class="heading-6 text-ink">Drivers to review</h2>
            <p class="caption-5 text-muted">These drivers had repeated complaints. Open the record to give a warning, or close the review if no action is needed.</p>
            <ul class="mt-3 space-y-2">
                @foreach ($reviews as $r)
                    <li class="body-6 flex flex-wrap items-center gap-2">
                        <span class="font-semibold text-ink">{{ $r->driver?->full_name }}</span>
                        <span class="text-muted">{{ $r->reason }}</span>
                        @if ($r->driver_response)<span class="caption-4 rounded-full bg-surface-3 px-2 py-0.5 text-ink-3">Driver gave their side</span>@endif
                        @if ($r->driver?->driverProfile)<a href="{{ route('toda.conduct.show', $r->driver->driverProfile) }}" class="caption-3 text-brand-sky hover:underline">Open record</a>@endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <div class="card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-ink">Complaints about your rides</h2>
                <p class="caption-5 text-muted">Answer each before its deadline. If it runs late, iPasada support takes it over.</p>
            </div>
            <nav class="flex gap-2" aria-label="Filter">
                <a href="{{ route('toda.complaints.index') }}" class="btn-ghost {{ $resolved ? '' : 'bg-surface-3' }}">Open</a>
                <a href="{{ route('toda.complaints.index', ['status' => 'RESOLVED']) }}" class="btn-ghost {{ $resolved ? 'bg-surface-3' : '' }}">Resolved</a>
            </nav>
        </div>
        @if ($tickets->isEmpty())
            <x-empty-state icon="ph-chats-circle" title="{{ $resolved ? 'Nothing resolved yet' : 'No open complaints' }}" body="Complaints passengers send about your drivers' rides show up here." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">Topic</th><th class="table-head">Driver</th><th class="table-head">Message</th><th class="table-head">Handled by</th><th class="table-head">Deadline</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($tickets as $t)
                            <tr>
                                <td class="table-cell">{{ $labels[$t->category] ?? $t->category }}</td>
                                <td class="table-cell">{{ $t->driver?->full_name ?? '—' }}</td>
                                <td class="table-cell max-w-xs">{{ Str::limit($t->message, 90) }}</td>
                                <td class="table-cell caption-4">{{ $t->owner === 'TODA' ? 'Your TODA' : 'iPasada' }}</td>
                                <td class="table-cell">@include('partials.ticket-deadline', ['t' => $t])</td>
                                <td class="table-cell text-right"><a href="{{ route('toda.complaints.show', $t) }}" class="btn-ghost">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $tickets->links() }}</div>
        @endif
    </div>
@endsection
