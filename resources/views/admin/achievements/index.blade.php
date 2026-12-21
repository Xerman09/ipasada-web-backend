@extends('layouts.portal')

@section('title', 'Badges')
@section('heading', 'Badges')
@section('breadcrumb', 'Money')

@section('content')
    <div class="space-y-6">
        @unless ($enabled)
            <div class="card flex items-start gap-3 p-6">
                <i class="ph-bold ph-info text-xl text-muted" aria-hidden="true"></i>
                <div>
                    <p class="title-4 text-ink">Badges are off</p>
                    <p class="body-6 mt-1 text-ink-3">The apps do not show them yet. Check the list below, then set ACHIEVEMENTS_ENABLED to 1 in Configuration. People who already reached a badge by that day get it without the reward.</p>
                </div>
            </div>
        @endunless

        <div class="grid gap-4 sm:grid-cols-3">
            @foreach ([
                ['Wallet credit paid to drivers', '₱'.number_format($totals['wallet']), 'ph-wallet', 'Counts toward the monthly driver bonus budget'],
                ['Vouchers given to passengers', '₱'.number_format($totals['vouchers']), 'ph-ticket', 'Costs iPasada only when used on a ride'],
                ['Points given to passengers', number_format($totals['points']), 'ph-star', 'Worth ₱'.number_format($pointsWorth($totals['points']), 2).' if all are used'],
            ] as [$label, $value, $icon, $hint])
                <div class="card flex items-start gap-4 p-6">
                    <span class="flex size-12 shrink-0 items-center justify-center rounded-xl tone-amber"><i class="ph-bold {{ $icon }} text-2xl" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <p class="caption-4 text-muted">{{ $label }}</p>
                        <p class="heading-4 font-mono text-ink">{{ $value }}</p>
                        <p class="caption-5 mt-1 text-muted">{{ $hint }}</p>
                    </div>
                </div>
            @endforeach
        </div>

        @foreach (['PASSENGER' => 'Passenger badges', 'DRIVER' => 'Driver badges'] as $audience => $title)
            <section class="card overflow-hidden" aria-labelledby="badges-{{ $audience }}">
                <h2 id="badges-{{ $audience }}" class="heading-6 px-6 py-4 text-ink">{{ $title }}</h2>
                @if (! $badges->has($audience))
                    <x-empty-state icon="ph-medal" title="No badges yet" body="Add one on the right." />
                @else
                    <ul class="divide-y divide-line-soft">
                        @foreach ($badges[$audience] as $b)
                            @php
                                $g = $given->get($b->id);
                                $people = (int) ($g->people ?? 0);
                                $paid = (int) ($g->paid ?? 0);
                                $notes = array_filter([
                                    'earned by '.number_format($people).' '.Str::plural('person', $people).(($g->past ?? 0) > 0 ? ' ('.number_format($g->past).' for earlier rides, no reward)' : ''),
                                    $paid > 0 ? 'cost so far: '.($b->reward_type === 'POINTS' ? number_format($paid).' points (₱'.number_format($pointsWorth($paid), 2).')' : '₱'.number_format($paid)) : null,
                                    ($g->waiting ?? 0) > 0 ? number_format($g->waiting).' '.Str::plural('reward', (int) $g->waiting).' waiting for next month’s budget' : null,
                                ]);
                            @endphp
                            <li class="flex flex-wrap items-start gap-4 px-6 py-4 {{ $b->is_active ? '' : 'opacity-60' }}">
                                <span class="flex size-10 shrink-0 items-center justify-center rounded-xl tone-amber"><i class="ph-bold {{ \App\Models\Achievement::ICONS[$b->icon] ?? 'ph-star' }} text-xl" aria-hidden="true"></i></span>
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="title-4 text-ink">{{ $b->name }}</p>
                                        @unless ($b->is_active)<span class="caption-3 rounded-full px-2 py-0.5 tone-slate">Off</span>@endunless
                                        @if ($b->town)<span class="caption-3 rounded-full px-2 py-0.5 tone-slate">{{ $b->town }} only</span>@endif
                                    </div>
                                    <p class="body-6 mt-1 text-ink-3">{{ $b->describe() }} Reward: {{ \App\Models\Achievement::rewardText($b->reward_type, $b->reward_amount) ?? 'badge only' }}.</p>
                                    <p class="caption-5 mt-1 text-muted">{{ ucfirst(implode(' · ', $notes)) }}</p>
                                </div>
                                <div class="flex gap-2">
                                    <a href="{{ route('admin.achievements.index', ['edit' => $b->id]) }}" class="btn-ghost">Edit</a>
                                    <form method="POST" action="{{ route('admin.achievements.toggle', $b->id) }}">
                                        @csrf
                                        <button class="btn-ghost">{{ $b->is_active ? 'Switch off' : 'Switch on' }}</button>
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ $editing ? route('admin.achievements.update', $editing->id) : route('admin.achievements.store') }}" class="card space-y-4 p-6"
          x-data="{ audience: @alpine($editing->audience ?? old('audience', 'PASSENGER')), pick: { criterion: @alpine(old('criterion', $editing->criterion ?? 'RIDES')), reward: @alpine(old('reward_type', $editing->reward_type ?? 'NONE')) } }">
        @csrf
        @if ($editing) @method('PUT') @endif
        <h2 class="heading-6 text-ink">{{ $editing ? 'Edit “'.$editing->name.'”' : 'New badge' }}</h2>
        @unless ($editing)
            <div>
                <label for="audience" class="label">Who can earn it</label>
                <select id="audience" name="audience" class="input" x-model="audience" x-on:change="pick = { criterion: 'RIDES', reward: 'NONE' }">
                    <option value="PASSENGER">Passengers</option>
                    <option value="DRIVER">Drivers</option>
                </select>
            </div>
        @endunless
        <x-field name="name" label="Name" maxlength="60" required :value="$editing?->name" placeholder="Suki" />
        <div>
            <label for="icon" class="label">Icon</label>
            <select id="icon" name="icon" class="input">
                @foreach (\App\Models\Achievement::ICONS as $key => $ph)<option value="{{ $key }}" @selected(old('icon', $editing->icon ?? 'star') === $key)>{{ ucfirst($key) }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="criterion" class="label">What they must do</label>
            <select id="criterion" name="criterion" class="input" x-model="pick.criterion">
                @foreach (\App\Models\Achievement::CRITERIA as $key => [$label, $who])
                    <option value="{{ $key }}" :disabled="! @alpine($who).includes(audience)" :hidden="! @alpine($who).includes(audience)">{{ $label }}</option>
                @endforeach
            </select>
            @error('criterion')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <x-field name="target" label="Goal (how many)" type="number" min="1" required :value="$editing?->target" placeholder="10" />
        <div x-show="pick.criterion === 'RATING'" x-cloak><x-field name="min_rating" label="Least average rating" type="number" step="0.01" min="1" max="5" :value="$editing?->min_rating" placeholder="4.8" /></div>
        <div>
            <label for="reward_type" class="label">Reward</label>
            <select id="reward_type" name="reward_type" class="input" x-model="pick.reward">
                @foreach (\App\Models\Achievement::REWARDS as $key => [$label, $who])
                    <option value="{{ $key }}" :disabled="! @alpine($who).includes(audience)" :hidden="! @alpine($who).includes(audience)">{{ $label }}</option>
                @endforeach
            </select>
            @error('reward_type')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div x-show="pick.reward !== 'NONE'" x-cloak><x-field name="reward_amount" label="How much" type="number" min="0" max="1000" :value="$editing?->reward_amount ?: null" help="Points up to 1,000, a voucher up to ₱200, wallet credit up to ₱1,000." /></div>
        <div>
            <label for="town" class="label">Only one town (optional)</label>
            <select id="town" name="town" class="input">
                <option value="">All towns</option>
                @foreach ($towns as $t)<option value="{{ $t }}" @selected(old('town', $editing?->town) === $t)>{{ $t }}</option>@endforeach
            </select>
        </div>
        <p class="caption-5 text-muted">Earlier rides count toward the goal. Someone who already reached it when you add the badge or change its goal gets it without the reward.</p>
        <button class="btn-primary w-full"><i class="ph ph-medal" aria-hidden="true"></i> {{ $editing ? 'Save badge' : 'Add badge' }}</button>
        @if ($editing)<a href="{{ route('admin.achievements.index') }}" class="btn-ghost w-full justify-center">Cancel</a>@endif
    </form>
@endsection
