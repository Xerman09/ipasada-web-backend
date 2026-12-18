@extends('layouts.portal')

@section('title', 'Promos and rewards')
@section('heading', 'Promos and rewards')
@section('breadcrumb', 'Money')

@section('content')
    <div class="space-y-6">
        <x-budget-bar kind="DISCOUNTS" />
        <div class="grid gap-4 sm:grid-cols-3">
            @foreach ([
                ['Discounts paid this month', '₱'.number_format($stats['discounts'], 2), 'ph-hand-coins', $stats['rides'].' '.Str::plural('ride', $stats['rides']).'; iPasada pays each one into the driver’s wallet'],
                ['Points earned this month', number_format($stats['points']), 'ph-star', 'Worth ₱'.number_format($settings['REWARD_POINTS_PER_BLOCK'] ? intdiv($stats['points'], $settings['REWARD_POINTS_PER_BLOCK']) * $settings['REWARD_BLOCK_PESOS'] : 0).' if all are used'],
                ['Friends who joined this month', number_format($stats['referrals']), 'ph-users-three', '₱'.number_format($stats['open_vouchers']).' in unused ₱-off vouchers'],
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

        <section class="card overflow-hidden" aria-labelledby="promos-heading">
            <div class="px-6 py-4">
                <h2 id="promos-heading" class="heading-6 text-ink">Promo codes</h2>
                <p class="caption-5 text-muted">Passengers add a code in Rewards and use it on one ride before it expires. Stopping a code keeps vouchers already added.</p>
            </div>
            @if ($promos->isEmpty())
                <x-empty-state icon="ph-ticket" title="No promo codes yet" body="Make one on the right, for example FIESTA20 for ₱20 off during the town fiesta." />
            @else
                <ul class="divide-y divide-line-soft">
                    @foreach ($promos as $p)
                        @php $live = $p->isClaimable(); @endphp
                        <li class="flex flex-wrap items-start gap-4 px-6 py-4 {{ $live ? '' : 'opacity-60' }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="title-4 font-mono text-ink">{{ $p->code }}</p>
                                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $live ? 'tone-emerald' : 'tone-slate' }}">{{ $live ? 'Live' : (! $p->is_active ? 'Stopped' : ($p->starts_at->isFuture() ? 'Scheduled' : 'Ended')) }}</span>
                                    @if ($p->new_riders_only)<span class="caption-3 rounded-full bg-sky-100 dark:bg-sky-400/15 px-2 py-0.5 text-sky-800 dark:text-sky-300">First ride</span>@endif
                                </div>
                                <p class="body-6 mt-1 text-ink-3">{{ $p->description }} · {{ $p->describeOff() }}</p>
                                <p class="caption-5 mt-1 text-muted">
                                    {{ $p->toda ? $p->toda->code.' rides only' : 'Any TODA' }}
                                    · added {{ number_format($p->uses_count) }}{{ $p->max_uses ? ' of '.number_format($p->max_uses) : '' }} times, used on {{ number_format($p->used_count) }} {{ Str::plural('ride', $p->used_count) }}
                                    · good for {{ $p->valid_days }} days after adding
                                    · {{ $p->starts_at->timezone('Asia/Manila')->format('M j') }}{{ $p->ends_at ? ' to '.$p->ends_at->timezone('Asia/Manila')->format('M j, g:i A') : ', no end date' }}
                                </p>
                            </div>
                            <form method="POST" action="{{ route('admin.promos.toggle', $p->id) }}">
                                @csrf
                                <button class="btn-ghost">{{ $p->is_active ? 'Stop' : 'Resume' }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
                <div class="p-4">{{ $promos->links() }}</div>
            @endif
        </section>

        <section class="card p-6" aria-labelledby="rules-heading">
            <h2 id="rules-heading" class="heading-6 text-ink">Points and referrals</h2>
            <ul class="body-6 mt-2 list-disc space-y-1 pl-5 text-ink-3">
                <li>Each completed ride booked in the app earns <strong>{{ $settings['REWARD_POINTS_PER_RIDE'] }} points</strong>. Every {{ $settings['REWARD_POINTS_PER_BLOCK'] }} points take <strong>₱{{ $settings['REWARD_BLOCK_PESOS'] }}</strong> off a fare.</li>
                <li>A new passenger who enters a friend’s code (in their first {{ \App\Services\RewardService::REFERRAL_ENTRY_DAYS }} days) gets <strong>₱{{ $settings['REFERRAL_REWARD_PESOS'] }} off</strong> after their first ride, and so does the friend, up to {{ $settings['REFERRAL_MONTHLY_CAP'] }} friends a month.</li>
                <li>{{ $settings['REWARD_POINTS_EXPIRY_MONTHS'] > 0 ? 'Points expire '.$settings['REWARD_POINTS_EXPIRY_MONTHS'].' months after they are earned, oldest first; passengers get a reminder '.\App\Services\RewardService::EXPIRY_REMINDER_DAYS.' days before.' : 'Points never expire.' }}</li>
                <li>One reward per ride. A cancelled or missed ride gives the points or voucher back.</li>
            </ul>
            @if (\App\Support\StaffAccess::allows(auth()->user(), 'admin.config.index'))
                <a href="{{ route('admin.config.index') }}" class="btn-ghost mt-3 inline-flex">Change these in Configuration</a>
            @endif
        </section>
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ route('admin.promos.store') }}" class="card space-y-4 p-6" x-data="{ type: @alpine(old('type', 'AMOUNT')) }">
        @csrf
        <h2 class="heading-6 text-ink">New promo code</h2>
        <x-field name="code" label="Code" maxlength="20" required placeholder="FIESTA20" class="font-mono" help="Letters and numbers. Passengers type this." />
        <x-field name="description" label="What passengers see" maxlength="120" required placeholder="Fiesta treat: ₱20 off" />
        <fieldset>
            <legend class="label">Discount</legend>
            <div class="grid grid-cols-2 gap-1">
                @foreach (['AMOUNT' => 'Pesos off', 'PERCENT' => 'Percent off'] as $k => $l)
                    <label class="button-sm flex cursor-pointer items-center justify-center rounded-lg border px-2 py-2" :class="type === @alpine($k) ? 'border-transparent chip-on' : 'border-line text-ink-2'">
                        <input type="radio" name="type" value="{{ $k }}" x-model="type" class="sr-only">{{ $l }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        <div x-show="type === 'AMOUNT'"><x-field name="amount_off" label="Pesos off" type="number" step="0.01" min="1" max="200" placeholder="20" /></div>
        <div x-show="type === 'PERCENT'" x-cloak class="grid grid-cols-2 gap-3">
            <x-field name="percent_off" label="Percent" type="number" min="1" max="100" placeholder="15" />
            <x-field name="max_off" label="Up to (₱)" type="number" step="0.01" min="1" max="200" placeholder="30" />
        </div>
        <x-field name="min_fare" label="Minimum fare (₱, optional)" type="number" step="0.01" min="0" />
        <div>
            <label for="toda_id" class="label">Only one TODA (optional)</label>
            <select id="toda_id" name="toda_id" class="input">
                <option value="">Any TODA</option>
                @foreach ($todas as $t)<option value="{{ $t->id }}" @selected(old('toda_id') === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
            </select>
        </div>
        <div class="grid grid-cols-2 gap-3">
            <x-field name="max_uses" label="How many people (optional)" type="number" min="1" placeholder="500" />
            <x-field name="valid_days" label="Days to use it" type="number" min="1" max="365" value="30" required />
        </div>
        <label class="flex items-start gap-2"><input type="checkbox" name="new_riders_only" value="1" class="mt-1" @checked(old('new_riders_only'))><span class="body-6 text-ink-2">First ride only (passengers who never finished a ride)</span></label>
        <x-field name="starts_at" label="Starts (optional, Philippine time)" type="datetime-local" help="Leave empty to start now." />
        <x-field name="ends_at" label="Last day to add it (optional)" type="datetime-local" />
        <p class="caption-5 text-muted">iPasada pays every discount to the driver’s wallet when the ride is done.</p>
        <button class="btn-primary w-full"><i class="ph ph-ticket" aria-hidden="true"></i> Create code</button>
    </form>
@endsection
