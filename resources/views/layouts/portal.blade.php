@php
    $user = auth()->user();
    $isAdmin = $user->hasRole('SUPER_ADMIN', 'ADMIN');
    $isLgu = $user->hasRole('LGU');
    // Phase 39.3: a dispatcher has one page.
    $dispatcherNav = [['Bookings', [['Book a ride', 'toda.bookings.index', 'toda.bookings.*', 'ph-phone-call']]]];
    $lguNav = [
        ['Town', [
            ['Town overview', 'lgu.overview', 'lgu.overview', 'ph-buildings'],
            ['Franchise registry', 'lgu.registry', 'lgu.registry*', 'ph-identification-card'],
            ['Fares and ordinance', 'lgu.fares', 'lgu.fares', 'ph-currency-circle-dollar'],
            ['SOS and complaints', 'lgu.safety', 'lgu.safety', 'ph-siren'],
            ['Road restrictions', 'lgu.restrictions', 'lgu.restrictions', 'ph-traffic-cone'],
            ['Monthly report', 'lgu.reports.monthly', 'lgu.reports.monthly*', 'ph-file-text'],
        ]],
    ];
    $nav = $user->hasRole('TODA_DISPATCHER') ? $dispatcherNav : ($isLgu ? $lguNav : ($isAdmin
        ? [
            ['Overview', [
                ['Command center', 'dashboard', 'dashboard', 'ph-gauge'],
                ['Live map', 'admin.live-map.index', 'admin.live-map.*', 'ph-map-trifold'],
                ['SOS command center', 'admin.sos.index', 'admin.sos.*', 'ph-siren'],
                ['Announcements', 'admin.announcements.index', 'admin.announcements.*', 'ph-megaphone'],
                ['Support inbox', 'admin.support.index', 'admin.support.*', 'ph-chats-circle', \App\Models\SupportTicket::where('status', '!=', 'RESOLVED')->where('owner', 'IPASADA')->count()],
                ['Lost and found', 'admin.lost-items.index', 'admin.lost-items.*', 'ph-backpack', \App\Models\LostItem::where('status', 'REPORTED')->count()],
            ]],
            ['Network', [
                ['Towns', 'admin.towns.index', 'admin.towns.*', 'ph-city'],
                ['TODAs', 'admin.todas.index', 'admin.todas.*', 'ph-users-three'],
                ['TODA applications', 'admin.toda-applications.index', 'admin.toda-applications.*', 'ph-tray', \App\Models\TodaApplication::where('status', 'PENDING')->count()],
                ['Terminals', 'admin.terminals.index', 'admin.terminals.*', 'ph-map-pin-area'],
                ['Road restrictions', 'admin.restrictions.index', 'admin.restrictions.*', 'ph-traffic-cone'],
                ['Town view (LGU)', 'lgu.overview', 'lgu.*', 'ph-buildings'],
            ]],
            ['People', [
                ['Passengers', 'admin.passengers.index', 'admin.passengers.*', 'ph-users'],
                ['Rides log', 'admin.rides.index', 'admin.rides.*', 'ph-path'],
                ['Ratings and feedback', 'admin.ratings.index', 'admin.ratings.*', 'ph-star'],
            ]],
            ['Money', [
                ['Earnings', 'admin.earnings.index', 'admin.earnings.*', 'ph-chart-line-up'],
                ['Demand and service', 'admin.reports.service', 'admin.reports.service', 'ph-chart-bar'],
                ['TODA monthly summary', 'admin.reports.monthly', 'admin.reports.monthly', 'ph-file-text'],
                ['Fare ordinances', 'admin.ordinances.index', 'admin.ordinances.*', 'ph-scales'],
                ['Fare changes', 'admin.fare-changes.index', 'admin.fare-changes.*', 'ph-currency-circle-dollar', \App\Models\FareChangeRequest::where('status', 'PENDING')->count()],
                ['Driver bonuses', 'admin.incentives.index', 'admin.incentives.*', 'ph-coins'],
                ['Promos and rewards', 'admin.promos.index', 'admin.promos.*', 'ph-ticket'],
                ['Badges', 'admin.achievements.index', 'admin.achievements.*', 'ph-medal'],
                ['Driver payouts', 'admin.payouts.index', 'admin.payouts.*', 'ph-hand-coins', \App\Models\DriverPayout::where('status', 'DRAFT')->count() + \App\Models\DriverPayoutLine::where('status', 'DISPUTED')->count()],
                ['Pitaka', 'admin.pitaka.index', 'admin.pitaka.*', 'ph-wallet'],
                ['Adjustments and refunds', 'admin.adjustments.index', 'admin.adjustments.*', 'ph-arrows-left-right', \App\Models\MoneyAdjustment::where('status', 'PENDING')->where('requested_by', '!=', $user->id)->count() + \App\Models\ErrandRefund::where('status', 'PENDING')->count()],
            ]],
            ['Compliance', [
                ['Driver approvals', 'admin.drivers.index', 'admin.drivers.*', 'ph-identification-card'],
                ['Renewals to check', 'admin.renewals.index', 'admin.renewals.*', 'ph-file-arrow-up', \App\Models\DriverDocument::where('is_renewal', true)->where('is_verified', false)->whereNull('reviewed_at')->count()],
                ['Fare discount checks', 'admin.discounts.index', 'admin.discounts.*', 'ph-percent', \App\Models\DiscountApplication::where('status', 'PENDING')->count()],
                ['Fraud flags', 'admin.fraud.index', 'admin.fraud.*', 'ph-shield-warning', \App\Models\FraudFlag::where('status', 'OPEN')->count()],
                ['Identity blacklist', 'admin.blacklist.index', 'admin.blacklist.*', 'ph-prohibit'],
                ['Privacy', 'admin.privacy.index', 'admin.privacy.*', 'ph-lock-key', \App\Models\DataRequest::where('status', 'OPEN')->count() + \App\Models\DataBreach::where('serious_harm_likely', true)->whereNull('npc_notified_at')->count()],
                ['Audit trail', 'admin.audit.index', 'admin.audit.*', 'ph-scroll'],
            ]],
            ['Advertising', [
                ['Ad campaigns', 'admin.ads.index', 'admin.ads.*', 'ph-image-square', \App\Models\AdCampaign::where('status', 'PENDING')->where('submitted_by', '!=', $user->id)->count(), ['admin.ads.advertisers.*', 'admin.ads.overview']],
                ['Ad results', 'admin.ads.overview', 'admin.ads.overview', 'ph-chart-pie-slice'],
                ['Advertisers', 'admin.ads.advertisers.index', 'admin.ads.advertisers.*', 'ph-storefront'],
            ]],
            ['System', [
                ['Seasonal looks', 'admin.seasons.index', 'admin.seasons.*', 'ph-confetti'],
                ['Portal accounts', 'admin.users.index', 'admin.users.*', 'ph-user-gear'],
                ['Configuration', 'admin.config.index', 'admin.config.*', 'ph-sliders-horizontal'],
                ['App releases', 'admin.releases.index', 'admin.releases.*', 'ph-package'],
                ['Help center', 'admin.content.faqs', 'admin.content.faqs*', 'ph-question'],
                ['Terms and privacy', 'admin.content.legal', 'admin.content.legal*', 'ph-file-text'],
                ['System health', 'admin.health.index', 'admin.health.*', 'ph-heartbeat', \App\Services\SystemHealthService::alertCount()],
            ]],
        ]
        : [
            ['My TODA', [
                ['Overview', 'dashboard', 'dashboard', 'ph-gauge'],
                ['Live queue monitor', 'toda.queue.index', 'toda.queue.*', 'ph-queue'],
                ['Book a ride', 'toda.bookings.index', 'toda.bookings.*', 'ph-phone-call'],
                ['Live map', 'toda.live-map.index', 'toda.live-map.*', 'ph-map-trifold'],
                ['On duty now', 'toda.on-duty.index', 'toda.on-duty.*', 'ph-users-four'],
                ['Driver vetting', 'toda.vetting.index', 'toda.vetting.*', 'ph-identification-badge'],
                ['Rides', 'toda.rides.index', 'toda.rides.*', 'ph-path'],
                ['Complaints', 'toda.complaints.index', 'toda.complaints.*', 'ph-chats-circle', \App\Models\SupportTicket::where('toda_id', $user->toda_id)->where('owner', 'TODA')->where('status', '!=', 'RESOLVED')->count() + \App\Models\ConductReview::where('toda_id', $user->toda_id)->where('status', 'OPEN')->count()],
                ['Announcements', 'toda.announcements.index', 'toda.announcements.*', 'ph-megaphone'],
                ['Driver ratings', 'toda.ratings.index', 'toda.ratings.*', 'ph-star'],
                ['Lost and found', 'toda.lost-items.index', 'toda.lost-items.*', 'ph-backpack', \App\Models\LostItem::where('toda_id', $user->toda_id)->where('status', 'REPORTED')->count()],
            ]],
            ['Operations', [
                ['Fare setup', 'toda.fares.index', 'toda.fares.*', 'ph-currency-circle-dollar'],
                ['Destination QR codes', 'toda.qr.index', 'toda.qr.*', 'ph-qr-code'],
                ['Driver bonuses', 'toda.incentives.index', 'toda.incentives.*', 'ph-coins', \App\Models\IncentiveAward::where('toda_id', $user->toda_id)->where('funded_by', 'TODA')->whereNull('paid_at')->count()],
                ['Driver payouts', 'toda.payouts.index', 'toda.payouts.*', 'ph-hand-coins', \App\Models\DriverPayoutLine::where('toda_id', $user->toda_id)->where('status', 'READY')->whereHas('payout', fn ($q) => $q->where('status', 'APPROVED'))->count()],
                ['Wallet cash-in', 'toda.wallet.index', 'toda.wallet.*', 'ph-wallet'],
                ['Earnings', 'toda.earnings.index', 'toda.earnings.*', 'ph-chart-line-up'],
                ['Demand and service', 'toda.reports.service', 'toda.reports.service', 'ph-chart-bar'],
                ['Monthly summary', 'toda.reports.monthly', 'toda.reports.monthly', 'ph-file-text'],
                ['Dispatchers', 'toda.dispatchers.index', 'toda.dispatchers.*', 'ph-headset'],
            ]],
        ]));
    if ($isAdmin) {
        // Staff roles (support, finance, compliance, marketing) only see their own pages.
        $nav = collect($nav)->map(fn ($g) => [$g[0], array_values(array_filter($g[1], fn ($i) => \App\Support\StaffAccess::allows($user, $i[1])))])
            ->filter(fn ($g) => $g[1])->values()->all();
    }
    $roleLabel = \App\Support\StaffAccess::label($user);
    $initials = collect(explode(' ', $user->full_name ?? 'iT'))->filter()->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('');
@endphp
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Portal') · iTrike</title>
    <meta name="description" content="iTrike TODA dispatch and compliance portal.">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <script src="{{ asset('theme-init.js') }}"></script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-canvas font-sans text-ink antialiased" x-data="{ nav: false }">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 btn-primary">Skip to content</a>

    {{-- Mobile overlay --}}
    <div x-cloak x-show="nav" x-transition.opacity.duration.300ms class="fixed inset-0 z-30 bg-brand-navy/60 lg:hidden" @click="nav = false"></div>

    {{-- Left navigation sidebar (260px, Institutional Navy) --}}
    <aside class="fixed inset-y-0 left-0 z-40 flex w-[260px] -translate-x-full flex-col bg-brand-navy text-slate-300 transition-transform dark:border-r dark:border-line duration-500 ease-brand lg:translate-x-0"
           :class="nav && 'translate-x-0'" aria-label="Main navigation">
        <div class="flex items-center gap-3 px-6 py-6">
            <span class="flex size-10 items-center justify-center rounded-xl bg-brand-amber text-brand-navy">
                <i class="ph-bold ph-moped text-2xl" aria-hidden="true"></i>
            </span>
            <div>
                <p class="title-2 text-white">iTrike</p>
                <p class="caption-5 text-slate-400">{{ $isLgu ? ($user->lgu_municipality ?? 'Town view') : ($isAdmin ? 'Command center' : ($currentToda->name ?? $user->toda?->name ?? 'TODA portal')) }}</p>
            </div>
        </div>

        <nav class="flex-1 overflow-y-auto px-3 pb-6">
            @foreach ($nav as [$group, $items])
                <p class="caption-3 px-3 pb-2 pt-6 uppercase tracking-wider text-slate-500">{{ $group }}</p>
                <ul class="space-y-1">
                    @foreach ($items as $item)
                        @php [$label, $route, $pattern, $icon] = $item; $badge = $item[4] ?? 0; @endphp
                        @php $active = request()->routeIs(...(array) $pattern) && ! request()->routeIs(...(array) ($item[5] ?? [])); @endphp
                        <li>
                            <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif
                               class="body-5 flex items-center gap-3 rounded-lg px-3 py-2 transition duration-300 ease-brand focus-visible:outline-2 focus-visible:outline-brand-amber
                                      {{ $active ? 'bg-brand-amber text-brand-navy' : 'text-slate-300 hover:bg-brand-slate hover:text-white' }}">
                                <i class="{{ $active ? 'ph-fill' : 'ph' }} {{ $icon }} text-xl" aria-hidden="true"></i>
                                {{ $label }}
                                @if ($badge)
                                    <span class="caption-3 ml-auto rounded-full px-2 {{ $active ? 'bg-brand-navy text-white' : 'bg-brand-amber text-brand-navy' }}" aria-label="{{ $badge }} waiting">{{ $badge }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endforeach
        </nav>

        <div x-data="themeSwitch" class="mx-3 flex rounded-xl bg-brand-slate/60 p-1" role="group" aria-label="Color theme">
            <template x-for="o in options" :key="o.value">
                <button type="button" @click="set(o.value)" :aria-pressed="(choice === o.value).toString()" :title="o.label + ' theme'"
                        class="caption-4 flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 transition duration-300 ease-brand focus-visible:outline-2 focus-visible:outline-brand-amber"
                        :class="choice === o.value ? 'bg-brand-navy text-white shadow-sm' : 'text-slate-400 hover:text-white'">
                    <i class="ph text-base" :class="o.icon" aria-hidden="true"></i><span x-text="o.label"></span>
                </button>
            </template>
        </div>

        <div class="m-3 flex items-center gap-3 rounded-xl bg-brand-slate p-3">
            <span class="caption-3 flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-navy text-brand-amber">{{ strtoupper($initials) }}</span>
            <div class="min-w-0 flex-1">
                <p class="title-4 truncate text-white">{{ $user->full_name }}</p>
                <p class="caption-5 text-slate-400">{{ $roleLabel }}</p>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="rounded-lg p-2 text-slate-400 transition duration-300 ease-brand hover:bg-brand-navy hover:text-white focus-visible:outline-2 focus-visible:outline-brand-amber" title="Sign out">
                    <i class="ph ph-sign-out text-xl" aria-hidden="true"></i><span class="sr-only">Sign out</span>
                </button>
            </form>
        </div>
    </aside>

    <div class="lg:pl-[260px]">
        {{-- Top bar --}}
        <header class="sticky top-0 z-20 bg-canvas/90 px-4 py-4 backdrop-blur sm:px-8">
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" class="btn-ghost lg:hidden" @click="nav = true" aria-label="Open navigation">
                    <i class="ph ph-list text-xl" aria-hidden="true"></i>
                </button>
                <div class="min-w-0 flex-1">
                    @hasSection('breadcrumb')
                        <p class="caption-4 text-muted">@yield('breadcrumb')</p>
                    @endif
                    <h1 class="heading-5 text-ink">@yield('heading', 'Overview')</h1>
                </div>
                <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">@yield('actions')</div>
            </div>
        </header>

        <div class="flex flex-col xl:flex-row">
            {{-- Main center workspace --}}
            <main id="main" class="min-w-0 flex-1 px-4 pb-12 sm:px-8">
                @include('partials.flash')
                @yield('content')
            </main>

            {{-- Right inspector panel (340px) --}}
            @hasSection('inspector')
                <aside class="px-4 pb-12 sm:px-8 xl:sticky xl:top-[88px] xl:h-[calc(100vh-88px)] xl:w-[340px] xl:shrink-0 xl:overflow-y-auto xl:pl-0 xl:pr-8" aria-label="Inspector">
                    @yield('inspector')
                </aside>
            @endif
        </div>
    </div>
    @stack('scripts')
</body>
</html>
