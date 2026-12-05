@extends('layouts.portal')

@php
    $starOptions = ['' => 'All ratings', 'LOW' => '1–2 stars (low)', '5' => '5 stars', '4' => '4 stars', '3' => '3 stars', '2' => '2 stars', '1' => '1 star', 'COMMENTS' => 'With a comment'];
    $stars = fn (int $n) => str_repeat('★', $n).'<span class="text-slate-300 dark:text-slate-600">'.str_repeat('★', 5 - $n).'</span>';
    $avg = $summary->total ? number_format((float) $summary->average, 2) : '—';
    $flagBelow = \App\Http\Controllers\Web\RatingsController::FLAG_BELOW;
    $minForFlag = \App\Http\Controllers\Web\RatingsController::MIN_FOR_FLAG;
@endphp
@section('title', 'Ratings and feedback')
@section('heading', $isAdmin ? 'Ratings and feedback' : 'Driver ratings')
@section('breadcrumb', $isAdmin ? 'People' : 'My TODA')

@section('content')
    <form method="GET" action="{{ route($route) }}" class="card mb-6 grid gap-4 p-6 md:grid-cols-3 {{ $isAdmin ? 'xl:grid-cols-5' : 'xl:grid-cols-4' }}" role="search">
        <div><label for="from" class="label">From</label><input id="from" name="from" type="date" value="{{ $filters['from'] }}" class="input"></div>
        <div><label for="to" class="label">To</label><input id="to" name="to" type="date" value="{{ $filters['to'] }}" class="input"></div>
        @if ($isAdmin)
            <div>
                <label for="toda" class="label">TODA</label>
                <select id="toda" name="toda" class="input">
                    <option value="">All TODAs</option>
                    @foreach ($todas as $t)<option value="{{ $t->id }}" @selected($filters['toda'] === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
                </select>
            </div>
        @endif
        <div>
            <label for="stars" class="label">Stars</label>
            <select id="stars" name="stars" class="input">
                @foreach ($starOptions as $k => $v)<option value="{{ $k }}" @selected(($filters['stars'] ?? '') === (string) $k)>{{ $v }}</option>@endforeach
            </select>
        </div>
        <div><label for="q" class="label">Driver</label><input id="q" name="q" value="{{ $filters['q'] }}" class="input" placeholder="Driver name" autocomplete="off"></div>
        <div class="flex gap-2 md:col-span-3 {{ $isAdmin ? 'xl:col-span-5' : 'xl:col-span-4' }}">
            <button class="btn-primary"><i class="ph ph-funnel" aria-hidden="true"></i> Show ratings</button>
            <a href="{{ route($route) }}" class="btn-ghost">Reset</a>
        </div>
    </form>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['Average rating', $avg.($summary->total ? ' ★' : ''), 'ph-star'],
            ['Ratings', number_format((int) $summary->total), 'ph-chart-bar'],
            ['Low (1–2 stars)', number_format((int) $summary->low).($summary->total ? ' · '.round($summary->low / $summary->total * 100).'%' : ''), 'ph-thumbs-down'],
            ['With a comment', number_format((int) $summary->comments), 'ph-chat-text'],
        ] as [$label, $value, $icon])
            <div class="card p-4">
                <p class="caption-4 flex items-center gap-1.5 text-muted"><i class="ph {{ $icon }}" aria-hidden="true"></i> {{ $label }}</p>
                <p class="heading-6 mt-1 text-ink">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <section class="card mb-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">Drivers, lowest average first</h2>
            <p class="caption-5 text-muted">Flagged when the average is below {{ $flagBelow }} with {{ $minForFlag }} or more ratings, or after any 1-star rating. Talk to flagged drivers and look at their rides.</p>
        </div>
        @if ($drivers->isEmpty())
            <x-empty-state icon="ph-star" title="No ratings in this period" body="Passengers can rate a ride after they are dropped off." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">Driver</th><th class="table-head">TODA · body no.</th><th class="table-head">Average</th><th class="table-head">Ratings</th><th class="table-head">Low</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($drivers as $d)
                            @php
                                $m = $bodies[$d->driver_id] ?? null;
                                $flag = ((float) $d->average < $flagBelow && $d->total >= $minForFlag) || (int) $d->worst === 1;
                            @endphp
                            <tr class="{{ $flag ? 'bg-red-50/60' : '' }}">
                                <td class="table-cell">@if (isset($profiles[$d->driver_id]))<a class="body-5 text-ink underline" href="{{ route($isAdmin ? 'admin.conduct.show' : 'toda.conduct.show', $profiles[$d->driver_id]) }}">{{ $names[$d->driver_id] ?? 'Driver' }}</a>@else<span class="body-5 text-ink">{{ $names[$d->driver_id] ?? 'Driver' }}</span>@endif</td>
                                <td class="table-cell">{{ $m ? ($m->toda?->code.' · '.$m->body_number) : '—' }}</td>
                                <td class="table-cell font-mono {{ $flag ? 'text-brand-crimson' : '' }}">{{ number_format((float) $d->average, 2) }} ★</td>
                                <td class="table-cell font-mono">{{ $d->total }}</td>
                                <td class="table-cell font-mono">{{ $d->low }}</td>
                                <td class="table-cell">@if ($flag)<span class="caption-3 rounded-full bg-red-100 dark:bg-red-400/15 px-2 py-0.5 text-red-800 dark:text-red-300">Needs attention</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="card overflow-hidden">
        <div class="p-6"><h2 class="heading-6 text-ink">Feedback, newest first</h2></div>
        @if ($feedback->isEmpty())
            <x-empty-state icon="ph-chat-text" title="Nothing matches" body="Try a wider date range or clear the filters." />
        @else
            <ul class="divide-y divide-line-soft">
                @foreach ($feedback as $r)
                    <li class="flex flex-wrap items-start gap-4 px-6 py-4">
                        <div class="min-w-[96px] text-brand-amber" aria-label="{{ $r->rating }} of 5 stars">{!! $stars((int) $r->rating) !!}</div>
                        <div class="min-w-0 flex-1">
                            <p class="body-5 text-ink">{{ $r->feedback_text ?: 'No comment.' }}</p>
                            <p class="caption-5 mt-1 text-muted">
                                Driver {{ $r->driver?->full_name ?? '—' }}
                                @if ($isAdmin) · passenger {{ $r->passenger?->full_name ?? 'deleted' }} @endif
                                @if ($isAdmin && $r->booking?->trip?->toda) · {{ $r->booking->trip->toda->code }} @endif
                                · {{ $r->created_at->format('M j, Y g:i A') }}
                            </p>
                        </div>
                        @if ($r->booking)<a href="{{ route($isAdmin ? 'admin.rides.show' : 'toda.rides.show', $r->booking) }}" class="btn-ghost">Open ride</a>@endif
                    </li>
                @endforeach
            </ul>
            <div class="p-4">{{ $feedback->links() }}</div>
        @endif
    </section>
@endsection
