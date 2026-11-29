@extends('layouts.guest')

@section('title', 'Sign in · iTrike portal')
@push('meta')<meta name="robots" content="noindex, nofollow">@endpush

@section('content')
<div class="grid min-h-screen lg:grid-cols-2">
    <section class="hidden flex-col justify-between bg-brand-navy p-12 text-white lg:flex" aria-label="About the portal">
        <div class="flex items-center gap-3">
            <span class="flex size-10 items-center justify-center rounded-xl bg-brand-amber text-brand-navy">
                <i class="ph-bold ph-moped text-2xl" aria-hidden="true"></i>
            </span>
            <span class="title-2">iTrike</span>
        </div>
        <div class="max-w-[680px]">
            <h2 class="heading-3 text-white">Every tricycle, terminal<br>and SOS alert in one place</h2>
            <p class="body-3 mt-4 max-w-md text-slate-300">The command center for TODA presidents and LGU administrators. Vet drivers, watch terminal queues live and respond to emergencies.</p>
            <ul class="mt-8 space-y-3">
                @foreach ([['ph-queue', 'Live FIFO terminal queues'], ['ph-identification-card', 'Six gate driver compliance checks'], ['ph-siren', 'Real time SOS command center']] as [$icon, $text])
                    <li class="body-5 flex items-center gap-3 text-slate-200">
                        <span class="flex size-8 items-center justify-center rounded-lg bg-brand-slate text-brand-amber"><i class="ph {{ $icon }} text-lg" aria-hidden="true"></i></span>
                        {{ $text }}
                    </li>
                @endforeach
            </ul>
        </div>
        <p class="caption-5 text-slate-500">Personal data is processed under RA 10173, the Data Privacy Act of 2012.</p>
    </section>

    <section class="flex items-center justify-center px-4 py-12 sm:px-8">
        <div class="w-full max-w-sm">
            <div class="mb-8 flex items-center gap-3 lg:hidden">
                <span class="flex size-10 items-center justify-center rounded-xl bg-brand-navy text-brand-amber">
                    <i class="ph-bold ph-moped text-2xl" aria-hidden="true"></i>
                </span>
                <span class="title-2 text-brand-navy">iTrike</span>
            </div>

            <h1 class="heading-5 text-brand-navy">Sign in to the portal</h1>
            <p class="body-6 mt-1 text-slate-500">For administrators and TODA presidents. Drivers and passengers use the mobile app.</p>

            <form method="POST" action="{{ route('login.store') }}" class="mt-8 space-y-4" novalidate
                  x-data="{ phone: @js(old('phone_number', '+639')), password: '', submitting: false,
                            get phoneOk() { return /^\+639\d{9}$/.test(this.phone) } }"
                  @submit="if (!phoneOk || !password) { $event.preventDefault(); $refs.hint.classList.remove('hidden') } else { submitting = true }">
                @csrf
                <div>
                    <label for="phone_number" class="label">Mobile number</label>
                    <input id="phone_number" name="phone_number" type="tel" inputmode="tel" autocomplete="username" required
                           x-model="phone" class="input @error('phone_number') border-brand-crimson @enderror" placeholder="+639171234567"
                           @error('phone_number') aria-invalid="true" aria-describedby="phone_error" @enderror>
                    @error('phone_number')
                        <p id="phone_error" class="field-error">{{ $message }}</p>
                    @enderror
                </div>
                <div x-data="{ reveal: false }">
                    <label for="password" class="label">Password</label>
                    <div class="relative">
                        <input id="password" name="password" :type="reveal ? 'text' : 'password'" autocomplete="current-password" required
                               x-model="password" class="input pr-12">
                        <button type="button" @click="reveal = !reveal" class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-500 hover:text-brand-navy" :aria-label="reveal ? 'Hide password' : 'Show password'">
                            <i class="ph" :class="reveal ? 'ph-eye-slash' : 'ph-eye'" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
                <p x-ref="hint" class="field-error hidden">Enter your number as +639XXXXXXXXX and your password.</p>
                <label class="body-6 flex items-center gap-2 text-slate-600">
                    <input type="checkbox" name="remember" value="1" class="size-4 rounded border-slate-300 accent-brand-amber"> Keep me signed in on this device
                </label>
                <button type="submit" class="btn-primary w-full" :disabled="submitting">
                    <span x-show="!submitting">Sign in</span>
                    <span x-cloak x-show="submitting">Signing in…</span>
                </button>
            </form>

            <div class="mt-8 rounded-xl border border-slate-200 bg-white p-4">
                <p class="title-4 text-brand-navy">Lead a TODA that isn’t on iPasada yet?</p>
                <p class="caption-5 mt-1 text-slate-500">Apply to join. An administrator reviews it and opens your portal account.</p>
                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1">
                    <a href="{{ route('toda-application.create') }}" class="body-6 font-semibold text-brand-sky hover:underline">Register your TODA</a>
                    <a href="{{ route('toda-application.status') }}" class="body-6 text-slate-500 hover:underline">Check application status</a>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection
