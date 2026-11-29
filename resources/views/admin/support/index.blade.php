@extends('layouts.portal')

@section('title', 'Support inbox')
@section('heading', 'Support inbox')
@section('breadcrumb', 'Overview')

@section('content')
    <div class="card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-brand-navy">Requests from passengers and drivers</h2>
                <p class="caption-5 text-slate-500">From Help center in the passenger and rider apps. Safety concerns are listed first, then the oldest.</p>
            </div>
            <nav class="flex gap-2" aria-label="Filter by status">
                @foreach ([null => 'Needs a reply', 'IN_PROGRESS' => 'In progress', 'RESOLVED' => 'Resolved'] as $value => $label)
                    <a href="{{ route('admin.support.index', $value ? ['status' => $value] : []) }}"
                       class="btn-ghost {{ ($status ?? null) === ($value ?: null) ? 'bg-slate-100' : '' }}">{{ $label }}</a>
                @endforeach
            </nav>
        </div>
        @if ($tickets->isEmpty())
            <x-empty-state icon="ph-tray" title="No requests here" body="New messages from passengers show up here." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Topic</th><th class="table-head">From</th><th class="table-head">Message</th><th class="table-head">Status</th><th class="table-head">Sent</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($tickets as $t)
                            <tr>
                                <td class="table-cell">
                                    @if ($t->category === 'SAFETY')<i class="ph ph-warning text-brand-crimson" aria-hidden="true"></i>@endif
                                    {{ $labels[$t->category] ?? $t->category }}
                                </td>
                                <td class="table-cell">{{ $t->user?->full_name ?? 'Deleted account' }} @if ($t->user?->role)<x-status-badge :status="$t->user->role->value" />@endif<br><span class="caption-5 text-slate-500">{{ $t->user?->phone_number }}</span></td>
                                <td class="table-cell max-w-xs">{{ Str::limit($t->message, 90) }}</td>
                                <td class="table-cell"><x-status-badge :status="$t->status" /></td>
                                <td class="table-cell caption-5 text-slate-500">{{ $t->created_at->diffForHumans() }}</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.support.show', $t) }}" class="btn-ghost">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $tickets->links() }}</div>
        @endif
    </div>
@endsection
