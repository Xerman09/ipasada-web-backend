@extends('layouts.portal')

@php
    $labels = \App\Models\LostItem::LABELS;
    $tone = ['REPORTED' => 'tone-amber', 'FOUND' => 'tone-sky', 'RETURNED' => 'tone-emerald', 'NOT_FOUND' => 'tone-slate'];
@endphp
@section('title', 'Lost and found')
@section('heading', 'Lost and found')
@section('breadcrumb', $isAdmin ? 'Overview' : 'My TODA')

@section('content')
    <nav class="mb-4 flex gap-2" aria-label="Filter">
        @foreach (['open' => 'Open', 'closed' => 'Closed'] as $key => $label)
            @php $active = ($key === 'open') === $open; @endphp
            <a href="{{ route($routes.'.index', $key === 'closed' ? ['show' => 'closed'] : []) }}" @if ($active) aria-current="page" @endif
               class="button-sm rounded-lg px-3 py-2 {{ $active ? 'chip-on' : 'border border-line bg-surface text-ink-2 hover:bg-surface-3' }}">{{ $label }}</a>
        @endforeach
    </nav>
    <p class="caption-5 mb-4 text-muted">Passengers report items from Help in the app. The driver of that ride is asked to check the tricycle. Each update here is sent to the passenger.</p>

    @forelse ($items as $item)
        <section class="card mb-4 p-6">
            <div class="flex flex-wrap items-start gap-3">
                <div class="min-w-0 flex-1">
                    <p class="body-4 text-ink">{{ $item->description }}</p>
                    <p class="caption-5 mt-1 text-muted">
                        Reported {{ $item->created_at->format('M j, Y g:i A') }}
                        @if ($item->booking) · ride on {{ $item->booking->created_at->format('M j') }} from {{ $item->booking->pickup_address ?? 'a pinned pickup' }} · <a class="underline" href="{{ route(($isAdmin ? 'admin' : 'toda').'.rides.show', $item->booking_id) }}">ride</a>@endif
                        @if ($isAdmin && $item->ticket) · <a class="underline" href="{{ route('admin.support.show', $item->support_ticket_id) }}">support request</a>@endif
                    </p>
                    <dl class="mt-3 grid gap-3 sm:grid-cols-3">
                        <div><dt class="caption-4 text-muted">Passenger</dt><dd class="body-6 text-ink">{{ $item->passenger?->full_name ?? 'Deleted' }}<span class="caption-5 block text-muted">{{ $item->passenger?->phone_number }}</span></dd></div>
                        <div><dt class="caption-4 text-muted">Driver</dt><dd class="body-6 text-ink">{{ $item->driver?->full_name ?? 'Not known' }}<span class="caption-5 block text-muted">{{ $item->driver?->phone_number }}</span></dd></div>
                        <div><dt class="caption-4 text-muted">TODA</dt><dd class="body-6 text-ink">{{ $item->toda?->code ?? '—' }}</dd></div>
                    </dl>
                    @if ($item->note)<p class="caption-5 mt-3 rounded-lg bg-surface-2 p-3 text-ink-3">“{{ $item->note }}” · {{ $item->updater?->full_name }} {{ $item->updated_at->diffForHumans() }}</p>@endif
                </div>
                <span class="caption-3 rounded-full px-2 py-0.5 {{ $tone[$item->status] }}">{{ $labels[$item->status] }}</span>
            </div>
            @unless ($item->closed_at)
                <form method="POST" action="{{ route($routes.'.update', $item) }}" class="mt-4 flex flex-wrap items-center gap-3 border-t border-line-soft pt-4">
                    @csrf
                    <select name="status" class="input w-auto" aria-label="New status">
                        @foreach (['FOUND' => 'Found', 'RETURNED' => 'Returned to the passenger', 'NOT_FOUND' => 'Not found, close it'] as $k => $l)
                            @if ($k !== $item->status)<option value="{{ $k }}">{{ $l }}</option>@endif
                        @endforeach
                    </select>
                    <input name="note" maxlength="500" class="input min-w-[240px] flex-1" placeholder="Note for the passenger, e.g. claim it at the Poblacion terminal" aria-label="Note for the passenger">
                    <button class="btn-primary">Update</button>
                </form>
            @endunless
        </section>
    @empty
        <div class="card"><x-empty-state icon="ph-backpack" :title="$open ? 'No open items' : 'No closed items'" /></div>
    @endforelse
    <div class="mt-4">{{ $items->links() }}</div>
@endsection
