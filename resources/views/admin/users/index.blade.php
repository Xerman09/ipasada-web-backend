@extends('layouts.portal')

@section('title', 'Portal accounts')
@section('heading', 'Accounts')
@section('breadcrumb', 'System')
@section('actions')
    <a href="{{ route('admin.users.create') }}" class="btn-primary"><i class="ph ph-user-plus" aria-hidden="true"></i> Add portal account</a>
@endsection

@section('content')
    <nav class="mb-6 flex gap-2 overflow-x-auto pb-1" aria-label="Filter by role">
        @foreach ([null => 'All', ...collect($roles)->mapWithKeys(fn ($r) => [$r->value => ucwords(strtolower(str_replace('_', ' ', $r->value)))])->all()] as $key => $label)
            <a href="{{ route('admin.users.index', array_filter(['role' => $key])) }}" @if ($role == $key) aria-current="page" @endif
               class="button-sm shrink-0 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $role == $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">{{ $label ?: 'All' }}</a>
        @endforeach
    </nav>

    <div class="card overflow-hidden">
        @if ($users->isEmpty())
            <x-empty-state icon="ph-users" title="No accounts with this role" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50">
                        <tr><th class="table-head">Name</th><th class="table-head">Mobile</th><th class="table-head">Role</th><th class="table-head">TODA</th><th class="table-head">Status</th><th class="table-head"></th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($users as $u)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $u->full_name ?? 'Unnamed' }}</span><span class="caption-5 block text-slate-500">{{ $u->email }}</span></td>
                                <td class="table-cell font-mono">{{ $u->phone_number }}</td>
                                <td class="table-cell"><x-status-badge :status="$u->role->value" />@if ($u->staff_role)<span class="caption-5 block text-slate-500">{{ \App\Support\StaffAccess::ROLES[$u->staff_role] ?? '' }}</span>@endif @if ($u->hasRole('ADMIN') && $u->assignedTowns->isNotEmpty())<span class="caption-5 block text-slate-500">{{ $u->assignedTowns->pluck('name')->implode(', ') }}</span>@endif</td>
                                <td class="table-cell font-mono">{{ $u->toda?->code ?? '—' }}</td>
                                <td class="table-cell"><x-status-badge :status="$u->is_active ? 'ACTIVE' : 'INACTIVE'" /></td>
                                <td class="table-cell text-right">
                                    @if ($u->hasRole('ADMIN', 'TODA_PRESIDENT'))
                                        <a href="{{ route('admin.users.edit', $u) }}" class="btn-ghost px-2" title="Edit"><i class="ph ph-pencil-simple" aria-hidden="true"></i><span class="sr-only">Edit</span></a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $users->links() }}</div>
        @endif
    </div>
@endsection
