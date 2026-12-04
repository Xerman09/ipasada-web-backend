@extends('layouts.portal')

@section('title', 'Support request')
@section('heading', $labels[$ticket->category] ?? 'Support request')
@section('breadcrumb')<a href="{{ route('admin.support.index') }}" class="hover:underline">Support inbox</a>@endsection
@section('actions')
    @include('partials.ticket-deadline', ['t' => $ticket])
    <span class="caption-4 rounded-full bg-slate-100 px-3 py-1 text-slate-700">With {{ $ticket->owner === 'TODA' ? ($ticket->toda?->code ?? 'the TODA') : 'iPasada' }}</span>
    <x-status-badge :status="$ticket->status" class="px-3 py-1" />
@endsection

@section('content')
    <section class="card p-6">
        <h2 class="heading-6 text-brand-navy">Message</h2>
        <p class="caption-5 text-slate-500">Sent {{ $ticket->created_at->format('M j, Y g:i A') }}</p>
        <p class="body-5 mt-4 whitespace-pre-line text-brand-navy">{{ $ticket->message }}</p>
    </section>

    <section class="card mt-6 p-6">
        <h2 class="heading-6 text-brand-navy">{{ $ticket->user?->hasRole('DRIVER') ? 'Driver' : 'Passenger' }}</h2>
        <dl class="mt-4 grid grid-cols-2 gap-4">
            @foreach ([
                'Name' => $ticket->user?->full_name ?? 'Deleted account',
                'Mobile' => $ticket->user?->phone_number ?? '—',
                'Ride' => $ticket->booking
                    ? new \Illuminate\Support\HtmlString('<a class="underline" href="'.e(route('admin.rides.show', $ticket->booking)).'">'.e($ticket->booking->created_at->format('M j, Y g:i A').' · '.($ticket->booking->dropoff_address ?? 'pinned drop-off')).'</a>')
                    : 'Not about a specific ride',
                'Account page' => $ticket->user?->hasRole('PASSENGER')
                    ? new \Illuminate\Support\HtmlString('<a class="underline" href="'.e(route('admin.passengers.show', $ticket->user)).'">Open</a>')
                    : ($ticket->user?->driverProfile ? new \Illuminate\Support\HtmlString('<a class="underline" href="'.e(route('admin.drivers.show', $ticket->user->driverProfile)).'">Open</a>') : '—'),
                'Ride status' => $ticket->booking?->status ? ucfirst(strtolower(str_replace('_', ' ', $ticket->booking->status))) : '—',
                'About driver' => $ticket->driver
                    ? ($ticket->driver->driverProfile ? new \Illuminate\Support\HtmlString('<a class="underline" href="'.e(route('admin.conduct.show', $ticket->driver->driverProfile)).'">'.e($ticket->driver->full_name).' · conduct record</a>') : $ticket->driver->full_name)
                    : '—',
            ] as $k => $v)
                <div><dt class="caption-4 text-slate-500">{{ $k }}</dt><dd class="body-5 mt-1 text-brand-navy">{{ $v }}</dd></div>
            @endforeach
        </dl>
    </section>

    @if ($ticket->reply)
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-brand-navy">Last reply</h2>
            <p class="caption-5 text-slate-500">By {{ $ticket->repliedBy?->full_name ?? 'staff' }}, {{ $ticket->replied_at?->format('M j, Y g:i A') }}</p>
            <p class="body-5 mt-4 whitespace-pre-line text-brand-navy">{{ $ticket->reply }}</p>
        </section>
    @endif

    @include('partials.ticket-steps', ['ticket' => $ticket, 'showActor' => true])
@endsection

@section('inspector')
    <form method="POST" action="{{ route('admin.support.reply', $ticket) }}" class="card space-y-4 p-6">
        @csrf
        <h2 class="heading-6 text-brand-navy">{{ $ticket->reply ? 'Send a new reply' : 'Reply' }}</h2>
        <div>
            <label for="reply" class="label">Your reply</label>
            <textarea id="reply" name="reply" rows="6" required minlength="5" class="input" placeholder="Salamat sa pag-report. …">{{ old('reply') }}</textarea>
            @error('reply')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="status" class="label">Then mark as</label>
            <select id="status" name="status" class="input">
                <option value="RESOLVED" @selected(old('status') === 'RESOLVED')>Resolved</option>
                <option value="IN_PROGRESS" @selected(old('status') === 'IN_PROGRESS')>In progress (we're still on it)</option>
            </select>
        </div>
        <button class="btn-primary w-full"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Send reply</button>
        <p class="caption-5 text-slate-500">They see this under Help center → My requests and get a notification.</p>
    </form>

    @if ($ticket->status !== 'RESOLVED')
        <form method="POST" action="{{ route('admin.support.hand-over', $ticket) }}" class="card mt-6 space-y-3 p-6">
            @csrf
            @if ($ticket->owner === 'TODA')
                <h2 class="heading-6 text-brand-navy">Take it over</h2>
                <p class="caption-5 text-slate-500">iPasada handles it from now, with {{ \App\Services\ComplaintService::TAKEOVER_HOURS }} hours to answer. Replying here also works without taking it over.</p>
                <input type="hidden" name="to" value="IPASADA">
                <button class="btn-ghost w-full">Take over from {{ $ticket->toda?->code ?? 'the TODA' }}</button>
            @elseif ($ticket->toda_id)
                <h2 class="heading-6 text-brand-navy">Send to the TODA</h2>
                <p class="caption-5 text-slate-500">{{ $ticket->toda?->name }} answers it, with a new deadline. If they run late it comes back here.</p>
                <input type="hidden" name="to" value="TODA">
                <input name="note" maxlength="400" class="input" placeholder="Note for the TODA (optional)">
                <button class="btn-ghost w-full">Send to {{ $ticket->toda?->code }}</button>
            @endif
        </form>
    @endif
@endsection
