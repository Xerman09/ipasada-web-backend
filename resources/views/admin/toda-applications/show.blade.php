@extends('layouts.portal')

@php
    $a = $application;
    $suggestedCode = strtoupper(\Illuminate\Support\Str::limit(preg_replace('/[^A-Za-z0-9]+/', '-', \Illuminate\Support\Str::ascii($a->toda_name)), 16, ''));
    $suggestedCode = trim($suggestedCode, '-');
@endphp
@section('title', $a->toda_name)
@section('heading', $a->toda_name)
@section('breadcrumb')<a href="{{ route('admin.toda-applications.index', ['status' => $a->status]) }}" class="hover:underline">TODA applications</a>@endsection
@section('actions')<x-status-badge :status="$a->status" class="px-3 py-1" />@endsection

@section('content')
    @error('application')<div role="alert" class="mb-6 rounded-xl border border-brand-crimson/30 bg-red-50 dark:bg-red-400/10 p-4 body-6 text-red-800 dark:text-red-300">{{ $message }}</div>@enderror

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-ink">TODA</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Reference' => $a->reference,
                    'City or municipality' => $a->lgu_municipality,
                    'Member drivers' => $a->member_count,
                    'Accreditation no.' => $a->accreditation_number ?: '—',
                    'Accreditation valid until' => $a->accreditation_valid_until
                        ? $a->accreditation_valid_until->format('M j, Y').($a->accreditation_valid_until->isPast() ? ' (expired)' : '')
                        : 'Not given',
                    'Registered with' => $a->registration_agency ? $a->registration_agency.' · '.$a->registration_number : 'Not given',
                    'Sent' => $a->created_at->format('M j, Y g:i A'),
                    'Consent (RA 10173)' => $a->consented_at->format('M j, Y g:i A'),
                ] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
                <div class="col-span-2"><dt class="caption-4 text-muted">Area served</dt><dd class="body-5 mt-1 text-ink">{{ $a->area_served }}</dd></div>
            </dl>
        </section>

        <section class="card p-6">
            <h2 class="heading-6 text-ink">President</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach (['Name' => $a->president_name, 'Mobile' => $a->phone_number, 'Email' => $a->email ?: '—', 'Portal role on approval' => 'TODA president'] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
            </dl>
            @if ($a->isPending())
                <p class="caption-5 mt-4 rounded-lg bg-amber-50 dark:bg-amber-400/10 p-3 text-amber-900 dark:text-amber-300"><i class="ph ph-phone" aria-hidden="true"></i> Check the proof of presidency, then call {{ $a->phone_number }} to confirm the person really leads this TODA before approving.</p>
            @endif
        </section>
    </div>

    <section class="card mt-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">Papers</h2>
            <p class="caption-5 text-muted">Opening a document creates a link that expires in 5 minutes and is written to the audit trail.</p>
        </div>
        <ul class="divide-y divide-line-soft">
            @foreach (\App\Models\TodaApplication::DOCUMENTS as $key => [$column, $label, $required])
                @php $sent = (bool) $a->{$column}; @endphp
                <li class="flex flex-wrap items-center gap-3 px-6 py-3">
                    <i class="ph {{ $sent ? 'ph-file-text text-ink' : 'ph-file-dashed text-muted' }} text-2xl" aria-hidden="true"></i>
                    <div class="min-w-0 flex-1">
                        <p class="title-4 text-ink">{{ $label }}</p>
                        <p class="caption-5 {{ ! $sent && $required ? 'text-brand-crimson' : 'text-muted' }}">{{ $sent ? ($required ? 'Required' : 'Optional') : ($required ? 'Missing (sent before this was required)' : 'Not sent') }}</p>
                    </div>
                    @if ($sent)
                        <a href="{{ route('admin.toda-applications.document', [$a, $key]) }}" target="_blank" rel="noopener" class="btn-ghost"><i class="ph ph-eye" aria-hidden="true"></i> View</a>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>

    @include('admin.toda-applications._ai-check')

    @if ($a->isPending())
        <div class="mt-6 grid gap-6 2xl:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]" x-data="{ rejecting: {{ $errors->has('reason') ? 'true' : 'false' }} }">
            <form method="POST" action="{{ route('admin.toda-applications.approve', $a) }}" id="approve-form"
                  x-data="polygonPicker({ points: @alpine(old('boundary') ? (json_decode(old('boundary'), true) ?: []) : $a->boundary_points) })"
                  class="contents">
                @csrf
                <section class="card space-y-4 p-6">
                    <div>
                        <h2 class="heading-6 text-ink">Approve</h2>
                        <p class="caption-5 text-muted">Creates the TODA and the president’s portal account. Check the name, set its code, and adjust the area on the map if needed.</p>
                    </div>
                    <x-field name="name" label="TODA name" :value="$a->toda_name" required maxlength="150" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-field name="code" label="Code" :value="$suggestedCode" required maxlength="20" help="Letters, numbers and dashes. Must be unique." />
                        <x-field name="lgu_municipality" label="LGU municipality" :value="$a->lgu_municipality" required maxlength="100" />
                    </div>
                    <input type="hidden" name="boundary" :value="json">
                    @error('boundary')<p class="field-error">{{ $message }}</p>@enderror
                    <button type="submit" class="btn-success w-full"><i class="ph ph-seal-check" aria-hidden="true"></i> Approve and create TODA</button>

                    <div class="border-t border-line-soft pt-4">
                        <button type="button" class="btn-ghost w-full text-brand-crimson" x-show="!rejecting" @click="rejecting = true">Reject application</button>
                    </div>
                </section>

                <section class="card overflow-hidden 2xl:row-span-2">
                    <div class="flex flex-wrap items-center gap-3 p-6">
                        <div class="flex-1">
                            <h2 class="heading-6 text-ink">Area served</h2>
                            <p class="caption-5 text-muted">Drawn by the applicant. Click to add corners, or Undo and Clear to redraw.</p>
                        </div>
                        <span class="caption-4 rounded-full bg-surface-3 px-3 py-1 text-ink-3" x-text="points.length + ' points'"></span>
                        <button type="button" class="btn-ghost" @click="undo()" :disabled="!points.length"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i> Undo</button>
                        <button type="button" class="btn-ghost" @click="clear()" :disabled="!points.length">Clear</button>
                    </div>
                    <div x-ref="map" class="h-[440px] w-full bg-surface-3" role="application" aria-label="TODA area map"></div>
                </section>
            </form>

            <form x-cloak x-show="rejecting" method="POST" action="{{ route('admin.toda-applications.reject', $a) }}" class="card space-y-3 p-6">
                @csrf
                <h2 class="heading-6 text-ink">Reject</h2>
                <label for="reason" class="label">Reason the TODA will see</label>
                <textarea id="reason" name="reason" rows="3" minlength="10" maxlength="500" required class="input" placeholder="The accreditation photo is unreadable. Apply again with a clearer copy.">{{ old('reason') }}</textarea>
                @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                <div class="flex gap-2">
                    <button class="btn-danger flex-1">Reject application</button>
                    <button type="button" class="btn-ghost" @click="rejecting = false">Cancel</button>
                </div>
            </form>
        </div>
    @else
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-ink">Review</h2>
            <p class="body-5 mt-2 text-ink-3">
                {{ $a->status === 'APPROVED' ? 'Approved' : 'Rejected' }} by {{ $a->reviewer?->full_name ?? 'an administrator' }} on {{ $a->reviewed_at?->format('M j, Y g:i A') }}.
            </p>
            @if ($a->rejection_reason)<p class="body-5 mt-2 rounded-xl bg-red-50 dark:bg-red-400/10 p-4 text-red-900 dark:text-red-300">{{ $a->rejection_reason }}</p>@endif
            @if ($a->toda)<a href="{{ route('admin.todas.edit', $a->toda) }}" class="btn-primary mt-4">Open {{ $a->toda->name }}</a>@endif
        </section>
    @endif
@endsection
