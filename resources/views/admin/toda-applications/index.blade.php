@extends('layouts.portal')

@section('title', 'TODA applications')
@section('heading', 'TODA applications')
@section('breadcrumb', 'Network')
@section('actions')
    <a href="{{ route('toda-application.create') }}" target="_blank" rel="noopener" class="btn-ghost"><i class="ph ph-arrow-square-out" aria-hidden="true"></i> Open public form</a>
@endsection

@section('content')
    <nav class="mb-4 flex flex-wrap gap-2" aria-label="Filter by status">
        @foreach (['PENDING' => 'Waiting for review', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected'] as $key => $label)
            <a href="{{ route('admin.toda-applications.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif
               class="body-6 inline-flex items-center gap-2 rounded-full px-4 py-1.5 {{ $status === $key ? 'bg-brand-navy text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50' }}">
                {{ $label }} <span class="caption-3 rounded-full px-1.5 {{ $status === $key ? 'bg-white/15' : 'bg-slate-100' }}">{{ $counts[$key] ?? 0 }}</span>
            </a>
        @endforeach
    </nav>

    <div class="card overflow-hidden">
        @if ($applications->isEmpty())
            <x-empty-state icon="ph-tray" :title="$status === 'PENDING' ? 'No applications waiting' : 'Nothing here yet'"
                           body="TODAs apply from the public form. New applications show up here for review." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[860px]">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="table-head">TODA</th><th class="table-head">LGU</th><th class="table-head">President</th>
                            <th class="table-head text-right">Members</th><th class="table-head">Sent</th><th class="table-head">AI check</th><th class="table-head">Status</th><th class="table-head text-right"><span class="sr-only">Open</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($applications as $a)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell"><p class="title-4 text-brand-navy">{{ $a->toda_name }}</p><p class="caption-5 font-mono text-slate-500">{{ $a->reference }}</p></td>
                                <td class="table-cell body-6">{{ $a->lgu_municipality }}</td>
                                <td class="table-cell"><p class="body-6">{{ $a->president_name }}</p><p class="caption-5 text-slate-500">{{ $a->phone_number }}</p></td>
                                <td class="table-cell body-6 text-right">{{ $a->member_count }}</td>
                                <td class="table-cell caption-5 text-slate-500">{{ $a->created_at->format('M j, Y g:i A') }}</td>
                                <td class="table-cell caption-4">
                                    @if ($a->ai_risk)
                                        <span class="rounded-full px-2 py-0.5 {{ ['LOW' => 'bg-emerald-100 text-emerald-800', 'MEDIUM' => 'bg-amber-100 text-amber-800', 'HIGH' => 'bg-red-100 text-red-800'][$a->ai_risk] }}">{{ ucfirst(strtolower($a->ai_risk)) }} risk</span>
                                    @else
                                        <span class="text-slate-500">{{ ['PENDING' => 'Checking…', 'FAILED' => 'Failed', 'SKIPPED' => 'Off'][$a->ai_check_status] ?? '—' }}</span>
                                    @endif
                                </td>
                                <td class="table-cell"><x-status-badge :status="$a->status" /></td>
                                <td class="table-cell text-right"><a href="{{ route('admin.toda-applications.show', $a) }}" class="btn-ghost">{{ $a->isPending() ? 'Review' : 'View' }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $applications->links() }}</div>
        @endif
    </div>
@endsection
