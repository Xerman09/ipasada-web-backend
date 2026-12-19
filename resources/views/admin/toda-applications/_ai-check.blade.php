{{-- AI document check: findings that help the reviewer. It never approves or rejects. --}}
@php
    $f = $a->ai_findings ?? [];
    $riskStyle = ['LOW' => 'tone-emerald', 'MEDIUM' => 'tone-amber', 'HIGH' => 'tone-red'];
    $riskLabel = ['LOW' => 'Low risk', 'MEDIUM' => 'Check these', 'HIGH' => 'High risk'];
    $docLabels = collect(\App\Models\TodaApplication::DOCUMENTS)->map(fn ($d) => $d[1]);
@endphp
<section class="card mt-6 overflow-hidden" aria-labelledby="ai-check">
    <div class="flex flex-wrap items-center gap-3 p-6">
        <span class="flex size-10 items-center justify-center rounded-xl bg-sky-50 dark:bg-sky-400/10 text-brand-sky"><i class="ph ph-sparkle text-xl" aria-hidden="true"></i></span>
        <div class="min-w-0 flex-1">
            <h2 id="ai-check" class="heading-6 text-ink">AI document check</h2>
            <p class="caption-5 text-muted">Looks for signs of editing and for details that don’t match the form. It can’t prove a paper is real, so always check the papers yourself.</p>
        </div>
        @if ($a->ai_check_status === 'DONE' && $a->ai_risk)
            <span class="caption-3 rounded-full px-3 py-1 {{ $riskStyle[$a->ai_risk] }}">{{ $riskLabel[$a->ai_risk] }}</span>
        @endif
        {{-- A finished check is not repeated: the papers can't change, so it would only cost money. --}}
        @if ($a->isPending() && $a->ai_check_status !== 'DONE' && \App\Services\TodaDocumentCheckService::enabled())
            <form method="POST" action="{{ route('admin.toda-applications.ai-check', $a) }}" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <button class="btn-ghost" :disabled="busy" title="Answers now at full price; the automatic check runs at half price.">
                    <i class="ph ph-arrows-clockwise" :class="busy && 'animate-spin'" aria-hidden="true"></i>
                    <span x-text="busy ? 'Checking… up to a minute' : '{{ $a->ai_check_status === 'PENDING' ? 'Run now' : 'Run AI check' }}'"></span>
                </button>
            </form>
        @endif
    </div>

    @error('ai')<p class="field-error mx-6 mb-4">{{ $message }}</p>@enderror

    <div class="border-t border-line-soft px-6 py-5">
        @switch($a->ai_check_status)
            @case('DONE')
                <p class="body-5 text-ink">{{ $f['summary'] ?? '' }}</p>
                @if (! empty($f['cross_checks']))
                    <ul class="body-6 mt-3 list-disc space-y-1 pl-5 text-ink-2">@foreach ($f['cross_checks'] as $c)<li>{{ $c }}</li>@endforeach</ul>
                @endif
                <ul class="mt-4 divide-y divide-line-soft rounded-xl border border-line-soft">
                    @foreach ($f['documents'] ?? [] as $d)
                        @php $issues = [...($d['tampering_signs'] ?? []), ...($d['mismatches'] ?? [])]; @endphp
                        <li class="p-4">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="title-4 flex-1 text-ink">{{ $docLabels[$d['key']] ?? $d['key'] }}</p>
                                <span class="caption-3 rounded-full px-2 py-0.5 {{ $riskStyle[$d['risk']] ?? 'tone-slate' }}">{{ $riskLabel[$d['risk']] ?? $d['risk'] }}</span>
                            </div>
                            <p class="caption-5 mt-0.5 text-muted">
                                Looks like: {{ $d['looks_like'] }}
                                @if (! ($d['is_expected_type'] ?? true)) · <span class="text-brand-crimson">not the paper asked for</span>@endif
                                @if (! ($d['readable'] ?? true)) · <span class="text-brand-crimson">hard to read</span>@endif
                            </p>
                            @if (! empty($d['instructions_found']))
                                <div class="mt-2 rounded-lg tone-red p-3">
                                    <p class="caption-3"><i class="ph ph-warning" aria-hidden="true"></i> This paper contains text aimed at the AI reviewer. Real government papers never do this; treat the paper as likely edited and ignore the AI’s rating for it.</p>
                                    <ul class="body-6 mt-1 list-disc space-y-0.5 pl-5">@foreach ($d['instructions_found'] as $t)<li>{{ $t }}</li>@endforeach</ul>
                                </div>
                            @endif
                            @if ($issues)
                                <ul class="body-6 mt-2 list-disc space-y-0.5 pl-5 text-ink-2">@foreach ($issues as $i)<li>{{ $i }}</li>@endforeach</ul>
                            @endif
                            @if (! empty($d['notes']))<p class="caption-5 mt-2 text-muted">{{ $d['notes'] }}</p>@endif
                        </li>
                    @endforeach
                </ul>
                @if (! empty($f['skipped']))
                    <p class="caption-5 mt-3 text-muted">Not sent to the AI: {{ implode('; ', $f['skipped']) }}.</p>
                @endif
                <p class="caption-5 mt-3 text-muted">
                    Checked {{ $a->ai_checked_at?->format('M j, Y g:i A') }} · {{ $a->ai_model }}
                    @if ($a->ai_input_tokens) · {{ number_format($a->ai_input_tokens) }} tokens in, {{ number_format($a->ai_output_tokens) }} out @endif
                    · The member list is never sent.
                </p>
                @break
            @case('PENDING')
                <p class="body-6 text-ink-3"><i class="ph ph-hourglass" aria-hidden="true"></i>
                    @if ($a->ai_batch_id)
                        Queued at half price; results usually arrive within the hour. Need it sooner? <strong>Run now</strong> answers in about a minute at full price.
                    @else
                        Waiting for the check to start. If nothing changes after a few minutes, the queue worker may be off; use <strong>Run now</strong>.
                    @endif
                </p>
                @break
            @case('FAILED')
                <p class="body-6 text-brand-crimson">The check did not finish: {{ $a->ai_error }}</p>
                @break
            @default
                <p class="body-6 text-ink-3">
                    @if ($a->ai_error)
                        {{ $a->ai_error }}
                    @elseif (\App\Services\TodaDocumentCheckService::enabled())
                        Not checked yet.
                    @else
                        The AI check is off. Set <code class="font-mono">ANTHROPIC_API_KEY</code> on the server to turn it on.
                    @endif
                </p>
        @endswitch
    </div>
</section>
