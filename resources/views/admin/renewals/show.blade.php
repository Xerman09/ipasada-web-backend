@extends('layouts.portal')

@php
    $driver = $renewal->driver;
    $label = ucfirst($labels[$renewal->document_type] ?? $renewal->document_type);
    $pending = ! $renewal->is_verified && ! $renewal->reviewed_at;
    $expired = $renewal->expiration_date?->isPast();
@endphp
@section('title', 'Renewal check')
@section('heading', 'Renewed '.strtolower($label))
@section('breadcrumb')<a href="{{ route('admin.renewals.index') }}" class="hover:underline">Renewals to check</a>@endsection
@section('actions')
    <x-status-badge :status="$renewal->is_verified ? 'APPROVED' : ($renewal->reviewed_at ? 'REJECTED' : 'PENDING')" class="px-3 py-1" />
@endsection

@section('content')
    @error('renewal')<div class="card mb-6 border-brand-crimson p-4 text-brand-crimson">{{ $message }}</div>@enderror

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">The paper</h2>
            <p class="caption-5 text-slate-500">Opens a link that works for 5 minutes. Each opening is written to the audit trail.</p>
            <a href="{{ route('admin.renewals.file', $renewal) }}" target="_blank" rel="noopener" class="btn-primary mt-4"><i class="ph ph-eye" aria-hidden="true"></i> View the renewed paper</a>
            <dl class="mt-6 grid grid-cols-2 gap-4">
                @foreach ([
                    'Paper' => $label,
                    'Expiry on file now' => $currentExpiry ? $currentExpiry->format('M j, Y').($currentExpiry->isPast() ? ' (expired)' : '') : '—',
                    'New expiry (as typed)' => $renewal->expiration_date?->format('M j, Y') ?? '—',
                    'Sent' => $renewal->created_at->format('M j, Y g:i A'),
                ] as $k => $v)
                    <div><dt class="caption-4 text-slate-500">{{ $k }}</dt><dd class="body-5 mt-1 {{ $k === 'New expiry (as typed)' && $expired ? 'text-brand-crimson' : 'text-brand-navy' }}">{{ $v }}</dd></div>
                @endforeach
            </dl>
            <ul class="body-6 mt-6 list-disc space-y-1 pl-5 text-slate-600">
                <li>It is the driver’s own paper: name and photo match.</li>
                <li>The expiry date printed on it matches the date they typed.</li>
                @if ($renewal->document_type === 'MTOP_FRANCHISE')<li>The plate or body number matches their tricycle.</li>@endif
                <li>It is not cut, blurry or edited.</li>
            </ul>
        </section>

        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">Driver</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Name' => $driver?->full_name ?? '—',
                    'Mobile' => $driver?->phone_number ?? '—',
                    'Driver code' => $profile?->driver_code ?? '—',
                    'Status' => $profile ? ucfirst(strtolower(str_replace('_', ' ', $profile->verification_status))).($profile->compliance_hold ? ' (automatic hold)' : '') : '—',
                ] as $k => $v)
                    <div><dt class="caption-4 text-slate-500">{{ $k }}</dt><dd class="body-5 mt-1 text-brand-navy">{{ $v }}</dd></div>
                @endforeach
            </dl>
            @if ($profile)<a href="{{ route('admin.drivers.show', $profile) }}" class="btn-ghost mt-4">Open driver page</a>@endif
        </section>
    </div>

    @unless ($pending)
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-brand-navy">Review</h2>
            <p class="body-5 mt-2 text-brand-navy">{{ $renewal->is_verified ? 'Approved' : 'Rejected' }} by {{ $renewal->verifier?->full_name ?? 'admin' }}, {{ $renewal->reviewed_at?->format('M j, Y g:i A') }}.</p>
            @if ($renewal->rejection_reason)<p class="body-6 mt-1 text-slate-600">Reason: {{ $renewal->rejection_reason }}</p>@endif
        </section>
    @endunless
@endsection

@section('inspector')
    @if ($pending)
        <div class="space-y-6">
            <form method="POST" action="{{ route('admin.renewals.approve', $renewal) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Approve</h2>
                <p class="caption-5 text-slate-500">Sets the {{ strtolower($label) }} expiry to {{ $renewal->expiration_date?->format('M j, Y') }}. If the driver is on an automatic hold and nothing else has expired, they can drive again.</p>
                <button class="btn-success w-full" @disabled($expired)><i class="ph ph-check" aria-hidden="true"></i> Approve renewal</button>
            </form>
            <form method="POST" action="{{ route('admin.renewals.reject', $renewal) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Reject</h2>
                <div>
                    <label for="reason" class="label">Reason (the driver sees this)</label>
                    <textarea id="reason" name="reason" rows="3" required minlength="10" class="input" placeholder="The expiry date in the photo doesn't match. Please take a clearer photo.">{{ old('reason') }}</textarea>
                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn-danger w-full"><i class="ph ph-x" aria-hidden="true"></i> Reject</button>
            </form>
        </div>
    @endif
@endsection
