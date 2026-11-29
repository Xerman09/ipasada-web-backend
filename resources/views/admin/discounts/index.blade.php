@extends('layouts.portal')

@php
    $tabs = ['PENDING' => 'To check', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected'];
    $labels = \App\Models\DiscountApplication::LABELS;
@endphp
@section('title', 'Fare discount checks')
@section('heading', 'Fare discount checks')
@section('breadcrumb', 'Compliance')

@section('content')
    <nav class="mb-6 flex gap-2 overflow-x-auto pb-1" aria-label="Filter by status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.discounts.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif
               class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $status === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">
                {{ $label }}<span class="caption-3 font-mono {{ $status === $key ? 'text-brand-amber' : 'text-slate-500' }}">{{ $counts[$key] ?? 0 }}</span>
            </a>
        @endforeach
    </nav>

    <div class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Senior, PWD and student IDs</h2>
            <p class="caption-5 text-slate-500">Passengers send a photo of their ID from the app. Approving starts the 20% discount on their next booking.</p>
        </div>
        @if ($applications->isEmpty())
            <x-empty-state icon="ph-identification-badge" title="Nothing here" body="New requests from passengers show up under “To check”." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Passenger</th><th class="table-head">Discount</th><th class="table-head">ID ends in</th><th class="table-head">Valid until</th><th class="table-head">{{ $status === 'PENDING' ? 'Sent' : 'Reviewed' }}</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($applications as $a)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $a->user?->full_name ?? 'Deleted passenger' }}</span><span class="caption-5 block text-slate-500">{{ $a->user?->phone_number }}</span></td>
                                <td class="table-cell">{{ $labels[$a->discount_type] ?? $a->discount_type }}</td>
                                <td class="table-cell font-mono">…{{ $a->id_number_last4 }}</td>
                                <td class="table-cell">{{ $a->id_expires_on?->format('M j, Y') ?? 'No expiry' }}</td>
                                <td class="table-cell caption-5 text-slate-500">{{ ($status === 'PENDING' ? $a->created_at : $a->reviewed_at)?->diffForHumans() }}</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.discounts.show', $a) }}" class="btn-ghost">{{ $status === 'PENDING' ? 'Check' : 'Open' }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $applications->links() }}</div>
        @endif
    </div>
@endsection
