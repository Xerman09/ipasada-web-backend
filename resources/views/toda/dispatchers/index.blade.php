@extends('layouts.portal')

@section('title', 'Dispatchers')
@section('heading', 'Dispatchers')
@section('breadcrumb', $currentToda->name)

@section('content')
    <div class="space-y-6">
        <section class="card p-6" aria-labelledby="who-heading">
            <h2 id="who-heading" class="heading-6 text-ink">Terminal staff who book rides</h2>
            <p class="body-6 mt-1 text-muted">A dispatcher signs in to this portal with their own phone and password, and a code texted to them each time. They only see <strong>Book a ride</strong> for {{ $currentToda->name }}: they book for walk-ins and callers, and see and cancel only their own bookings. Switch one off when they stop working for the TODA; they are signed out at once.</p>
        </section>

        <section class="card overflow-hidden" aria-labelledby="list-heading">
            <h2 id="list-heading" class="heading-6 px-6 pt-6 text-ink">Your dispatchers <span class="caption-5 text-muted">({{ $dispatchers->where('is_active', true)->count() }} active, up to {{ $max }})</span></h2>
            @if ($dispatchers->isEmpty())
                <p class="body-6 px-6 pb-6 pt-2 text-muted">No dispatchers yet. Add one with the form.</p>
            @else
                <table class="mt-3 w-full text-left">
                    <thead class="caption-4 border-b border-line-soft text-muted">
                        <tr><th class="px-6 py-2">Name</th><th class="px-6 py-2">Phone</th><th class="px-6 py-2">Booked today</th><th class="px-6 py-2"><span class="sr-only">Action</span></th></tr>
                    </thead>
                    <tbody class="body-6">
                        @foreach ($dispatchers as $d)
                            <tr class="border-b border-line-soft last:border-0 {{ $d->is_active ? '' : 'opacity-60' }}">
                                <td class="px-6 py-3 text-ink">{{ $d->full_name }} @unless ($d->is_active)<span class="caption-5 tone-slate ml-1 rounded-full px-2 py-0.5">Off</span>@endunless</td>
                                <td class="px-6 py-3 font-mono text-ink-2">{{ $d->phone_number }}</td>
                                <td class="px-6 py-3 font-mono text-ink-2">{{ $today[$d->id] ?? 0 }}</td>
                                <td class="px-6 py-3 text-right">
                                    <form method="POST" action="{{ route('toda.dispatchers.toggle', $d->id) }}">
                                        @csrf
                                        <button class="btn-ghost">{{ $d->is_active ? 'Switch off' : 'Switch on' }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ route('toda.dispatchers.store') }}" class="card space-y-4 p-6">
        @csrf
        <div>
            <h2 class="heading-6 text-ink">Add a dispatcher</h2>
            <p class="body-6 mt-1 text-muted">Use their own mobile number: the sign-in code is texted there. Tell them the password in person, not by text.</p>
        </div>
        <x-field name="full_name" label="Full name" />
        <x-field name="phone_number" label="Mobile number" help="+639XXXXXXXXX" />
        <x-field name="password" label="Password" type="password" help="At least 10 characters, with letters and numbers." />
        <x-field name="password_confirmation" label="Type the password again" type="password" />
        <button class="btn-primary w-full"><i class="ph ph-user-plus" aria-hidden="true"></i> Add dispatcher</button>
    </form>
@endsection
