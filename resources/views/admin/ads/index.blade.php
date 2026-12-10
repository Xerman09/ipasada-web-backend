@extends('layouts.portal')

@php $tabs = \App\Http\Controllers\Web\Admin\AdCampaignController::TABS; @endphp
@section('title', 'Ad campaigns')
@section('heading', 'Ad campaigns')
@section('breadcrumb', 'Advertising')
@section('actions')
    <a href="{{ route('admin.ads.advertisers.index') }}" class="btn-ghost"><i class="ph ph-storefront" aria-hidden="true"></i> Advertisers</a>
    @if (\App\Support\StaffAccess::allows(auth()->user(), 'admin.ad-invoices.index'))
        <a href="{{ route('admin.ad-invoices.index') }}" class="btn-ghost"><i class="ph ph-receipt" aria-hidden="true"></i> Invoices</a>
    @endif
    <a href="{{ route('admin.ads.create', array_filter(['advertiser' => $advertiser])) }}" class="btn-primary"><i class="ph ph-plus" aria-hidden="true"></i> New campaign</a>
@endsection

@section('content')
    @if ($mine)
        <a href="{{ route('admin.ads.index', ['tab' => 'PENDING']) }}" class="mb-4 flex items-center gap-3 rounded-xl border border-amber-200 dark:border-amber-400/30 bg-amber-50 dark:bg-amber-400/10 p-4 text-amber-900 dark:text-amber-300">
            <i class="ph-fill ph-hourglass-medium text-xl" aria-hidden="true"></i>
            <span class="body-6 flex-1">{{ $mine }} {{ $mine === 1 ? 'ad is' : 'ads are' }} waiting for your approval.</span>
            <i class="ph ph-caret-right" aria-hidden="true"></i>
        </a>
    @endif

    <nav class="mb-4 flex gap-2 overflow-x-auto pb-1" aria-label="Filter by status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.ads.index', array_filter(['tab' => $key, 'advertiser' => $advertiser])) }}" @if ($tab === $key) aria-current="page" @endif
               class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $tab === $key ? 'chip-on' : 'border border-line bg-surface text-ink-2 hover:bg-surface-3' }}">
                {{ $label }}<span class="caption-3 font-mono {{ $tab === $key ? 'text-brand-amber' : 'text-muted' }}">{{ $counts[$key] ?? 0 }}</span>
            </a>
        @endforeach
    </nav>

    @if ($advertisers->isNotEmpty())
        <form method="GET" class="mb-6 flex max-w-md items-center gap-2">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <label for="advertiser" class="sr-only">Advertiser</label>
            <select id="advertiser" name="advertiser" class="input" data-autosubmit>
                <option value="">All advertisers</option>
                @foreach ($advertisers as $a)<option value="{{ $a->id }}" @selected($advertiser === $a->id)>{{ $a->business_name }}</option>@endforeach
            </select>
        </form>
    @endif

    <section class="card overflow-hidden">
        @if ($campaigns->isEmpty())
            <x-empty-state icon="ph-image-square" title="No campaigns here"
                           :body="$advertisers->isEmpty() ? 'Add an advertiser first, then make its first ad campaign.' : 'Campaigns in this status show up here.'" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">Campaign</th><th class="table-head">Advertiser</th><th class="table-head">Shows in</th><th class="table-head">Dates</th><th class="table-head">Status</th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($campaigns as $c)
                            <tr>
                                <td class="table-cell">
                                    <a href="{{ route('admin.ads.show', $c) }}" class="flex items-center gap-3">
                                        @if ($c->imageUrl())
                                            <img src="{{ $c->imageUrl() }}" alt="" class="h-10 w-20 shrink-0 rounded-md bg-surface-3 object-cover">
                                        @else
                                            <span class="flex h-10 w-20 shrink-0 items-center justify-center rounded-md tone-slate"><i class="ph ph-image" aria-hidden="true"></i></span>
                                        @endif
                                        <span><span class="body-5 block text-ink underline-offset-2 hover:underline">{{ $c->name }}</span><span class="caption-5 text-muted">{{ $c->title }}</span></span>
                                    </a>
                                </td>
                                <td class="table-cell body-6">{{ $c->advertiser?->business_name }}@if ($c->advertiser && ! $c->advertiser->is_active)<span class="caption-5 block text-red-700 dark:text-red-300">Advertiser turned off</span>@endif</td>
                                <td class="table-cell caption-5 text-ink-3">{{ implode(' · ', array_map(fn ($p) => \Illuminate\Support\Str::before($p, ','), $c->placementLabels())) }}<span class="block text-muted">{{ $c->audienceLabel() }}</span></td>
                                <td class="table-cell caption-5 whitespace-nowrap text-ink-3">{{ $c->starts_on->format('M j') }} to {{ $c->ends_on->format('M j, Y') }}</td>
                                <td class="table-cell">
                                    <span class="caption-3 rounded-full px-2 py-0.5 whitespace-nowrap {{ $c->stateClass() }}">{{ $c->stateLabel() }}</span>
                                    @if ($c->status === 'PENDING')<span class="caption-5 block text-muted">by {{ $c->submitter?->full_name }} {{ $c->submitted_at?->diffForHumans() }}</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $campaigns->links() }}</div>
        @endif
    </section>
@endsection
