@props(['kind'])
@php
    // Phase 38.4: this month's spending against the system budget.
    $budget = \App\Services\RewardBudgetService::budget($kind);
    $spent = \App\Services\RewardBudgetService::spent($kind);
    $info = \App\Services\RewardBudgetService::KINDS[$kind];
    $pct = $budget > 0 ? min(100, (int) floor($spent / $budget * 100)) : 0;
@endphp
<section class="card p-6">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 class="heading-6 text-ink">Monthly budget for {{ $info['label'] }}</h2>
        @if ($budget > 0)
            <p class="body-5 font-mono text-ink">₱{{ number_format($spent, 2) }} of ₱{{ number_format($budget) }}</p>
        @endif
    </div>
    @if ($budget > 0)
        <div class="mt-3 h-2 overflow-hidden rounded-full bg-surface-2" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Budget used">
            <div class="h-full {{ $pct >= 100 ? 'bg-red-600' : ($pct >= 80 ? 'bg-amber-500' : 'bg-emerald-600') }}" style="width: {{ $pct }}%"></div>
        </div>
        <p class="caption-5 mt-2 text-muted">
            @if ($pct >= 100)
                Used up: {{ $kind === 'DISCOUNTS' ? 'new promo claims, referral gifts and points are stopped' : 'new iPasada bonuses are stopped' }} until the 1st.
                {{ $kind === 'DISCOUNTS' ? 'Vouchers and points passengers already have still work.' : 'TODA-funded bonuses go on.' }}
            @else
                {{ $pct }}% used. New ones stop at 100%; you get an email at 80% and 100%.
            @endif
            Change it in Configuration ({{ $info['key'] }}); a town can have its own on the Towns page.
        </p>
    @else
        <p class="caption-5 mt-1 text-muted">No monthly limit. ₱{{ number_format($spent, 2) }} paid this month. Set {{ $info['key'] }} in Configuration to cap it.</p>
    @endif
</section>
