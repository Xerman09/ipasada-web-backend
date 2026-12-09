@extends('layouts.portal')

@section('title', 'TODAs')
@section('heading', 'TODAs')
@section('breadcrumb', 'Network')
@section('actions')
    <a href="{{ route('admin.todas.create') }}" class="btn-primary"><i class="ph ph-plus" aria-hidden="true"></i> Add TODA</a>
@endsection

@section('content')
    @if ($areaProblems)
        <div class="card mb-6 border-l-4 border-l-amber-500 p-5" role="status">
            <h2 class="heading-6 text-ink"><i class="ph ph-warning text-amber-700 dark:text-amber-300" aria-hidden="true"></i> Check the TODA areas</h2>
            <p class="caption-5 mt-1 text-muted">A ride goes to the TODA whose area holds the pickup, so these need fixing.</p>
            <ul class="body-6 mt-3 list-disc space-y-1 pl-5 text-ink-3">
                @foreach ($areaProblems as $problem)<li>{{ $problem }}</li>@endforeach
            </ul>
        </div>
    @endif
    <div class="card overflow-hidden">
        @if ($todas->isEmpty())
            <x-empty-state icon="ph-users-three" title="No TODAs yet" body="Add the first Tricycle Operators and Drivers Association to start registering terminals and drivers.">
                <a href="{{ route('admin.todas.create') }}" class="btn-primary">Add TODA</a>
            </x-empty-state>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-surface-2">
                        <tr>
                            <th class="table-head">TODA</th><th class="table-head">Code</th><th class="table-head">LGU</th>
                            <th class="table-head">President</th><th class="table-head text-right">Terminals</th>
                            <th class="table-head text-right">Approved drivers</th><th class="table-head text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($todas as $toda)
                            <tr class="hover:bg-surface-2">
                                <td class="table-cell">
                                    <span class="body-5 text-ink">{{ $toda->name }}</span>
                                    @if ($toda->accreditation_valid_until?->isPast())
                                        <span class="caption-5 block text-brand-crimson">Accreditation expired {{ $toda->accreditation_valid_until->format('M j, Y') }}</span>
                                    @elseif ($toda->accreditation_valid_until && $toda->accreditation_valid_until->lte(now()->addDays(30)))
                                        <span class="caption-5 block text-amber-700 dark:text-amber-300">Accreditation expires {{ $toda->accreditation_valid_until->format('M j, Y') }}</span>
                                    @endif
                                </td>
                                <td class="table-cell font-mono">{{ $toda->code }}</td>
                                <td class="table-cell">{{ $toda->lgu_municipality }}</td>
                                <td class="table-cell">
                                    @if ($toda->president)
                                        {{ $toda->president->full_name }}<span class="caption-5 block text-muted">{{ $toda->president->phone_number }}</span>
                                    @else
                                        <span class="caption-4 text-amber-700 dark:text-amber-300">Not assigned</span>
                                    @endif
                                </td>
                                <td class="table-cell text-right font-mono"><a class="text-brand-sky hover:underline" href="{{ route('admin.terminals.index', ['toda' => $toda->id]) }}">{{ $toda->terminals_count }}</a></td>
                                <td class="table-cell text-right font-mono">{{ $toda->memberships_count }}</td>
                                <td class="table-cell text-right">
                                    <a href="{{ route('admin.todas.edit', $toda) }}" class="btn-ghost px-2" title="Edit {{ $toda->name }}"><i class="ph ph-pencil-simple" aria-hidden="true"></i><span class="sr-only">Edit</span></a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
