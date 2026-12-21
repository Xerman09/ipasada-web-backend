@extends('layouts.portal')

@php
    $peso = fn ($v) => '₱'.number_format(abs((float) $v), 2);
    $types = ['TOP_UP' => 'Top-up', 'RIDE_FARE' => 'Ride fare', 'REFUND' => 'Refund', 'CREDIT' => 'Added by iPasada', 'DEBIT' => 'Taken by iPasada', 'FORFEIT' => 'Given up'];
@endphp
@section('title', 'Pitaka of '.($passenger->full_name ?? 'a passenger'))
@section('heading', $passenger->full_name ?? 'Unnamed passenger')
@section('breadcrumb')<a href="{{ route('admin.pitaka.index') }}" class="hover:underline">Pitaka</a>@endsection
@section('actions')
    <span class="caption-3 rounded-full px-3 py-1 {{ $wallet->is_frozen ? 'tone-red' : 'tone-emerald' }}">{{ $wallet->is_frozen ? 'Frozen' : 'Active' }}</span>
@endsection

@section('content')
    <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
        <section class="card h-fit overflow-hidden">
            <div class="flex flex-wrap gap-8 p-6">
                @foreach (['Balance' => $wallet->balance, 'Set aside for rides' => $wallet->held, 'Can be spent' => $wallet->available()] as $label => $value)
                    <div><p class="caption-4 text-muted">{{ $label }}</p><p class="heading-5 font-mono text-ink">{{ $peso($value) }}</p></div>
                @endforeach
                @if (\App\Support\StaffAccess::allows(auth()->user(), 'admin.passengers.show'))
                    <a class="btn-ghost ml-auto h-fit" href="{{ route('admin.passengers.show', $passenger) }}">Passenger’s account</a>
                @endif
            </div>
            @if ($entries->isEmpty())
                <x-empty-state icon="ph-receipt" title="Nothing in or out yet" />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px]">
                        <thead class="bg-surface-2"><tr><th class="table-head">When</th><th class="table-head">What</th><th class="table-head">Amount</th><th class="table-head">Balance after</th></tr></thead>
                        <tbody class="divide-y divide-line-soft">
                            @foreach ($entries as $e)
                                <tr>
                                    <td class="table-cell caption-5 text-muted">{{ $e->created_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }}</td>
                                    <td class="table-cell"><span class="body-5 text-ink">{{ $types[$e->type] ?? $e->type }}</span><span class="caption-5 block text-muted">{{ $e->description }}{{ $e->creator ? ' · by '.$e->creator->full_name : '' }}</span></td>
                                    <td class="table-cell font-mono">{{ $e->amount < 0 ? '−' : '+' }}{{ $peso($e->amount) }}</td>
                                    <td class="table-cell font-mono">{{ $peso($e->balance_after) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $entries->links() }}</div>
            @endif
        </section>

        <div class="space-y-6">
            <section class="card p-6">
                <h2 class="heading-6 text-ink">Adjust this Pitaka</h2>
                <p class="caption-5 text-muted">For a correction or goodwill. The passenger gets a notification with your reason. History is never edited: a mistake is fixed with a new entry.</p>
                @if ($waiting)<p class="caption-5 mt-2 text-muted"><a class="underline" href="{{ route('admin.adjustments.index') }}">{{ $waiting }} waiting for a second admin</a></p>@endif
                <form method="POST" action="{{ route('admin.pitaka.adjust', $passenger) }}" class="mt-4 space-y-4">
                    @csrf
                    <fieldset>
                        <legend class="label">Type</legend>
                        <div class="flex gap-4">
                            <label class="body-6 flex items-center gap-2"><input type="radio" name="kind" value="PITAKA_CREDIT" class="accent-brand-amber" @checked(old('kind', 'PITAKA_CREDIT') === 'PITAKA_CREDIT')> Add money</label>
                            <label class="body-6 flex items-center gap-2"><input type="radio" name="kind" value="PITAKA_DEBIT" class="accent-brand-amber" @checked(old('kind') === 'PITAKA_DEBIT')> Take money</label>
                        </div>
                    </fieldset>
                    <x-field name="amount" label="Amount (₱)" type="number" step="0.01" min="1" max="10000" required />
                    <x-field name="reason" label="Reason" required minlength="10" maxlength="200" />
                    <x-field name="reference" label="Reference (optional)" maxlength="120" />
                    <button class="btn-primary w-full">Submit</button>
                    <p class="caption-5 text-muted">{{ '₱'.number_format($threshold, 2) }} or more needs a second admin.</p>
                </form>
            </section>

            <section class="card p-6">
                <h2 class="heading-6 text-ink">{{ $wallet->is_frozen ? 'Unfreeze' : 'Freeze' }}</h2>
                @if ($wallet->is_frozen)
                    <p class="caption-5 text-muted">Frozen {{ $wallet->frozen_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }} by {{ $wallet->frozenBy?->full_name ?? 'an admin' }}: “{{ $wallet->frozen_reason }}”</p>
                @else
                    <p class="caption-5 text-muted">Stops topping up and paying with this Pitaka. Rides already booked can finish, and refunds still arrive.</p>
                @endif
                <form method="POST" action="{{ route($wallet->is_frozen ? 'admin.pitaka.unfreeze' : 'admin.pitaka.freeze', $passenger) }}" class="mt-4 space-y-4">
                    @csrf
                    <x-field name="freeze_reason" label="Reason" required minlength="10" maxlength="255" />
                    <button class="{{ $wallet->is_frozen ? 'btn-success' : 'btn-danger' }} w-full">{{ $wallet->is_frozen ? 'Unfreeze Pitaka' : 'Freeze Pitaka' }}</button>
                </form>
            </section>
        </div>
    </div>
@endsection
