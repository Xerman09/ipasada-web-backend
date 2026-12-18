@extends('layouts.portal')

@php
    $kindTone = ['GOAL' => 'tone-sky', 'STREAK' => 'tone-violet', 'BOOST' => 'tone-amber'];
    $dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
@endphp
@section('title', 'Driver bonuses')
@section('heading', 'Driver bonuses')
@section('breadcrumb', $isAdmin ? 'Money' : 'Operations')

@section('content')
    <div class="space-y-6">
        @if ($isAdmin)
            <x-budget-bar kind="BONUSES" />
        @endif
        @php
            $stats = [['Running now', $incentives->filter->isRunning()->count(), 'ph-lightning'], ['Earned this month', '₱'.number_format($monthTotal, 2), 'ph-coins']];
            if (! $isAdmin) {
                $stats[] = ['Cash bonuses to pay', '₱'.number_format((float) $unpaid->sum('amount'), 2), 'ph-hand-coins'];
            }
        @endphp
        <div class="grid gap-4 sm:grid-cols-3">
            @foreach ($stats as [$label, $value, $icon])
                <div class="card flex items-start gap-4 p-6">
                    <span class="flex size-12 shrink-0 items-center justify-center rounded-xl tone-amber"><i class="ph-bold {{ $icon }} text-2xl" aria-hidden="true"></i></span>
                    <div class="min-w-0"><p class="caption-4 text-muted">{{ $label }}</p><p class="heading-4 font-mono text-ink">{{ $value }}</p></div>
                </div>
            @endforeach
        </div>

        @if (! $isAdmin && $unpaid->isNotEmpty())
            <section class="card overflow-hidden" aria-labelledby="unpaid-heading">
                <div class="px-6 py-4">
                    <h2 id="unpaid-heading" class="heading-6 text-ink">To pay in cash</h2>
                    <p class="caption-5 text-muted">Your TODA’s bonuses that drivers earned. Mark each one paid when you hand over the cash.</p>
                </div>
                <ul class="divide-y divide-line-soft">
                    @foreach ($unpaid as $a)
                        <li class="flex flex-wrap items-center gap-3 px-6 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="title-4 text-ink">{{ $a->driver?->full_name }} · ₱{{ number_format((float) $a->amount, 2) }}</p>
                                <p class="caption-5 text-muted">{{ $a->incentive?->name }} · earned {{ $a->created_at->timezone('Asia/Manila')->format('M j, g:i A') }}</p>
                            </div>
                            <form method="POST" action="{{ route('toda.incentives.paid', $a->id) }}">
                                @csrf
                                <button class="btn-ghost"><i class="ph ph-check" aria-hidden="true"></i> Mark paid</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="card overflow-hidden" aria-labelledby="list-heading">
            <div class="px-6 py-4">
                <h2 id="list-heading" class="heading-6 text-ink">{{ $isAdmin ? 'Bonuses paid by iPasada' : 'Bonuses for your drivers' }}</h2>
                <p class="caption-5 text-muted">
                    {{ $isAdmin ? 'Paid into the driver’s wallet as soon as they earn it. TODA-funded bonuses are set by each TODA and are listed for reference.' : 'Bonuses you set are paid by your TODA in cash. Bonuses from iPasada go straight to your drivers’ wallets.' }}
                    Goals and streaks count passengers dropped off; boosts pay extra for each passenger dropped off while they are on.
                </p>
            </div>
            @if ($incentives->isEmpty())
                <x-empty-state icon="ph-coins" title="No bonuses yet" body="Set a goal, a streak or a boost on the right." />
            @else
                <ul class="divide-y divide-line-soft">
                    @foreach ($incentives as $i)
                        @php $mine = $isAdmin ? $i->funded_by === 'IPASADA' && (! ($limited ?? false) || $i->toda_id !== null) : ($i->funded_by === 'TODA' && $i->toda_id === auth()->user()->toda_id); @endphp
                        <li class="flex flex-wrap items-start gap-4 px-6 py-4 {{ $i->isRunning() ? '' : 'opacity-60' }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="title-4 text-ink">{{ $i->name }}</p>
                                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $kindTone[$i->kind] }}">{{ \App\Models\DriverIncentive::KINDS[$i->kind] }}</span>
                                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $i->isRunning() ? 'tone-emerald' : 'tone-slate' }}">{{ $i->isRunning() ? 'On' : (! $i->is_active ? 'Off' : ($i->starts_at->isFuture() ? 'Scheduled' : 'Ended')) }}</span>
                                </div>
                                <p class="body-6 mt-1 text-ink-3">{{ $i->describe() }}</p>
                                <p class="caption-5 mt-1 text-muted">
                                    {{ $i->toda ? $i->toda->code.' drivers' : 'All TODAs' }} · {{ $i->funded_by === 'IPASADA' ? 'paid by iPasada to the wallet' : 'paid by the TODA in cash' }}
                                    · from {{ $i->starts_at->timezone('Asia/Manila')->format('M j, g:i A') }}{{ $i->ends_at ? ' to '.$i->ends_at->timezone('Asia/Manila')->format('M j, g:i A') : '' }}
                                    · earned {{ $i->awards_count }} {{ Str::plural('time', $i->awards_count) }} (₱{{ number_format((float) $i->awards_sum_amount, 2) }})
                                </p>
                            </div>
                            @if ($mine)
                                <form method="POST" action="{{ route($routes.'.toggle', $i->id) }}">
                                    @csrf
                                    <button class="btn-ghost">{{ $i->is_active ? 'Switch off' : 'Switch on' }}</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="card overflow-hidden" aria-labelledby="awards-heading">
            <div class="px-6 py-4"><h2 id="awards-heading" class="heading-6 text-ink">Recently earned</h2></div>
            @if ($awards->isEmpty())
                <p class="body-6 px-6 pb-6 text-muted">No bonuses earned yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left">
                        <thead class="caption-4 tone-slate"><tr><th class="px-6 py-2">Driver</th><th class="px-6 py-2">Bonus</th><th class="px-6 py-2">Amount</th><th class="px-6 py-2">Paid</th><th class="px-6 py-2">When</th></tr></thead>
                        <tbody class="body-6 divide-y divide-line-soft">
                            @foreach ($awards as $a)
                                <tr>
                                    <td class="px-6 py-2">{{ $a->driver?->full_name }}</td>
                                    <td class="px-6 py-2">{{ $a->incentive?->name }}</td>
                                    <td class="px-6 py-2">₱{{ number_format((float) $a->amount, 2) }}</td>
                                    <td class="px-6 py-2">{{ $a->funded_by === 'IPASADA' ? 'Wallet' : ($a->paid_at ? 'Cash, paid' : 'Cash, not yet') }}</td>
                                    <td class="px-6 py-2 text-muted">{{ $a->created_at->timezone('Asia/Manila')->format('M j, g:i A') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ route($routes.'.store') }}" class="card space-y-4 p-6" x-data="{ kind: @alpine(old('kind', 'GOAL')) }">
        @csrf
        <h2 class="heading-6 text-ink">New bonus</h2>
        <fieldset>
            <legend class="label">Type</legend>
            <div class="grid grid-cols-3 gap-1">
                @foreach (\App\Models\DriverIncentive::KINDS as $k => $l)
                    <label class="button-sm flex cursor-pointer items-center justify-center rounded-lg border px-2 py-2"
                           :class="kind === @alpine($k) ? 'border-transparent chip-on' : 'border-line text-ink-2 hover:bg-surface-3'">
                        <input type="radio" name="kind" value="{{ $k }}" x-model="kind" class="sr-only">{{ $l }}
                    </label>
                @endforeach
            </div>
            <p class="caption-5 mt-1 text-muted" x-text="{ GOAL: 'A bonus once a driver reaches a number of passengers in a day or a week.', STREAK: 'A bonus for reaching the daily number several days in a row.', BOOST: 'Extra for each passenger during peak hours or bad weather.' }[kind]"></p>
            @error('kind')<p class="field-error">{{ $message }}</p>@enderror
        </fieldset>
        <x-field name="name" label="Name drivers see" maxlength="80" required placeholder="Rush hour boost" />
        <x-field name="amount" label="Amount (₱)" type="number" step="0.01" min="1" required help="For a boost, this is per passenger." />

        <div x-show="kind !== 'BOOST'" class="grid grid-cols-2 gap-3">
            <x-field name="target_rides" label="Passengers" type="number" min="1" max="300" placeholder="20" />
            <div x-show="kind === 'GOAL'">
                <label for="period" class="label">In a</label>
                <select id="period" name="period" class="input">
                    <option value="DAY" @selected(old('period') !== 'WEEK')>Day</option>
                    <option value="WEEK" @selected(old('period') === 'WEEK')>Week (Mon–Sun)</option>
                </select>
            </div>
            <div x-show="kind === 'STREAK'">
                <x-field name="streak_days" label="Days in a row" type="number" min="2" max="14" placeholder="5" />
            </div>
        </div>

        <div x-show="kind === 'BOOST'" x-cloak class="space-y-3">
            <div>
                <p class="label">Days (none ticked means every day)</p>
                <div class="flex flex-wrap gap-2">
                    @foreach ($dayNames as $d => $n)
                        <label class="body-6 flex items-center gap-1 text-ink-2"><input type="checkbox" name="boost_days[]" value="{{ $d }}" @checked(in_array((string) $d, old('boost_days', []), true))> {{ $n }}</label>
                    @endforeach
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <x-field name="boost_from" label="From (optional)" type="time" />
                <x-field name="boost_to" label="To" type="time" />
            </div>
            <x-field name="run_for_hours" label="Or switch on now for (hours)" type="number" min="1" max="24" help="For a rainy afternoon: it ends by itself." />
        </div>

        @if ($isAdmin)
            <div>
                <label for="toda_id" class="label">{{ ($limited ?? false) ? 'TODA' : 'Only one TODA (optional)' }}</label>
                <select id="toda_id" name="toda_id" class="input" @required($limited ?? false)>
                    @unless ($limited ?? false)<option value="">All TODAs</option>@endunless
                    @foreach ($todas as $t)<option value="{{ $t->id }}" @selected(old('toda_id') === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
                </select>
                @error('toda_id')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endif
        <x-field name="starts_at" label="Starts (optional, Philippine time)" type="datetime-local" help="Leave empty to start now." />
        <x-field name="ends_at" label="Ends (optional)" type="datetime-local" />
        <p class="caption-5 text-muted">{{ $isAdmin ? 'Paid by iPasada into the driver’s wallet.' : 'Your TODA pays this in cash. You will see each one to pay above.' }}</p>
        <button class="btn-primary w-full"><i class="ph ph-coins" aria-hidden="true"></i> Start bonus</button>
    </form>
@endsection
