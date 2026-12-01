@extends('layouts.portal')

@php
    $c = $campaign;
    $state = $c->state();
    $mineToReview = $c->status === 'PENDING' && $c->submitted_by !== $me;
    $actionLabels = [
        'ad_campaign_created' => 'Created', 'ad_campaign_updated' => 'Changed', 'ad_campaign_submitted' => 'Sent for approval',
        'ad_campaign_withdrawn' => 'Taken back', 'ad_campaign_approved' => 'Approved', 'ad_campaign_rejected' => 'Rejected',
        'ad_campaign_paused' => 'Paused', 'ad_campaign_resumed' => 'Resumed', 'ad_campaign_ended' => 'Ended',
        'ad_report_downloaded' => 'Report downloaded',
    ];
@endphp
@section('title', $c->name)
@section('heading', $c->name)
@section('breadcrumb', 'Advertising · Ad campaigns')
@section('actions')
    <a href="{{ route('admin.ads.index') }}" class="btn-ghost"><i class="ph ph-arrow-left" aria-hidden="true"></i> All campaigns</a>
    @if ($c->isEditable())
        <a href="{{ route('admin.ads.edit', $c) }}" class="btn-ghost"><i class="ph ph-pencil-simple" aria-hidden="true"></i> Edit</a>
    @endif
@endsection

@section('content')
    <div class="grid gap-6 xl:grid-cols-[1fr_360px]">
        <div class="space-y-6">
            {{-- What to do next --}}
            <section class="card p-6">
                <div class="flex flex-wrap items-center gap-3">
                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $c->stateClass() }}">{{ $c->stateLabel() }}</span>
                    @if ($c->advertiser && ! $c->advertiser->is_active)
                        <span class="caption-3 rounded-full bg-red-50 px-2 py-0.5 text-red-800">Advertiser turned off: not showing</span>
                    @endif
                </div>

                @if ($c->review_note && in_array($c->status, ['REJECTED', 'APPROVED', 'PAUSED']))
                    <p class="body-6 mt-3 rounded-lg {{ $c->status === 'REJECTED' ? 'bg-red-50 text-red-900' : 'bg-slate-50 text-slate-700' }} p-3">
                        <span class="body-5">{{ $c->status === 'REJECTED' ? 'Why it was rejected' : 'Reviewer note' }}:</span> {{ $c->review_note }}
                        <span class="caption-5 block text-slate-500">{{ $c->reviewer?->full_name }}, {{ $c->reviewed_at?->format('M j, g:i A') }}</span>
                    </p>
                @endif

                @if (in_array($c->status, ['DRAFT', 'REJECTED']))
                    <form method="POST" action="{{ route('admin.ads.submit', $c) }}" class="mt-4 space-y-3">@csrf
                        <p class="body-6 text-slate-700">When it is ready, send it for approval. Another admin checks it against the ad policy before it shows.</p>
                        <label class="body-6 flex items-start gap-2"><input type="checkbox" name="policy_confirmed" value="1" required class="mt-1 accent-brand-amber"> This ad follows the ad policy, and the advertiser agreed to the content.</label>
                        <div class="flex flex-wrap gap-2">
                            <button class="btn-primary"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Send for approval</button>
                        </div>
                    </form>
                    @unless ($c->first_approved_at)
                        <form method="POST" action="{{ route('admin.ads.destroy', $c) }}" class="mt-3" onsubmit="return confirm('Delete this draft?')">@csrf @method('DELETE')
                            <button class="btn-ghost text-red-700"><i class="ph ph-trash" aria-hidden="true"></i> Delete draft</button>
                        </form>
                    @endunless
                @elseif ($c->status === 'PENDING')
                    <p class="body-6 mt-3 text-slate-700">Sent by {{ $c->submitter?->full_name }} {{ $c->submitted_at?->diffForHumans() }}.</p>
                    @if ($mineToReview)
                        <div class="mt-4 grid gap-4 md:grid-cols-2">
                            <form method="POST" action="{{ route('admin.ads.approve', $c) }}" class="space-y-3 rounded-xl border border-emerald-200 p-4">@csrf
                                <label class="body-6 flex items-start gap-2"><input type="checkbox" name="policy_checked" value="1" required class="mt-1 accent-brand-amber"> I checked the image, text and link against the ad policy.</label>
                                <input name="note" maxlength="500" class="input" placeholder="Note (optional)" aria-label="Approval note">
                                <button class="btn-success w-full"><i class="ph ph-check" aria-hidden="true"></i> Approve</button>
                            </form>
                            <form method="POST" action="{{ route('admin.ads.reject', $c) }}" class="space-y-3 rounded-xl border border-red-200 p-4">@csrf
                                <label for="reason" class="label">Why it is rejected</label>
                                <textarea id="reason" name="reason" rows="2" required minlength="5" maxlength="500" class="input" placeholder="The image shows a beer bottle next to a student uniform."></textarea>
                                <button class="btn-danger w-full">Reject</button>
                            </form>
                        </div>
                    @else
                        <p class="caption-5 mt-1 text-slate-500">You sent it, so another admin has to review it.</p>
                    @endif
                    <form method="POST" action="{{ route('admin.ads.withdraw', $c) }}" class="mt-3">@csrf
                        <button class="btn-ghost"><i class="ph ph-arrow-u-up-left" aria-hidden="true"></i> Take back to draft</button>
                    </form>
                @elseif (in_array($state, ['LIVE', 'SCHEDULED', 'PAUSED']))
                    <p class="body-6 mt-3 text-slate-700">Approved by {{ $c->reviewer?->full_name }} {{ $c->reviewed_at?->format('M j, g:i A') }}.</p>
                    <div class="mt-4 flex flex-wrap gap-2">
                        @if ($c->status === 'APPROVED')
                            <form method="POST" action="{{ route('admin.ads.pause', $c) }}">@csrf<button class="btn-ghost"><i class="ph ph-pause" aria-hidden="true"></i> Pause</button></form>
                        @else
                            <form method="POST" action="{{ route('admin.ads.resume', $c) }}">@csrf<button class="btn-primary"><i class="ph ph-play" aria-hidden="true"></i> Resume</button></form>
                        @endif
                        <form method="POST" action="{{ route('admin.ads.end', $c) }}" onsubmit="return confirm('End this campaign now? It cannot be restarted.')">@csrf<button class="btn-danger"><i class="ph ph-stop" aria-hidden="true"></i> End now</button></form>
                    </div>
                @else
                    <p class="body-6 mt-3 text-slate-700">{{ $c->ended_at ? 'Ended '.$c->ended_at->format('M j, Y') : 'Ended on '.$c->ends_on->format('M j, Y') }}. It is kept for reports.</p>
                @endif
            </section>

            <section class="card p-6">
                <h2 class="heading-6 text-brand-navy">Details</h2>
                <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div><dt class="caption-4 text-slate-500">Advertiser</dt><dd class="body-6 text-brand-navy">{{ $c->advertiser?->business_name }}</dd></div>
                    <div><dt class="caption-4 text-slate-500">Button</dt><dd class="body-6 break-all text-brand-navy">
                        @if ($c->ctaTarget())
                            {{ $c->ctaLabel() }}: @if ($c->cta_type === 'LINK')<a class="underline" href="{{ $c->cta_value }}" target="_blank" rel="noopener noreferrer nofollow">{{ $c->cta_value }}</a>@else{{ $c->cta_value }}@endif
                        @else
                            None
                        @endif
                    </dd></div>
                    <div><dt class="caption-4 text-slate-500">Shows in</dt><dd class="body-6 text-brand-navy">{{ implode(' · ', $c->placementLabels()) }}</dd></div>
                    <div><dt class="caption-4 text-slate-500">Who sees it</dt><dd class="body-6 text-brand-navy">{{ $c->audienceLabel() }}</dd></div>
                    <div><dt class="caption-4 text-slate-500">Dates</dt><dd class="body-6 text-brand-navy">{{ $c->starts_on->format('M j, Y') }} to {{ $c->ends_on->format('M j, Y') }}</dd></div>
                    <div><dt class="caption-4 text-slate-500">Hours</dt><dd class="body-6 text-brand-navy">{{ $c->hoursLabel() }}</dd></div>
                    <div><dt class="caption-4 text-slate-500">Per passenger</dt><dd class="body-6 text-brand-navy">Up to {{ $c->daily_cap }} {{ $c->daily_cap === 1 ? 'time' : 'times' }} a day</dd></div>
                    <div><dt class="caption-4 text-slate-500">Priority</dt><dd class="body-6 text-brand-navy">{{ \App\Models\AdCampaign::PRIORITIES[$c->priority] ?? $c->priority }}</dd></div>
                </dl>
            </section>

            <section class="card p-6">
                <div class="mb-4 flex flex-wrap items-center gap-2">
                    <div class="flex-1">
                        <h2 class="heading-6 text-brand-navy">Results</h2>
                        <p class="caption-5 text-slate-500">Updated every hour{{ $lastRollup ? ', last '.$lastRollup->diffForHumans() : '' }}. Counts only: no passenger is named.</p>
                    </div>
                    <form method="POST" action="{{ route('admin.ads.refresh') }}">@csrf<button class="btn-ghost"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i> Update now</button></form>
                    <a href="{{ route('admin.ads.report', $c) }}" target="_blank" class="btn-ghost"><i class="ph ph-printer" aria-hidden="true"></i> Report</a>
                    <a href="{{ route('admin.ads.csv', $c) }}" class="btn-ghost"><i class="ph ph-download-simple" aria-hidden="true"></i> CSV</a>
                </div>
                @include('admin.ads._stats', ['stats' => $stats, 'campaign' => $c])
            </section>

            <section class="card overflow-hidden">
                <div class="p-6"><h2 class="heading-6 text-brand-navy">History</h2></div>
                <ul class="divide-y divide-slate-100 border-t border-slate-100">
                    @forelse ($history as $h)
                        <li class="flex flex-wrap gap-x-3 px-6 py-3">
                            <span class="body-5 text-brand-navy">{{ $actionLabels[$h->action] ?? $h->action }}</span>
                            <span class="caption-5 text-slate-500">{{ $h->user?->full_name ?? 'System' }} · {{ $h->created_at->format('M j, Y g:i A') }}</span>
                            @php $nv = $h->new_values ?? []; @endphp
                            @if ($h->action === 'ad_campaign_updated')
                                <span class="caption-5 w-full text-slate-500">{{ implode(', ', array_keys(array_diff_key($nv, ['sent_back_for_approval' => 1]))) }}{{ ($nv['sent_back_for_approval'] ?? false) ? ' · back to draft' : '' }}</span>
                            @elseif (! empty($nv['reason']) || ! empty($nv['note']))
                                <span class="caption-5 w-full text-slate-500">“{{ $nv['reason'] ?? $nv['note'] }}”</span>
                            @endif
                        </li>
                    @empty
                        <li class="px-6 py-3 caption-5 text-slate-500">Nothing yet.</li>
                    @endforelse
                </ul>
            </section>
        </div>

        <aside class="h-fit space-y-4">
            <section class="card p-6">
                <h2 class="heading-6 text-brand-navy">Preview</h2>
                <p class="caption-5 mb-4 text-slate-500">About how it looks in the passenger app.</p>
                <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div class="relative aspect-[2/1] bg-slate-100">
                        @if ($c->imageUrl())<img src="{{ $c->imageUrl() }}" alt="" class="h-full w-full object-cover">@else<span class="flex h-full items-center justify-center caption-5 text-slate-400">No image yet</span>@endif
                        <span class="caption-3 absolute left-2 top-2 rounded-full bg-white/90 px-2 py-0.5 text-slate-700">Sponsored</span>
                    </div>
                    <div class="p-3">
                        <p class="caption-5 text-slate-500">{{ $c->advertiser?->business_name }}</p>
                        <p class="body-4 text-brand-navy">{{ $c->title }}</p>
                        @if ($c->body)<p class="body-6 text-slate-600">{{ $c->body }}</p>@endif
                        @if ($c->ctaLabel())<span class="button-sm mt-2 inline-flex rounded-lg bg-brand-amber px-3 py-1.5 text-brand-navy">{{ $c->ctaLabel() }}</span>@endif
                    </div>
                </div>
            </section>
            @include('admin.ads._policy')
        </aside>
    </div>
@endsection
