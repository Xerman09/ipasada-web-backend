@extends('layouts.guest')

@section('title', 'Enter your code · iTrike portal')
@push('meta')<meta name="robots" content="noindex, nofollow">@endpush

@section('content')
<div class="flex min-h-[calc(100vh-4rem)] items-center justify-center px-4 py-12 sm:px-8">
    <div class="w-full max-w-sm">
        <span class="flex size-12 items-center justify-center rounded-xl bg-brand-navy text-brand-amber"><i class="ph ph-device-mobile-speaker text-2xl" aria-hidden="true"></i></span>
        <h1 class="heading-5 mt-6 text-brand-navy">Enter the code we texted you</h1>
        <p class="body-6 mt-1 text-slate-500">We sent a 6-digit code to {{ $maskedPhone }}. It works for 5 minutes. This second step keeps the portal safe even if someone learns your password.</p>

        @if (session('status'))<p class="body-6 mt-4 rounded-lg bg-emerald-50 p-3 text-emerald-900" role="status">{{ session('status') }}</p>@endif
        @if (session('test_code'))<p class="caption-5 mt-2 rounded-lg bg-amber-50 p-3 text-amber-900">Test environment: the code is <span class="font-mono">{{ session('test_code') }}</span>. Real codes arrive by text.</p>@endif

        <form method="POST" action="{{ route('login.confirm') }}" class="mt-6 space-y-4">
            @csrf
            <div>
                <label for="code" class="label">6-digit code</label>
                <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required autofocus
                       class="input text-center font-mono text-2xl tracking-[0.5em] @error('code') border-brand-crimson @enderror"
                       @error('code') aria-invalid="true" aria-describedby="code_error" @enderror>
                @error('code')<p id="code_error" class="field-error">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="btn-primary w-full">Verify and sign in</button>
        </form>

        <div class="mt-6 flex items-center justify-between">
            <form method="POST" action="{{ route('login.resend') }}">@csrf<button class="body-6 font-semibold text-brand-sky hover:underline">Send a new code</button></form>
            <a href="{{ route('login') }}" class="body-6 text-slate-500 hover:underline">Use another account</a>
        </div>
    </div>
</div>
@endsection
