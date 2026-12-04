@extends('layouts.portal')

@section('title', 'Complaint')
@section('heading', $labels[$ticket->category] ?? 'Complaint')
@section('breadcrumb')<a href="{{ route('toda.complaints.index') }}" class="hover:underline">Complaints</a>@endsection
@section('actions')
    @include('partials.ticket-deadline', ['t' => $ticket])
    <x-status-badge :status="$ticket->status" class="px-3 py-1" />
@endsection

@section('content')
    <section class="card p-6">
        <h2 class="heading-6 text-brand-navy">What the passenger said</h2>
        <p class="caption-5 text-slate-500">{{ Str::before($ticket->user?->full_name ?? 'Passenger', ' ') }} · sent {{ $ticket->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }}</p>
        <p class="body-5 mt-4 whitespace-pre-line text-brand-navy">{{ $ticket->message }}</p>
        <dl class="mt-4 grid grid-cols-2 gap-4">
            <div><dt class="caption-4 text-slate-500">Driver</dt><dd class="body-5 mt-1 text-brand-navy">
                @if ($ticket->driver?->driverProfile)<a class="underline" href="{{ route('toda.conduct.show', $ticket->driver->driverProfile) }}">{{ $ticket->driver->full_name }} · conduct record</a>@else{{ $ticket->driver?->full_name ?? '—' }}@endif
            </dd></div>
            <div><dt class="caption-4 text-slate-500">Ride</dt><dd class="body-5 mt-1 text-brand-navy">
                @if ($ticket->booking)<a class="underline" href="{{ route('toda.rides.show', $ticket->booking) }}">{{ $ticket->booking->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }}</a>@else — @endif
            </dd></div>
        </dl>
    </section>

    @if ($ticket->reply)
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-brand-navy">Last reply</h2>
            <p class="body-5 mt-2 whitespace-pre-line text-brand-navy">{{ $ticket->reply }}</p>
        </section>
    @endif

    @include('partials.ticket-steps', ['ticket' => $ticket])
@endsection

@section('inspector')
    @if ($ticket->owner === 'TODA' && $ticket->status !== 'RESOLVED')
        <form method="POST" action="{{ route('toda.complaints.reply', $ticket) }}" class="card space-y-4 p-6">
            @csrf
            <h2 class="heading-6 text-brand-navy">Reply to the passenger</h2>
            <div>
                <label for="reply" class="label">Your reply</label>
                <textarea id="reply" name="reply" rows="6" required minlength="5" class="input" placeholder="Salamat po sa pag-report. Kinausap na namin ang driver…">{{ old('reply') }}</textarea>
                @error('reply')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="status" class="label">Then mark as</label>
                <select id="status" name="status" class="input">
                    <option value="RESOLVED">Resolved</option>
                    <option value="IN_PROGRESS">In progress (still on it)</option>
                </select>
            </div>
            <button class="btn-primary w-full"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Send reply</button>
            <p class="caption-5 text-slate-500">The passenger reads it in the app and rates how it was handled.</p>
        </form>
        <form method="POST" action="{{ route('toda.complaints.hand-over', $ticket) }}" class="card mt-6 space-y-3 p-6">
            @csrf
            <h2 class="heading-6 text-brand-navy">Pass to iPasada</h2>
            <p class="caption-5 text-slate-500">For a refund, a safety issue, or when the TODA can't settle it.</p>
            <input name="note" required minlength="5" maxlength="400" class="input" placeholder="Why iPasada should handle it">
            @error('note')<p class="field-error">{{ $message }}</p>@enderror
            <button class="btn-ghost w-full">Pass to iPasada support</button>
        </form>
    @else
        <div class="card p-6">
            <p class="body-6 text-slate-600">{{ $ticket->status === 'RESOLVED' ? 'This complaint is resolved.' : 'iPasada support is handling this one now.' }}</p>
        </div>
    @endif
@endsection
