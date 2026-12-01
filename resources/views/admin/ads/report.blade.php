<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Ad report · {{ $campaign->name }} · iPasada</title>
    <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&family=Geist+Mono:wght@500;600&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/@phosphor-icons/web@2.1.1"></script>
    @vite(['resources/css/app.css'])
    <style>@media print { .no-print { display: none } body { background: #fff } .card { box-shadow: none } }</style>
</head>
<body class="bg-brand-canvas font-sans text-slate-900 antialiased">
    <main class="mx-auto max-w-4xl space-y-6 p-6 sm:p-10">
        <div class="no-print flex justify-end gap-2">
            <button type="button" onclick="window.print()" class="btn-primary"><i class="ph ph-printer" aria-hidden="true"></i> Print or save as PDF</button>
        </div>

        <header class="flex flex-wrap items-start gap-4">
            <div class="flex-1">
                <p class="caption-4 uppercase tracking-wider text-slate-500">iPasada ad report</p>
                <h1 class="heading-4 text-brand-navy">{{ $campaign->name }}</h1>
                <p class="body-6 text-slate-600">{{ $campaign->advertiser?->business_name }} · {{ $campaign->starts_on->format('M j, Y') }} to {{ $campaign->ends_on->format('M j, Y') }}</p>
            </div>
            <p class="caption-5 text-right text-slate-500">Made {{ now()->format('M j, Y g:i A') }}<br>{{ $lastRollup ? 'Numbers as of '.$lastRollup->format('M j, g:i A') : '' }}</p>
        </header>

        <section class="card flex flex-wrap gap-4 p-6">
            @if ($campaign->imageUrl())<img src="{{ $campaign->imageUrl() }}" alt="" class="h-24 w-48 rounded-lg object-cover">@endif
            <div class="min-w-0 flex-1">
                <p class="body-4 text-brand-navy">{{ $campaign->title }}</p>
                @if ($campaign->body)<p class="body-6 text-slate-600">{{ $campaign->body }}</p>@endif
                <p class="caption-5 mt-2 text-slate-500">Shown in: {{ implode(' · ', $campaign->placementLabels()) }}. Audience: {{ $campaign->audienceLabel() }}. Up to {{ $campaign->daily_cap }} times per passenger per day.</p>
            </div>
        </section>

        <section class="card p-6">
            @include('admin.ads._stats', ['stats' => $stats, 'campaign' => $campaign, 'report' => true])
        </section>

        <footer class="caption-5 text-slate-500">
            <p>A view is counted when at least half of the ad was on screen for one second. Passengers reached counts each person once. Repeated taps from the same phone within {{ \App\Services\AdAnalyticsService::TAP_REPEAT_MINUTES }} minutes, and views past the daily limit, are not counted.</p>
            <p class="mt-1">This report holds totals only. It contains no passenger names, numbers or locations (Data Privacy Act of 2012).</p>
        </footer>
    </main>
</body>
</html>
