@extends('layouts.guest')

@section('title', 'Register your TODA · iPasada')
@section('description', 'Apply to bring your TODA onto iPasada. An iPasada administrator reviews every application.')

@section('content')
@include('toda-application._shell')

<div class="mx-auto max-w-6xl px-4 py-8 sm:px-6 lg:py-12">
    <div class="max-w-2xl">
        <p class="caption-3 uppercase tracking-wider text-amber-700">TODA registration</p>
        <h1 class="heading-3 mt-2 text-brand-navy">Bring your TODA onto iPasada</h1>
        <p class="body-4 mt-3 text-slate-600">Fill in your TODA’s details, upload its papers and draw the area it serves. An iPasada administrator checks every application, usually within 3 working days. Once approved, the president signs in to the TODA portal with the number and password below.</p>
    </div>

    <ol class="mt-8 grid gap-3 sm:grid-cols-3" aria-label="How it works">
        @foreach ([['ph-note-pencil', 'Apply', 'Send this form with your accreditation, proof you are president and your ID.'], ['ph-magnifying-glass', 'Admin review', 'We check your accreditation and call the president.'], ['ph-seal-check', 'Go live', 'Sign in, add terminals and fares, then vet your drivers.']] as $i => [$icon, $title, $body])
            <li class="card flex items-start gap-3 p-4">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-700"><i class="ph {{ $icon }} text-xl" aria-hidden="true"></i></span>
                <div><p class="title-4 text-brand-navy">{{ $i + 1 }}. {{ $title }}</p><p class="caption-5 mt-0.5 text-slate-500">{{ $body }}</p></div>
            </li>
        @endforeach
    </ol>

    <section class="card mt-3 p-5" aria-labelledby="needs">
        <h2 id="needs" class="title-3 text-brand-navy">What you’ll need</h2>
        @php
            $docs = collect(\App\Models\TodaApplication::DOCUMENTS);
            $needs = [
                ...$docs->filter(fn ($d) => $d[2])->map(fn ($d) => [$d[1], true])->values()->all(),
                ['The date your accreditation expires', true],
                ...$docs->reject(fn ($d) => $d[2])->map(fn ($d) => [$d[1], false])->values()->all(),
            ];
        @endphp
        <ul class="mt-3 grid gap-x-8 gap-y-2 sm:grid-flow-col sm:grid-cols-2 sm:grid-rows-4">
            @foreach ($needs as [$label, $required])
                <li class="body-6 flex items-start gap-2 {{ $required ? 'text-slate-700' : 'text-slate-500' }}">
                    <i class="ph {{ $required ? 'ph-check-circle text-brand-emerald' : 'ph-circle-dashed text-slate-400' }} mt-0.5 text-lg" aria-hidden="true"></i>
                    {{ $label }}
                </li>
            @endforeach
        </ul>
    </section>

    @if ($errors->any())
        <div role="alert" class="mt-8 rounded-xl border border-brand-crimson/30 bg-red-50 p-4">
            <p class="title-4 text-brand-crimson">Please fix {{ $errors->count() === 1 ? 'this' : 'these '.$errors->count().' things' }} and send again.</p>
            <ul class="body-6 mt-1 list-disc pl-5 text-red-800">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST" action="{{ route('toda-application.store') }}" enctype="multipart/form-data"
          x-data="polygonPicker({ points: @js(old('boundary') ? (json_decode(old('boundary'), true) ?: []) : []) })"
          class="mt-8 grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
        @csrf

        <div class="space-y-6">
            <section class="card space-y-4 p-6">
                <h2 class="heading-6 text-brand-navy">1. Your TODA</h2>
                <x-field name="toda_name" label="TODA name" required maxlength="150" placeholder="Poblacion Public Market TODA" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="lgu_municipality" label="City or municipality" required maxlength="100" placeholder="San Pablo City" />
                    <x-field name="member_count" label="Number of member drivers" type="number" min="1" max="5000" required placeholder="45" />
                </div>
                <x-field name="area_served" label="Barangays or routes you serve" required maxlength="300" placeholder="Brgy. I to VII, public market to SM City" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="accreditation_number" label="LGU accreditation or permit no. (optional)" maxlength="60" placeholder="TODA-2026-0142" />
                    <x-field name="accreditation_valid_until" label="Accreditation valid until" type="date" required :min="now()->addDay()->toDateString()" help="The expiry date printed on your accreditation." />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="f_registration_agency" class="label">Association registered with (optional)</label>
                        <select id="f_registration_agency" name="registration_agency" class="input @error('registration_agency') border-brand-crimson @enderror">
                            <option value="">Not registered / not sure</option>
                            @foreach (\App\Models\TodaApplication::REGISTRATION_AGENCIES as $value => $label)
                                <option value="{{ $value }}" @selected(old('registration_agency') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('registration_agency')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <x-field name="registration_number" label="Registration no. (optional)" maxlength="60" placeholder="DOLE-RO4A-2025-0311" />
                </div>
            </section>

            <section class="card space-y-4 p-6">
                <div>
                    <h2 class="heading-6 text-brand-navy">2. TODA president</h2>
                    <p class="caption-5 text-slate-500">This person gets the TODA portal account once the application is approved.</p>
                </div>
                <x-field name="president_name" label="Full name" required maxlength="150" autocomplete="name" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="phone_number" label="Mobile number" type="tel" inputmode="tel" required :value="'+639'" placeholder="+639171234567" autocomplete="tel" help="We call this number to confirm the application." />
                    <x-field name="email" label="Email (optional)" type="email" maxlength="255" autocomplete="email" />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="password" label="Portal password" type="password" required autocomplete="new-password" help="At least 10 characters, with letters and numbers." />
                    <x-field name="password_confirmation" label="Type the password again" type="password" required autocomplete="new-password" />
                </div>
            </section>

            <section class="card space-y-4 p-6">
                <div>
                    <h2 class="heading-6 text-brand-navy">3. Papers</h2>
                    <p class="caption-5 text-slate-500">Photos or PDFs up to 5 MB each. The first three are required. They are stored encrypted and only iPasada reviewers can open them.</p>
                </div>
                @foreach (\App\Models\TodaApplication::DOCUMENTS as $key => [$column, $label, $required, $help])
                    @php $name = $key.'_file'; @endphp
                    <div>
                        <label for="f_{{ $name }}" class="label">{{ $label }}</label>
                        <input id="f_{{ $name }}" name="{{ $name }}" type="file" @if ($required) required @endif
                               accept="image/jpeg,image/png,application/pdf{{ $key === 'member_list' ? ',.xlsx,.xls,.csv' : '' }}"
                               class="input file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-brand-navy @error($name) border-brand-crimson @enderror">
                        @error($name)<p class="field-error">{{ $message }}</p>@else<p class="caption-5 mt-1 text-slate-500">{{ $help }}</p>@enderror
                    </div>
                @endforeach
            </section>

            <section class="card space-y-4 p-6">
                <label class="body-6 flex items-start gap-3 text-slate-700">
                    <input type="checkbox" name="consent" value="1" required @checked(old('consent')) class="mt-0.5 size-5 shrink-0 rounded border-slate-300 accent-brand-amber">
                    <span>I confirm these details are true and that I may apply for this TODA. I agree to the iPasada Terms of Service, and I consent to iPasada processing the personal data and documents above to review this application, including an automated check of the papers by our AI service provider, under RA 10173 (Data Privacy Act of 2012).</span>
                </label>
                @error('consent')<p class="field-error">{{ $message }}</p>@enderror
                <button type="submit" class="btn-primary w-full"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Send application</button>
                <p class="caption-5 text-center text-slate-500">Nothing goes live until an administrator approves it.</p>
            </section>
        </div>

        <section class="card overflow-hidden lg:sticky lg:top-6 lg:self-start">
            <div class="flex flex-wrap items-center gap-3 p-6">
                <div class="flex-1">
                    <h2 class="heading-6 text-brand-navy">4. Area you serve</h2>
                    <p class="caption-5 text-slate-500">Click the map to mark the corners of your TODA’s area, in order. At least three points. The administrator can adjust it.</p>
                </div>
                <span class="caption-4 rounded-full bg-slate-100 px-3 py-1 text-slate-600" x-text="points.length + ' points'"></span>
                <button type="button" class="btn-ghost" @click="undo()" :disabled="!points.length"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i> Undo</button>
                <button type="button" class="btn-ghost" @click="clear()" :disabled="!points.length">Clear</button>
            </div>
            <input type="hidden" name="boundary" :value="json">
            @error('boundary')<p class="field-error mx-6 mb-4">{{ $message }}</p>@enderror
            <div x-ref="map" class="h-[420px] w-full bg-slate-100 lg:h-[560px]" role="application" aria-label="Map for drawing your TODA area"></div>
        </section>
    </form>
</div>
@endsection
