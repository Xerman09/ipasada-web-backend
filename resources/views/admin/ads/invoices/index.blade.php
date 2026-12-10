@extends('layouts.portal')

@php
    $tabs = ['' => 'All', 'ISSUED' => 'Unpaid', 'OVERDUE' => 'Overdue', 'PAID' => 'Paid', 'VOID' => 'Voided'];
    $tone = ['ISSUED' => 'tone-amber', 'PAID' => 'tone-emerald', 'VOID' => 'tone-slate'];
@endphp
@section('title', 'Ad invoices')
@section('heading', 'Ad invoices')
@section('breadcrumb', 'Advertising')
@section('actions')
    <a href="{{ route('admin.ads.index') }}" class="btn-ghost"><i class="ph ph-image-square" aria-hidden="true"></i> Ad campaigns</a>
    <a href="{{ route('admin.ads.advertisers.index') }}" class="btn-ghost"><i class="ph ph-storefront" aria-hidden="true"></i> Advertisers</a>
@endsection

@section('content')
    <div class="grid gap-6 xl:grid-cols-[1fr_340px]">
        <section class="card overflow-hidden">
            <nav class="flex gap-2 overflow-x-auto p-4 pb-0" aria-label="Filter by status">
                @foreach ($tabs as $key => $label)
                    <a href="{{ route('admin.ad-invoices.index', array_filter(['status' => $key])) }}" @if (($status ?? '') === $key) aria-current="page" @endif
                       class="button-sm shrink-0 rounded-lg px-3 py-2 {{ ($status ?? '') === $key ? 'chip-on' : 'border border-line bg-surface text-ink-2 hover:bg-surface-3' }}">{{ $label }}</a>
                @endforeach
            </nav>
            @if ($invoices->isEmpty())
                <x-empty-state icon="ph-receipt" title="No invoices here" body="Invoices are made on the 1st of each month for the month before, or by hand on the right." />
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full min-w-[720px]">
                        <thead class="bg-surface-2"><tr><th class="table-head">Invoice</th><th class="table-head">Advertiser</th><th class="table-head">Month</th><th class="table-head text-right">Views · taps</th><th class="table-head text-right">Total</th><th class="table-head">Status</th></tr></thead>
                        <tbody class="divide-y divide-line-soft">
                            @foreach ($invoices as $inv)
                                <tr>
                                    <td class="table-cell"><a class="body-5 underline" href="{{ route('admin.ad-invoices.show', $inv) }}">{{ $inv->number }}</a></td>
                                    <td class="table-cell body-6">{{ $inv->advertiser?->business_name ?? 'Deleted advertiser' }}</td>
                                    <td class="table-cell body-6">{{ \Illuminate\Support\Carbon::createFromFormat('Y-m', $inv->period)->format('M Y') }}</td>
                                    <td class="table-cell body-6 text-right font-mono">{{ number_format($inv->views) }} · {{ number_format($inv->taps) }}</td>
                                    <td class="table-cell body-5 text-right font-mono">₱{{ number_format($inv->total, 2) }}</td>
                                    <td class="table-cell">
                                        <span class="caption-3 rounded-full px-2 py-0.5 {{ $inv->isOverdue() ? 'tone-crimson' : $tone[$inv->status] }}">{{ $inv->isOverdue() ? 'Overdue' : ['ISSUED' => 'Unpaid', 'PAID' => 'Paid', 'VOID' => 'Voided'][$inv->status] }}</span>
                                        @if ($inv->status === 'ISSUED')<span class="caption-5 block text-muted">due {{ $inv->due_on->format('M j') }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $invoices->links() }}</div>
            @endif
        </section>

        <aside class="space-y-6">
            <section class="card p-6">
                <h2 class="heading-6 text-ink">Unpaid</h2>
                <p class="heading-4 mt-1 font-mono text-ink">₱{{ number_format($unpaid, 2) }}</p>
                <p class="caption-5 mt-2 text-muted">Standard rates: ₱{{ number_format($perK, 2) }} per 1,000 views and ₱{{ number_format($perTap, 2) }} per tap. Taps the fraud guard blocked are free. Change them on the Configuration page, or set an advertiser’s own rate on the Advertisers page.</p>
            </section>
            <section class="card p-6">
                <h2 class="heading-6 text-ink">Make invoices</h2>
                <p class="caption-5 text-muted">One per advertiser with views or taps in the month. Advertisers already invoiced for it are skipped.</p>
                <form method="POST" action="{{ route('admin.ad-invoices.generate') }}" class="mt-4 flex gap-2">
                    @csrf
                    <input type="month" name="period" value="{{ old('period', $lastMonth) }}" max="{{ $lastMonth }}" required class="input flex-1" aria-label="Month">
                    <button class="btn-primary">Make</button>
                </form>
                @error('period')<p class="caption-5 mt-2 text-brand-crimson">{{ $message }}</p>@enderror
            </section>
        </aside>
    </div>
@endsection
