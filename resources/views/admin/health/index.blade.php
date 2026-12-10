@extends('layouts.portal')

@php
    $dot = fn ($ok) => $ok === null ? 'bg-slate-300 dark:bg-slate-600' : ($ok ? 'bg-brand-emerald' : 'bg-brand-crimson');
    $n = fn ($v) => $v === null ? '—' : number_format($v);
@endphp
@section('title', 'System health')
@section('heading', 'System health')
@section('breadcrumb', 'System')
@section('actions')<a href="{{ route('admin.health.index') }}" class="btn-ghost"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i> Refresh</a>@endsection

@section('content')
    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="card p-5">
            <p class="caption-4 flex items-center gap-2 text-muted"><span class="size-2.5 rounded-full {{ $dot($scheduler['ok']) }}" aria-hidden="true"></span> Scheduled tasks</p>
            <p class="heading-6 mt-2 text-ink">{{ $scheduler['ok'] ? 'Running' : 'Not running' }}</p>
            <p class="caption-5 text-muted">{{ $scheduler['last_run'] ? 'Last ran '.$scheduler['last_run']->diffForHumans() : 'No run recorded yet' }}. Expiry checks, announcements, fraud scans and data cleanup depend on it.</p>
        </div>
        <div class="card p-5">
            <p class="caption-4 flex items-center gap-2 text-muted"><span class="size-2.5 rounded-full {{ $dot(($queue['stuck'] ?? 0) === 0 && $failedJobCount === 0 ? true : false) }}" aria-hidden="true"></span> Background jobs</p>
            <p class="heading-6 mt-2 text-ink">{{ $n($queue['waiting']) }} waiting · {{ $n($failedJobCount) }} failed</p>
            <p class="caption-5 text-muted">{{ $n($queue['running']) }} running, {{ $n($queue['stuck']) }} stuck, {{ $n($queue['delayed']) }} scheduled later ({{ $queue['driver'] }} queue).</p>
        </div>
        <div class="card p-5">
            <p class="caption-4 flex items-center gap-2 text-muted"><span class="size-2.5 rounded-full {{ $dot($sms['count'] === 0) }}" aria-hidden="true"></span> Text messages</p>
            <p class="heading-6 mt-2 text-ink">{{ $n($sms['count']) }} failed in {{ $days }} days</p>
            <p class="caption-5 text-muted">
                @if (! $credits['configured']) SMS is not set up (no SEMAPHORE_API_KEY); codes and SOS texts are only logged.
                @elseif ($credits['credits'] === null) Could not read the SMS credit balance.
                @else {{ number_format($credits['credits'], 0) }} SMS credits left{{ $credits['credits'] < 500 ? ' — top up soon' : '' }}.
                @endif
            </p>
        </div>
        <div class="card p-5">
            <p class="caption-4 flex items-center gap-2 text-muted"><span class="size-2.5 rounded-full {{ $dot($webhooks['count'] === 0) }}" aria-hidden="true"></span> Payment webhooks</p>
            <p class="heading-6 mt-2 text-ink">{{ $n($webhooks['count']) }} turned away in {{ $days }} days</p>
            <p class="caption-5 text-muted">Bad signatures, unknown payments or a provider that is not set up.</p>
        </div>
    </div>

    <div class="mb-6 flex flex-wrap gap-3">
        @foreach ($services as $name => $ok)
            <span class="caption-3 inline-flex items-center gap-2 rounded-full border border-line bg-surface px-3 py-1"><span class="size-2 rounded-full {{ $dot($ok) }}" aria-hidden="true"></span>{{ $name }} {{ $ok ? 'connected' : 'not reachable' }}</span>
        @endforeach
        {{-- Phase 32.5: background work that can stop while the site still answers. --}}
        @if ($worker['ok'] !== null)
            <span class="caption-3 inline-flex items-center gap-2 rounded-full border border-line bg-surface px-3 py-1"><span class="size-2 rounded-full {{ $dot($worker['ok']) }}" aria-hidden="true"></span>Queue workers {{ $worker['ok'] ? 'running' : 'stopped'.($worker['last_run'] ? ' (last job '.$worker['last_run']->diffForHumans().')' : '') }}</span>
        @endif
        @if ($reverb !== null)
            <span class="caption-3 inline-flex items-center gap-2 rounded-full border border-line bg-surface px-3 py-1"><span class="size-2 rounded-full {{ $dot($reverb) }}" aria-hidden="true"></span>Live updates (Reverb) {{ $reverb ? 'running' : 'not reachable' }}</span>
        @endif
    </div>

    @include('admin.health._dispatch')

    <div class="mb-6 grid gap-6 lg:grid-cols-2">
        <section class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-ink">Backups</h2>
                <p class="caption-5 text-muted">
                    {{ $lastBackup ? 'Last backup '.$lastBackup->diffForHumans().'.' : 'No backup yet.' }}
                    {{ $restoreCheck ? ($restoreCheck->action === 'backup_restore_checked' ? 'Restore checked '.$restoreCheck->created_at->diffForHumans().'.' : 'The last restore check found problems.') : 'Restore never checked.' }}
                    Every night at 2 AM; a restore check every Sunday.
                </p>
            </div>
            @if ($backups->isEmpty())
                <x-empty-state icon="ph-database" title="No backups yet" body="Run php artisan itrike:backup on the server." />
            @else
                <ul class="divide-y divide-line-soft">
                    @foreach ($backups as $b)
                        <li class="flex items-center gap-3 px-6 py-2.5">
                            <i class="ph {{ str_ends_with($b['path'], '.zip') ? 'ph-file-zip' : 'ph-database' }} text-lg text-muted" aria-hidden="true"></i>
                            <p class="body-6 min-w-0 flex-1 truncate text-ink">{{ str_ends_with($b['path'], '.zip') ? 'Document vault' : 'Database' }} · {{ $b['at']->format('M j, g:i A') }}</p>
                            <span class="caption-5 font-mono text-muted">{{ number_format($b['bytes'] / 1024 / 1024, 2) }} MB</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-ink">Go-live checklist</h2>
                <p class="caption-5 text-muted">The same list as <span class="font-mono">php artisan itrike:preflight</span>. Fix every red item before launch.</p>
            </div>
            <div class="divide-y divide-line-soft">
                @foreach ($checklist as $group => $items)
                    <div class="px-6 py-3">
                        <p class="caption-3 uppercase tracking-wider text-muted">{{ $group }}</p>
                        <ul class="mt-2 space-y-2">
                            @foreach ($items as $i)
                                <li class="flex items-start gap-2">
                                    <i class="ph-fill {{ ['ok' => 'ph-check-circle text-brand-emerald', 'warn' => 'ph-warning-circle text-amber-500', 'fail' => 'ph-x-circle text-brand-crimson'][$i['status']] }} mt-0.5" aria-label="{{ $i['status'] }}"></i>
                                    <p class="body-6 text-ink">{{ $i['label'] }}<span class="caption-5 block text-muted">{{ $i['detail'] }}</span></p>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </section>
    </div>

    <section class="card mb-6 overflow-hidden">
        <div class="p-6"><h2 class="heading-6 text-ink">Failed background jobs</h2>
            <p class="caption-5 text-muted">Retry sends a job back to the queue; remove it when it no longer matters.</p></div>
        @if ($failedJobs->isEmpty())
            <x-empty-state icon="ph-check-circle" title="No failed jobs" />
        @else
            <ul class="divide-y divide-line-soft">
                @foreach ($failedJobs as $j)
                    <li class="flex flex-wrap items-center gap-3 px-6 py-3">
                        <div class="min-w-0 flex-1"><p class="body-5 text-ink">{{ $j['job'] }} <span class="caption-5 text-muted">· {{ $j['queue'] }} · {{ $j['failed_at']->diffForHumans() }}</span></p>
                            <p class="caption-5 truncate font-mono text-muted" title="{{ $j['error'] }}">{{ $j['error'] }}</p></div>
                        <form method="POST" action="{{ route('admin.health.retry', $j['uuid']) }}">@csrf<button class="btn-ghost">Retry</button></form>
                        <form method="POST" action="{{ route('admin.health.forget', $j['uuid']) }}">@csrf<button class="btn-ghost text-brand-crimson">Remove</button></form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
        @foreach ([['Failed text messages', $sms, 'ph-chat-slash', fn ($v) => (($v['purpose'] ?? '') === 'code' ? 'Sign-in code' : 'Message').' to '.($v['to'] ?? '?').(isset($v['status']) ? ' · HTTP '.$v['status'] : '')],
                   ['Turned-away payment webhooks', $webhooks, 'ph-credit-card', fn ($v) => ($v['provider'] ?? '?').' · '.($v['reason'] ?? '').(isset($v['reference']) ? ' · ref '.$v['reference'] : '')]] as [$title, $data, $icon, $line])
            <section class="card overflow-hidden">
                <div class="p-6"><h2 class="heading-6 text-ink">{{ $title }}</h2></div>
                @if ($data['recent']->isEmpty())
                    <x-empty-state :icon="$icon" title="None" />
                @else
                    <ul class="divide-y divide-line-soft">
                        @foreach ($data['recent'] as $e)
                            <li class="px-6 py-3"><p class="body-6 text-ink">{{ $line($e->new_values ?? []) }}</p>
                                <p class="caption-5 text-muted">{{ $e->created_at->format('M j, g:i A') }}{{ ! empty($e->new_values['error']) ? ' · '.\Illuminate\Support\Str::limit($e->new_values['error'], 80) : '' }}</p></li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>
@endsection
