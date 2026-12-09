@extends('layouts.portal')

@section('title', 'Wallet cash-in')
@section('heading', 'Driver wallet cash-in')
@section('breadcrumb', $currentToda->name)

@section('content')
    <section class="card overflow-hidden" x-data="{ open: null }">
        <div class="p-6">
            <h2 class="heading-6 text-ink">Approved drivers</h2>
            <p class="caption-5 text-muted">Receive cash in person, then credit it here. Locked wallets unlock once the balance is back at ₱0.00 or more.</p>
        </div>
        @if ($wallets->isEmpty())
            <x-empty-state icon="ph-wallet" title="No driver wallets yet" body="Wallets are created when an administrator approves a driver from your TODA." />
        @else
            <ul class="divide-y divide-line-soft">
                @foreach ($wallets as $w)
                    @php $negative = $w->balance < 0; @endphp
                    <li class="p-6">
                        <div class="flex flex-wrap items-center gap-4">
                            <span class="caption-3 flex size-10 items-center justify-center rounded-lg bg-surface-3 font-mono text-ink-2">{{ $bodyNumbers[$w->driver_id] ?? '—' }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="title-3 text-ink">{{ $w->driver?->full_name }}</p>
                                @if ($w->is_locked)<p class="caption-4 text-brand-crimson">Locked · cannot join queues until topped up</p>@endif
                            </div>
                            <span class="body-4 rounded-full px-3 py-1 font-mono {{ $negative ? 'bg-red-100 dark:bg-red-400/15 text-brand-crimson' : 'tone-emerald' }}">₱{{ number_format($w->balance, 2) }}</span>
                            <button type="button" class="btn-ghost" @click="open = open === @alpine($w->id) ? null : @alpine($w->id)"><i class="ph ph-hand-coins" aria-hidden="true"></i> Cash in</button>
                        </div>
                        <form x-cloak x-show="open === @alpine($w->id)" x-collapse method="POST" action="{{ route('toda.wallet.credit', $w) }}" class="mt-4 grid gap-3 rounded-xl bg-surface-2 p-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                            @csrf
                            <x-field :id="'amount_'.$w->id" name="amount" label="Amount received (₱)" type="number" step="0.01" min="20" max="5000" required />
                            <x-field :id="'ref_'.$w->id" name="reference" label="Receipt no. (optional)" maxlength="100" />
                            <button class="btn-success">Credit wallet</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection

@section('inspector')
    <div class="card p-6">
        <h2 class="heading-6 text-ink">Recent transactions</h2>
        @forelse ($recent as $t)
            <div class="mt-4 flex items-center gap-3">
                <span class="flex size-8 items-center justify-center rounded-lg {{ $t->amount >= 0 ? 'tone-emerald' : 'bg-red-100 dark:bg-red-400/15 text-brand-crimson' }}">
                    <i class="ph {{ $t->amount >= 0 ? 'ph-arrow-down-left' : 'ph-arrow-up-right' }}" aria-hidden="true"></i>
                </span>
                <span class="min-w-0 flex-1">
                    <span class="body-5 block truncate text-ink">{{ $t->wallet?->driver?->full_name }}</span>
                    <span class="caption-5 text-muted">{{ ucwords(strtolower(str_replace('_', ' ', $t->type))) }} · {{ $t->created_at->diffForHumans() }}</span>
                </span>
                <span class="body-4 font-mono {{ $t->amount >= 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-brand-crimson' }}">{{ $t->amount >= 0 ? '+' : '' }}₱{{ number_format($t->amount, 2) }}</span>
            </div>
        @empty
            <p class="body-6 mt-2 text-muted">Cash-ins and commission deductions appear here.</p>
        @endforelse
    </div>
@endsection
