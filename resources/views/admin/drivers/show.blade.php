@extends('layouts.portal')

@php
    $user = $driver->user;
    $membership = $user->todaMemberships->sortByDesc('created_at')->first();
    $vehicle = $user->vehicles->first();
    $required = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR', 'TODA_ENDORSEMENT'];
    $byType = $documents->keyBy('document_type');
    $gates = [
        ['Basic info and SMS OTP', (bool) $user->phone_verified_at],
        ['eKYC liveness ≥ 95%', $kyc?->status === 'VERIFIED' && $kyc->liveness_score >= 95],
        ['Encrypted document vault', collect($required)->every(fn ($t) => $byType->has($t))],
        ['Vehicle and MTOP', $vehicle && $vehicle->mtop_expiration_date?->isFuture()],
        ['TODA endorsement', (bool) $membership?->endorsed_at],
        ['Admin final approval', $driver->verification_status === 'APPROVED'],
    ];
    $docLabels = [
        'LTO_LICENSE' => 'LTO professional license', 'NBI_CLEARANCE' => 'NBI clearance', 'MTOP_FRANCHISE' => 'MTOP franchise',
        'VEHICLE_OR' => 'Vehicle OR', 'VEHICLE_CR' => 'Vehicle CR', 'TODA_ENDORSEMENT' => 'TODA endorsement letter',
        'PRE_SHIFT_SELFIE' => 'Pre-shift selfie', 'DISCOUNT_ID' => 'Discount ID',
    ];
    $awaitingApproval = in_array($driver->verification_status, \App\Services\DriverApprovalService::APPROVABLE, true);
    $licenseVerified = $documents->contains(fn ($d) => $d->document_type === 'LTO_LICENSE' && $d->is_verified);
    $canApprove = $awaitingApproval && $licenseVerified;
@endphp
@section('title', $user->full_name ?? 'Driver')
@section('heading', $user->full_name ?? 'Unnamed driver')
@section('breadcrumb')<a href="{{ route('admin.drivers.index') }}" class="hover:underline">Driver approvals</a>@endsection
@section('actions')<a href="{{ route('admin.conduct.show', $driver) }}" class="btn-ghost"><i class="ph ph-gavel" aria-hidden="true"></i> Conduct record</a><x-status-badge :status="$driver->verification_status" class="px-3 py-1" />@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-ink">Driver and license</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Mobile' => $user->phone_number,
                    'Driver code' => $driver->driver_code ?? '—',
                    'License no.' => $driver->license_number ?? '—',
                    'License expiry' => $driver->license_expiration_date?->format('M j, Y') ?? '—',
                    'Rating' => number_format($driver->rating_avg, 2).' · '.$driver->total_trips.' trips',
                    'Wallet' => $user->wallet ? '₱'.number_format($user->wallet->balance, 2).($user->wallet->is_locked ? ' (locked)' : '') : 'Created on approval',
                ] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>

        <section class="card p-6">
            <h2 class="heading-6 text-ink">TODA and tricycle</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'TODA' => $membership?->toda?->name ?? '—',
                    'Body number' => $membership?->body_number ?? '—',
                    'Endorsed' => $membership?->endorsed_at?->format('M j, Y') ?? 'Not yet',
                    'Plate (for hire)' => $vehicle?->plate_number ?? '—',
                    'MTOP no.' => $vehicle?->mtop_number ?? '—',
                    'MTOP expiry' => $vehicle?->mtop_expiration_date?->format('M j, Y') ?? '—',
                ] as $k => $v)
                    <div><dt class="caption-4 text-muted">{{ $k }}</dt><dd class="body-5 mt-1 text-ink">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>
    </div>

    <section class="card mt-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">Document vault</h2>
            <p class="caption-5 text-muted">Opening a document creates a link that expires in 5 minutes and is written to the audit trail.</p>
        </div>
        <ul class="divide-y divide-line-soft">
            @foreach (array_unique([...$required, ...$documents->pluck('document_type')->all()]) as $type)
                @php $doc = $byType->get($type); @endphp
                <li class="flex flex-wrap items-center gap-3 px-6 py-3">
                    <i class="ph {{ $doc ? 'ph-file-image text-ink' : 'ph-file-dashed text-muted' }} text-2xl" aria-hidden="true"></i>
                    <div class="min-w-0 flex-1">
                        <p class="title-4 text-ink">{{ $docLabels[$type] ?? ucfirst(strtolower(str_replace('_', ' ', $type))) }}</p>
                        <p class="caption-5 text-muted">
                            @if (! $doc) Not uploaded
                            @else
                                Uploaded {{ $doc->created_at->format('M j, Y') }}
                                @if ($doc->expiration_date) · expires {{ $doc->expiration_date->format('M j, Y') }} @endif
                                @if ($doc->is_verified) · verified by {{ $doc->verifier?->full_name ?? 'admin' }} @endif
                            @endif
                        </p>
                    </div>
                    @if ($doc)
                        @if ($doc->expiration_date?->isPast())<x-status-badge status="EXPIRED" />@endif
                        <a href="{{ route('admin.drivers.document', [$driver, $doc]) }}" target="_blank" rel="noopener" class="btn-ghost"><i class="ph ph-eye" aria-hidden="true"></i> View</a>
                        @unless ($doc->is_verified)
                            <form method="POST" action="{{ route('admin.drivers.verify-document', [$driver, $doc]) }}">@csrf
                                <button class="btn-ghost text-emerald-700 dark:text-emerald-300"><i class="ph ph-check" aria-hidden="true"></i> Mark verified</button>
                            </form>
                        @else
                            <i class="ph-fill ph-seal-check text-xl text-brand-emerald" title="Verified" aria-label="Verified"></i>
                        @endunless
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endsection

@section('inspector')
    <div class="card p-6">
        <h2 class="heading-6 text-ink">Six gate compliance</h2>
        <ol class="mt-4 space-y-3">
            @foreach ($gates as $i => [$label, $passed])
                <li class="flex items-center gap-3">
                    <span class="caption-3 flex size-7 shrink-0 items-center justify-center rounded-full {{ $passed ? 'bg-brand-emerald text-white' : 'tone-slate' }}">
                        @if ($passed)<i class="ph-bold ph-check" aria-hidden="true"></i>@else{{ $i + 1 }}@endif
                    </span>
                    <span class="body-6 {{ $passed ? 'text-ink' : 'text-muted' }}">{{ $label }}</span>
                </li>
            @endforeach
        </ol>
    </div>

    <div class="card mt-4 p-6">
        <h2 class="heading-6 text-ink">eKYC result</h2>
        @if ($kyc)
            <div class="mt-4 flex items-end justify-between">
                <div>
                    <p class="caption-4 text-muted">Liveness score</p>
                    <p class="heading-4 font-mono {{ $kyc->liveness_score >= 95 ? 'text-brand-emerald' : 'text-brand-crimson' }}">{{ number_format($kyc->liveness_score, 1) }}%</p>
                </div>
                <x-status-badge :status="$kyc->status === 'VERIFIED' ? 'APPROVED' : $kyc->status" />
            </div>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-surface-3">
                <div class="h-full rounded-full {{ $kyc->liveness_score >= 95 ? 'bg-brand-emerald' : 'bg-brand-crimson' }}" style="width: {{ min(100, (float) $kyc->liveness_score) }}%"></div>
            </div>
            <p class="caption-5 mt-2 text-muted">ISO 30107-3 threshold is 95%. ID type: {{ $kyc->id_type ?? '—' }}.</p>
        @else
            <p class="body-6 mt-2 text-muted">No eKYC submission yet.</p>
        @endif
    </div>

    <div class="card mt-4 p-6" x-data="{ rejecting: false }">
        <h2 class="heading-6 text-ink">Decision</h2>
        @if ($canApprove)
            <form method="POST" action="{{ route('admin.drivers.approve', $driver) }}" class="mt-4">@csrf
                <button class="btn-success w-full"><i class="ph ph-seal-check" aria-hidden="true"></i> Approve driver</button>
            </form>
            <p class="caption-5 mt-2 text-muted">Creates the driver's credit wallet at ₱0.00.</p>
        @else
            <p class="body-6 mt-2 text-muted">
                @if ($driver->verification_status === 'APPROVED') This driver is approved and can join terminal queues.
                @elseif ($awaitingApproval) {{ \App\Services\DriverApprovalService::NEEDS_VERIFIED_LICENSE }}
                @else Approval opens once the TODA president endorses this driver. @endif
            </p>
        @endif

        @if ($driver->verification_status !== 'REJECTED')
            <button type="button" class="btn-ghost mt-3 w-full text-brand-crimson" x-show="!rejecting" @click="rejecting = true">Reject application</button>
            <form x-cloak x-show="rejecting" method="POST" action="{{ route('admin.drivers.reject', $driver) }}" class="mt-3 space-y-3">@csrf
                <label for="reason" class="label">Reason shown to the driver</label>
                <textarea id="reason" name="reason" rows="3" minlength="10" required class="input" placeholder="NBI clearance photo is unreadable. Upload a clearer copy.">{{ old('reason') }}</textarea>
                @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                <div class="flex gap-2">
                    <button class="btn-danger flex-1">Reject</button>
                    <button type="button" class="btn-ghost" @click="rejecting = false">Cancel</button>
                </div>
            </form>
        @endif
    </div>

    @if ($driver->user)
        <div class="mt-4">@include('admin.partials.store-reviewer', ['account' => $driver->user])</div>
    @endif
@endsection
