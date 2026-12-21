@extends('layouts.portal')

@php
    $types = \App\Models\DataRequest::TYPES;
    $isPassenger = $account && $account->hasRole('PASSENGER') && ! $account->is_delete;
@endphp
@section('title', 'Data request')
@section('heading', $types[$dr->type].' · '.$dr->requester_name)
@section('breadcrumb')<a href="{{ route('admin.privacy.index') }}" class="hover:underline">Privacy</a>@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-ink">Request</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Received' => $dr->received_at->format('M j, Y').' by '.strtolower(\App\Models\DataRequest::CHANNELS[$dr->channel]),
                    'Answer by' => $dr->due_on->format('M j, Y'),
                    'Contact' => $dr->contact,
                    'Account' => $account ? ($account->is_delete ? 'Erased account' : $account->full_name.' · '.$account->phone_number) : 'Not linked',
                    'Recorded by' => $dr->recorder?->full_name,
                    'Status' => ['OPEN' => 'Open', 'DONE' => 'Done', 'DENIED' => 'Denied'][$dr->status],
                ] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
                <div class="col-span-2"><dt class="caption-4 text-muted">Details</dt><dd class="body-5 mt-1 whitespace-pre-line text-ink">{{ $dr->details }}</dd></div>
                @if ($dr->outcome)
                    <div class="col-span-2"><dt class="caption-4 text-muted">What was done</dt><dd class="body-5 mt-1 whitespace-pre-line text-ink">{{ $dr->outcome }}<span class="caption-5 block text-muted">{{ $dr->closer?->full_name }} · {{ $dr->closed_at?->format('M j, Y') }}</span></dd></div>
                @endif
            </dl>
        </section>

        @if ($dr->status === 'OPEN')
            <div class="space-y-6">
                @if ($dr->type === 'COPY')
                    <section class="card p-6">
                        <h2 class="heading-6 text-ink">Their data</h2>
                        @if ($isPassenger)
                            <p class="caption-5 text-muted">Account details, contacts, saved places, consents, rides, ratings, help requests and SOS alerts, as a JSON file. Send it only to the contact you verified.</p>
                            <a href="{{ route('admin.privacy.requests.export', $dr) }}" class="btn-navy mt-4"><i class="ph ph-download-simple" aria-hidden="true"></i> Download copy</a>
                        @else
                            <p class="body-6 mt-2 text-muted">Download works for passenger accounts. For a driver or someone without an account, gather the data by hand.</p>
                        @endif
                    </section>
                @endif

                @if ($dr->type === 'ERASURE')
                    <section class="card p-6">
                        <h2 class="heading-6 text-ink">Erase the account</h2>
                        @if (! $isPassenger)
                            <p class="body-6 mt-2 text-muted">Only a linked passenger account can be erased here. Close driver and portal accounts from their own pages.</p>
                        @elseif ($erasureBlocker)
                            <p class="body-6 mt-2 rounded-lg bg-amber-50 dark:bg-amber-400/10 p-3 text-amber-900 dark:text-amber-300">Not yet: {{ $erasureBlocker }}</p>
                        @else
                            <p class="caption-5 text-muted">Blanks their name, number, email, address and contacts and signs out every phone. Rides, payments, ratings and SOS records stay, without their details. This cannot be undone.</p>
                            @if (($pitaka = (float) \App\Models\PassengerWallet::where('passenger_id', $account->id)->value('balance')) > 0)
                                <p class="body-6 mt-2 rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-400/10 dark:text-amber-300">They still have ₱{{ number_format($pitaka, 2) }} in Pitaka. It can’t be cashed out and is lost when the account is erased, so make sure they know.</p>
                            @endif
                            <form method="POST" action="{{ route('admin.privacy.requests.erase', $dr) }}" class="mt-4 flex flex-wrap gap-3">
                                @csrf
                                <input name="confirm" required class="input w-40" placeholder="Type ERASE" aria-label="Type ERASE to confirm" autocomplete="off">
                                <button class="btn-danger">Erase account</button>
                            </form>
                        @endif
                    </section>
                @endif

                <form method="POST" action="{{ route('admin.privacy.requests.close', $dr) }}" class="card space-y-4 p-6">
                    @csrf
                    <h2 class="heading-6 text-ink">Close the request</h2>
                    <div><label for="outcome" class="label">What was done</label>
                        <textarea id="outcome" name="outcome" rows="3" required minlength="5" class="input" placeholder="Corrected the birthday and told her by email on Dec 3.">{{ old('outcome') }}</textarea></div>
                    <div class="flex flex-wrap gap-3">
                        <button name="status" value="DONE" class="btn-primary">Done</button>
                        <button name="status" value="DENIED" class="btn-ghost">Denied (say why above)</button>
                    </div>
                </form>
            </div>
        @endif
    </div>
@endsection
