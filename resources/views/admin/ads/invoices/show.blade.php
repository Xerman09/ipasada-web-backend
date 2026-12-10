@extends('layouts.portal')

@php
    $month = \Illuminate\Support\Carbon::createFromFormat('Y-m', $invoice->period);
    $label = $invoice->isOverdue() ? 'Overdue' : ['ISSUED' => 'Unpaid', 'PAID' => 'Paid', 'VOID' => 'Voided'][$invoice->status];
@endphp
@section('title', $invoice->number)
@section('heading', 'Invoice '.$invoice->number)
@section('breadcrumb', 'Advertising')
@section('actions')
    <a href="{{ route('admin.ad-invoices.index') }}" class="btn-ghost"><i class="ph ph-arrow-left" aria-hidden="true"></i> All invoices</a>
    <button type="button" data-print class="btn-ghost"><i class="ph ph-printer" aria-hidden="true"></i> Print or save as PDF</button>
@endsection

@section('content')
    @error('invoice')<p class="mb-4 rounded-lg bg-red-50 p-3 body-6 text-brand-crimson dark:bg-red-400/10">{{ $message }}</p>@enderror
    @if (session('pay_link'))
        <div class="mb-4 rounded-xl border border-line p-4">
            <p class="body-6 text-ink">Pay link for {{ $invoice->advertiser?->business_name }}:</p>
            <input readonly value="{{ session('pay_link') }}" class="input mt-2 font-mono" aria-label="Pay link">
        </div>
    @endif

    <div class="grid gap-6 xl:grid-cols-[1fr_340px]">
        <section class="card p-8">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="heading-5 text-ink">iPasada</p>
                    <p class="caption-5 text-muted">Advertising in the iPasada passenger app</p>
                </div>
                <div class="text-right">
                    <p class="body-4 text-ink">{{ $invoice->number }}</p>
                    <p class="caption-5 text-muted">Issued {{ $invoice->created_at->format('M j, Y') }} · due {{ $invoice->due_on->format('M j, Y') }}</p>
                    <span class="caption-3 mt-1 inline-block rounded-full px-2 py-0.5 {{ $invoice->isOverdue() ? 'tone-crimson' : ['ISSUED' => 'tone-amber', 'PAID' => 'tone-emerald', 'VOID' => 'tone-slate'][$invoice->status] }}">{{ $label }}</span>
                </div>
            </div>

            <div class="mt-6">
                <p class="caption-4 text-muted">Bill to</p>
                <p class="body-5 text-ink">{{ $invoice->advertiser?->business_name ?? 'Deleted advertiser' }}</p>
                <p class="caption-5 text-muted">{{ collect([$invoice->advertiser?->contact_person, $invoice->advertiser?->phone, $invoice->advertiser?->email])->filter()->implode(' · ') }}</p>
            </div>

            <table class="mt-6 w-full">
                <thead class="bg-surface-2"><tr><th class="table-head">Ad campaign, {{ $month->format('F Y') }}</th><th class="table-head text-right">Views</th><th class="table-head text-right">Taps</th><th class="table-head text-right">Amount</th></tr></thead>
                <tbody class="divide-y divide-line-soft">
                    @foreach ($invoice->lines as $line)
                        <tr><td class="table-cell body-6">{{ $line->campaign?->name ?? 'Removed campaign' }}</td><td class="table-cell body-6 text-right font-mono">{{ number_format($line->views) }}</td><td class="table-cell body-6 text-right font-mono">{{ number_format($line->taps) }}</td><td class="table-cell body-6 text-right font-mono">₱{{ number_format($line->amount, 2) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr><td class="table-cell caption-5 text-muted" colspan="4">{{ number_format($invoice->views) }} views at ₱{{ number_format($invoice->rate_per_1000_views, 2) }} per 1,000, and {{ number_format($invoice->taps) }} taps at ₱{{ number_format($invoice->rate_per_tap, 2) }} each. Taps blocked by the fraud guard are not charged.</td></tr>
                    <tr><td class="table-cell body-4 text-ink" colspan="3">Total</td><td class="table-cell body-4 text-right font-mono text-ink">₱{{ number_format($invoice->total, 2) }}</td></tr>
                </tfoot>
            </table>

            @if ($invoice->status === 'PAID')
                <p class="body-6 mt-6 text-ink-2">Paid {{ $invoice->paid_at->format('M j, Y') }} by {{ \App\Services\AdBillingService::PAID_VIA[$invoice->paid_via] ?? $invoice->paid_via }}{{ $invoice->payment_reference ? ' (ref. '.$invoice->payment_reference.')' : '' }}.</p>
            @elseif ($invoice->status === 'VOID')
                <p class="body-6 mt-6 text-ink-2">Voided: {{ $invoice->void_reason }}</p>
            @endif
        </section>

        @if ($invoice->status === 'ISSUED')
            <aside class="space-y-6 print:hidden">
                @if ($online)
                    <section class="card p-6">
                        <h2 class="heading-6 text-ink">Pay by GCash or Maya</h2>
                        <p class="caption-5 text-muted">Makes a link to send the advertiser. The invoice is marked paid by itself when they pay.</p>
                        <form method="POST" action="{{ route('admin.ad-invoices.pay-link', $invoice) }}" class="mt-4 flex gap-2">
                            @csrf
                            <button name="method" value="GCASH" class="btn-ghost flex-1">GCash link</button>
                            <button name="method" value="MAYA" class="btn-ghost flex-1">Maya link</button>
                        </form>
                    </section>
                @endif
                <section class="card p-6">
                    <h2 class="heading-6 text-ink">Mark paid</h2>
                    <form method="POST" action="{{ route('admin.ad-invoices.paid', $invoice) }}" class="mt-4 space-y-3">
                        @csrf
                        <select name="paid_via" class="input" aria-label="Paid by">
                            @foreach (\App\Services\AdBillingService::PAID_VIA as $key => $name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
                        </select>
                        <input name="payment_reference" maxlength="120" class="input" placeholder="Reference (optional)" aria-label="Reference">
                        <button class="btn-navy w-full">Mark paid</button>
                    </form>
                </section>
                <section class="card p-6">
                    <h2 class="heading-6 text-ink">Void</h2>
                    <form method="POST" action="{{ route('admin.ad-invoices.void', $invoice) }}" class="mt-4 space-y-3">
                        @csrf
                        <input name="reason" required minlength="5" maxlength="500" class="input" placeholder="Why, e.g. wrong rate agreed" aria-label="Reason">
                        <button class="btn-danger w-full">Void invoice</button>
                    </form>
                </section>
            </aside>
        @endif
    </div>
@endsection
