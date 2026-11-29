@extends('layouts.guest')

@section('title', 'Application status · iPasada')
@push('meta')<meta name="robots" content="noindex, nofollow">@endpush

@section('content')
@include('toda-application._shell')

<div class="mx-auto max-w-xl px-4 py-12 sm:px-6">
    <h1 class="heading-4 text-brand-navy">Check your TODA application</h1>
    <p class="body-5 mt-2 text-slate-600">Enter the reference number you got after applying and the president’s mobile number.</p>

    <form method="POST" action="{{ route('toda-application.lookup') }}" class="card mt-6 space-y-4 p-6">
        @csrf
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="reference" label="Reference number" required maxlength="12" placeholder="TA-7K2M9Q" />
            <x-field name="phone_number" label="President’s mobile number" type="tel" required :value="'+639'" placeholder="+639171234567" />
        </div>
        <button type="submit" class="btn-primary w-full">Check status</button>
    </form>

    @if ($searched ?? false)
        <div class="card mt-6 p-6" role="status">
            @if (! $application)
                <p class="title-3 text-brand-navy">No application found</p>
                <p class="body-6 mt-1 text-slate-500">Check the reference number and the mobile number, then try again.</p>
            @else
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="caption-4 text-slate-500">{{ $application->reference }} · sent {{ $application->created_at->format('M j, Y') }}</p>
                        <p class="title-2 mt-1 text-brand-navy">{{ $application->toda_name }}</p>
                    </div>
                    <x-status-badge :status="$application->status" class="px-3 py-1" />
                </div>
                <p class="body-5 mt-4 text-slate-600">
                    @switch($application->status)
                        @case('PENDING') An administrator is reviewing your application. We will call the president at the number you gave. @break
                        @case('APPROVED') Approved {{ $application->reviewed_at?->format('M j, Y') }}. The president can now sign in to the portal with this mobile number and the password chosen when applying. @break
                        @case('REJECTED') Not approved. You can fix the problem below and apply again. @break
                    @endswitch
                </p>
                @if ($application->status === 'REJECTED' && $application->rejection_reason)
                    <div class="mt-4 rounded-xl bg-red-50 p-4">
                        <p class="caption-4 text-red-800">Reason</p>
                        <p class="body-5 mt-1 text-red-900">{{ $application->rejection_reason }}</p>
                    </div>
                    <a href="{{ route('toda-application.create') }}" class="btn-primary mt-4">Apply again</a>
                @elseif ($application->status === 'APPROVED')
                    <a href="{{ route('login') }}" class="btn-primary mt-4">Sign in to the portal</a>
                @endif
            @endif
        </div>
    @endif
</div>
@endsection
