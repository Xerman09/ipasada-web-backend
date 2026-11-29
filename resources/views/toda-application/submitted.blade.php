@extends('layouts.guest')

@section('title', 'Application sent · iPasada')
@push('meta')<meta name="robots" content="noindex, nofollow">@endpush

@section('content')
@include('toda-application._shell')

<div class="mx-auto max-w-xl px-4 py-16 text-center sm:px-6">
    <span class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-emerald-50 text-brand-emerald"><i class="ph-fill ph-check-circle text-3xl" aria-hidden="true"></i></span>
    <h1 class="heading-4 mt-6 text-brand-navy">Application sent</h1>
    <p class="body-4 mt-3 text-slate-600">An iPasada administrator will check your papers and call the president to confirm. This usually takes up to 3 working days.</p>
    <div class="card mt-8 p-6">
        <p class="caption-4 text-slate-500">Your reference number</p>
        <p class="heading-3 mt-1 font-mono tracking-widest text-brand-navy">{{ $reference }}</p>
        <p class="caption-5 mt-2 text-slate-500">Save it. With it and the president’s mobile number you can check the status anytime.</p>
    </div>
    <div class="mt-8 flex flex-wrap justify-center gap-3">
        <a href="{{ route('toda-application.status') }}" class="btn-primary">Check status</a>
        <a href="{{ route('login') }}" class="btn-ghost">Portal sign in</a>
    </div>
</div>
@endsection
