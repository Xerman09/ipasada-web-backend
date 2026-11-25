@extends('layouts.portal')

@section('title', 'Audit trail')
@section('heading', 'Audit trail')
@section('breadcrumb', 'Compliance')
@section('actions')
    <form method="GET" class="flex flex-wrap items-center gap-2">
        <label for="action" class="sr-only">Action</label>
        <select id="action" name="action" class="input w-52" onchange="this.form.submit()">
            <option value="">All actions</option>
            @foreach ($actions as $a)<option value="{{ $a }}" @selected(request('action') === $a)>{{ str_replace('_', ' ', $a) }}</option>@endforeach
        </select>
        <label for="model" class="sr-only">Record type</label>
        <select id="model" name="model" class="input w-44" onchange="this.form.submit()">
            <option value="">All records</option>
            @foreach ($models as $m)<option value="{{ $m }}" @selected(request('model') === $m)>{{ $m }}</option>@endforeach
        </select>
    </form>
@endsection

@section('content')
    <div class="card overflow-hidden">
        <p class="caption-5 p-6 pb-0 text-slate-500">Insert only. Entries cannot be edited or removed from the portal.</p>
        @if ($logs->isEmpty())
            <x-empty-state icon="ph-scroll" title="No matching entries" body="Try clearing the filters." />
        @else
            <ul class="mt-4 divide-y divide-slate-100">
                @foreach ($logs as $log)
                    @php
                        $old = $log->old_values ?? [];
                        $new = $log->new_values ?? [];
                        $keys = array_unique([...array_keys($old), ...array_keys($new)]);
                    @endphp
                    <li x-data="{ open: false }" class="px-6 py-4">
                        <button type="button" @click="open = !open" class="flex w-full flex-wrap items-center gap-3 text-left" :aria-expanded="open">
                            <span class="caption-3 rounded-full bg-slate-100 px-2 py-0.5 font-mono text-slate-700">{{ $log->action }}</span>
                            <span class="body-5 flex-1 text-brand-navy">
                                {{ $log->model_type ? class_basename($log->model_type) : 'System' }}
                                <span class="caption-5 font-mono text-slate-500">{{ $log->model_id ? Str::limit($log->model_id, 8, '') : '' }}</span>
                            </span>
                            <span class="caption-5 text-slate-500">{{ $log->user?->full_name ?? 'System' }} · {{ $log->created_at->format('M j, Y g:i:s A') }}</span>
                            @if ($keys)<i class="ph ph-caret-down text-slate-500 transition-transform duration-300 ease-brand" :class="open && 'rotate-180'" aria-hidden="true"></i>@endif
                        </button>
                        @if ($keys)
                            <div x-show="open" x-collapse class="mt-3 overflow-x-auto">
                                <table class="w-full min-w-[520px] rounded-lg">
                                    <thead class="bg-slate-50"><tr><th class="table-head w-48">Field</th><th class="table-head">Before</th><th class="table-head">After</th></tr></thead>
                                    <tbody class="divide-y divide-slate-100">
                                        @foreach ($keys as $k)
                                            @php
                                                $before = array_key_exists($k, $old) ? json_encode($old[$k], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
                                                $after = array_key_exists($k, $new) ? json_encode($new[$k], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
                                            @endphp
                                            <tr>
                                                <td class="table-cell font-mono caption-5">{{ $k }}</td>
                                                <td class="table-cell font-mono caption-5 break-all {{ $before !== null && $before !== $after ? 'bg-red-50 text-red-800' : 'text-slate-500' }}">{{ $before ?? '—' }}</td>
                                                <td class="table-cell font-mono caption-5 break-all {{ $after !== null && $before !== $after ? 'bg-emerald-50 text-emerald-800' : 'text-slate-500' }}">{{ $after ?? '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                <p class="caption-5 mt-2 text-slate-500">IP {{ $log->ip_address ?? 'n/a' }} · {{ Str::limit($log->user_agent, 80) }}</p>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="p-4">{{ $logs->links() }}</div>
        @endif
    </div>
@endsection
