@extends('layouts.portal')

@section('title', 'Road restrictions')
@section('heading', 'Road restrictions')
@section('breadcrumb', 'Where tricycles may not pick up or drop off')
@section('actions')
    <a href="{{ route('admin.restrictions.create') }}" class="btn-primary"><i class="ph ph-plus" aria-hidden="true"></i> Draw a restriction</a>
@endsection

@section('content')
    <section class="card overflow-hidden">
        @if ($restrictions->isEmpty())
            <x-empty-state icon="ph-traffic-cone" title="No road restrictions" body="Draw the national highway or a closed street. The app refuses pickup and drop-off pins inside it." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Road or area</th><th class="table-head">Town</th><th class="table-head">When</th><th class="table-head">Status</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($restrictions as $r)
                            <tr>
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $r->name }}</span><span class="caption-5 block text-slate-500">{{ $r->reason }}{{ $r->ordinance_number ? ' · Ord. '.$r->ordinance_number : '' }}</span></td>
                                <td class="table-cell caption-4">{{ $r->lgu_municipality }}</td>
                                <td class="table-cell caption-4">{{ $r->starts_at?->format('M j, Y g:i A') ?? 'Now' }} to {{ $r->ends_at?->format('M j, Y g:i A') ?? 'until removed' }}</td>
                                <td class="table-cell caption-4">{!! $r->inForce() ? '<span class="font-semibold text-brand-crimson">In force</span>' : '<span class="text-slate-500">'.($r->is_active ? 'Not in force' : 'Switched off').'</span>' !!}</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.restrictions.edit', $r) }}" class="btn-ghost">Edit</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
