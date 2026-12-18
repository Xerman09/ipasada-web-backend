@extends('layouts.portal')

@section('title', 'Book a ride')
@section('heading', 'Book a ride')
@section('breadcrumb', $currentToda->name)

@php
    $terminalData = $terminals->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'lat' => $t->location->latitude, 'lng' => $t->location->longitude])->values();
    $landmarkData = $landmarks->map(fn ($l) => ['id' => $l->id, 'name' => $l->landmark_name, 'lat' => $l->destination_location->latitude, 'lng' => $l->destination_location->longitude])->values();
@endphp

@section('content')
    <div x-data="assistedBooking({ terminals: @alpine($terminalData), landmarks: @alpine($landmarkData), quoteUrl: @alpine(route('toda.bookings.quote')), feedUrl: @alpine(route('toda.bookings.feed')), feed: @alpine($feed), old: @alpine(old()) })"
         class="space-y-6">
        <form method="POST" action="{{ route('toda.bookings.store') }}" class="card space-y-5 p-6">
            @csrf
            <div>
                <h2 class="heading-6 text-ink">Book for someone without the app</h2>
                <p class="body-6 mt-1 text-muted">The ride goes to the next driver in line, paid in cash. Tell the rider the boarding PIN, or add their mobile number and we text it with the driver's name.</p>
            </div>

            <fieldset>
                <legend class="label">How did they ask?</legend>
                <div class="grid grid-cols-2 gap-2">
                    @foreach (['WALK_IN' => ['At the terminal', 'ph-person-simple-walk'], 'HOTLINE' => ['Phoned in', 'ph-phone-call']] as $v => [$l, $icon])
                        <label class="button-sm flex cursor-pointer items-center justify-center gap-2 rounded-lg border px-3 py-2 transition duration-300 ease-brand"
                               :class="channel === @alpine($v) ? 'border-transparent chip-on' : 'border-line bg-surface text-ink-2 hover:bg-surface-3'">
                            <input type="radio" name="channel" value="{{ $v }}" x-model="channel" class="sr-only"><i class="ph {{ $icon }}" aria-hidden="true"></i>{{ $l }}
                        </label>
                    @endforeach
                </div>
                @error('channel')<p class="field-error">{{ $message }}</p>@enderror
            </fieldset>

            <div>
                <label for="terminal_id" class="label" x-text="channel === 'WALK_IN' ? 'Terminal the rider is at' : 'Send a driver from'"></label>
                <select id="terminal_id" name="terminal_id" class="input" x-model="terminalId">
                    <option value="" x-show="channel === 'HOTLINE'">Nearest terminal with a driver</option>
                    @foreach ($terminals as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach
                </select>
                @error('terminal_id')<p class="field-error">{{ $message }}</p>@enderror
            </div>

            <div>
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <p class="label mb-0 flex-1">Map</p>
                    <template x-if="channel === 'HOTLINE'">
                        <div class="flex gap-1" role="group" aria-label="What the next click places">
                            <button type="button" @click="pinning = 'pickup'" class="button-sm rounded-lg border px-3 py-1" :class="pinning === 'pickup' ? 'border-brand-sky tone-sky' : 'border-line text-ink-3'">Pin pickup</button>
                            <button type="button" @click="pinning = 'dropoff'" class="button-sm rounded-lg border px-3 py-1" :class="pinning === 'dropoff' ? 'border-emerald-500 tone-emerald' : 'border-line text-ink-3'">Pin drop-off</button>
                        </div>
                    </template>
                </div>
                <div x-ref="map" class="h-72 w-full overflow-hidden rounded-xl bg-surface-3" role="application" aria-label="Click to pin the pickup or drop-off"></div>
                <p class="caption-5 mt-1 text-muted"
                   x-text="channel === 'HOTLINE' && pinning === 'pickup' ? 'Click where the caller is waiting.' : (dropoff ? 'Drop-off pinned. Click again to move it.' : 'Click where the rider is going, or pick a landmark below.')"></p>
                <input type="hidden" name="pickup_latitude" :value="channel === 'HOTLINE' && pickup ? pickup.lat : ''">
                <input type="hidden" name="pickup_longitude" :value="channel === 'HOTLINE' && pickup ? pickup.lng : ''">
                <input type="hidden" name="dropoff_latitude" :value="dropoff ? dropoff.lat : ''">
                <input type="hidden" name="dropoff_longitude" :value="dropoff ? dropoff.lng : ''">
                @error('pickup_latitude')<p class="field-error">{{ $message }}</p>@enderror
                @error('dropoff_latitude')<p class="field-error">{{ $message }}</p>@enderror
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div x-show="channel === 'HOTLINE'" x-cloak class="sm:col-span-2">
                    <x-field name="pickup_address" label="Pickup (what the caller said)" maxlength="255" placeholder="In front of Mercury Drug, Rizal Ave." />
                </div>
                @if ($landmarks->isNotEmpty())
                    <div>
                        <label for="landmark" class="label">Landmark (optional)</label>
                        <select id="landmark" class="input" x-model="landmarkId">
                            <option value="">Pin it on the map</option>
                            @foreach ($landmarks as $l)<option value="{{ $l->id }}">{{ $l->landmark_name }}</option>@endforeach
                        </select>
                    </div>
                @endif
                <div class="{{ $landmarks->isEmpty() ? 'sm:col-span-2' : '' }}">
                    <label for="dropoff_address" class="label">Going to</label>
                    <input id="dropoff_address" name="dropoff_address" class="input" maxlength="255" x-model="dropoffAddress" placeholder="San Pablo City Hall">
                </div>
                <x-field name="contact_name" label="Rider's name" required maxlength="80" placeholder="Aling Nena" />
                <x-field name="contact_phone" label="Mobile number (optional)" maxlength="20" inputmode="tel" placeholder="0917 123 4567" help="We text the driver and PIN here." />
                <div class="sm:col-span-2">
                    <x-field name="pickup_note" label="Note for the driver (optional)" maxlength="120" placeholder="Senior, with a cane" />
                </div>
            </div>

            <label class="flex items-center gap-2 body-6 text-ink-2">
                <input type="hidden" name="has_baggage" value="0">
                <input type="checkbox" name="has_baggage" value="1" class="rounded border-line-strong" @checked(old('has_baggage'))> Has bags or a big load
            </label>
            <fieldset class="space-y-1">
                <legend class="body-6 text-ink-2">Needs help (offered to a driver who can give it first)</legend>
                @foreach (\App\Support\Assistance::NEEDS as $key => $label)
                    <label class="flex items-center gap-2 body-6 text-ink-2">
                        <input type="checkbox" name="assistance[]" value="{{ $key }}" class="rounded border-line-strong" @checked(in_array($key, old('assistance', []), true))> {{ $label }}
                    </label>
                @endforeach
            </fieldset>

            <div class="flex flex-wrap items-center gap-4 border-t border-line-soft pt-4">
                <p class="body-6 flex-1 text-ink-3">
                    <span x-show="fare !== null">Fare <strong class="text-ink" x-text="$peso(fare)"></strong>, cash.</span>
                    <span x-show="fare === null" class="text-faint">The fare shows once the drop-off is pinned.</span>
                </p>
                <button class="btn-primary"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Find a tricycle</button>
            </div>
        </form>

        <section class="card overflow-hidden" aria-labelledby="today-heading">
            <div class="flex items-center gap-2 border-b border-line-soft px-6 py-4">
                <h2 id="today-heading" class="heading-6 flex-1 text-ink">Booked today</h2>
                <span class="caption-5 text-faint">Updates every 10 seconds</span>
            </div>
            @error('cancel')<p class="field-error px-6 pt-3">{{ $message }}</p>@enderror
            <p x-show="!feed.length" class="body-6 p-6 text-muted">No rides booked for walk-ins, callers or texts today.</p>
            <ul class="divide-y divide-line-soft">
                <template x-for="b in feed" :key="b.id">
                    <li class="flex flex-wrap items-center gap-3 px-6 py-4">
                        <div class="min-w-0 flex-1">
                            <p class="title-4 text-ink"><span x-text="b.name"></span> <span class="caption-5 text-faint" x-text="'· ' + b.channel + ' · ' + b.time"></span></p>
                            <p class="caption-5 text-muted" x-text="(b.to ? 'To ' + b.to + ' · ' : '') + '₱' + b.fare.toFixed(2) + (b.driver ? ' · ' + b.driver : '')"></p>
                        </div>
                        <span x-show="b.pin" class="rounded-lg bg-amber-50 dark:bg-amber-400/10 px-2 py-1 font-mono text-sm text-amber-900 dark:text-amber-300" x-text="'PIN ' + b.pin"></span>
                        <span class="caption-4 rounded-full px-2.5 py-1"
                              :class="{ PENDING: 'tone-amber', ACCEPTED: 'tone-sky', BOARDED: 'tone-sky', COMPLETED: 'tone-emerald', NO_SHOW: 'tone-red' }[b.status] || 'tone-slate'"
                              x-text="{ PENDING: 'Finding driver', ACCEPTED: 'Driver coming', BOARDED: 'On the way', COMPLETED: 'Done', CANCELLED: 'Cancelled', NO_SHOW: 'Missed pickup' }[b.status] || b.status"></span>
                        <form x-show="b.can_cancel" method="POST" :action="b.cancel_url" data-confirm="Cancel this booking?">
                            @csrf
                            <button class="btn-ghost px-2 text-brand-crimson">Cancel</button>
                        </form>
                    </li>
                </template>
            </ul>
        </section>
    </div>
@endsection

@section('inspector')
    @if ($isDispatcher)
        <div class="card space-y-2 p-6">
            <h2 class="heading-6 text-ink">Your bookings</h2>
            <p class="body-6 text-muted">The Today list shows the rides you booked. Only you or your TODA president can cancel them. Riders who text to book are handled by the president.</p>
        </div>
    @else
    <form method="POST" action="{{ route('toda.bookings.codes') }}" class="card space-y-4 p-6">
        @csrf
        <div>
            <h2 class="heading-6 text-ink">Book by text</h2>
            <p class="body-6 mt-1 text-muted">Give each terminal a short code and post it there. Riders text <strong>SAKAY</strong>, the code and where they are going, for example <span class="font-mono">SAKAY {{ $terminals->first()?->sms_code ?? 'BAY1' }} City Hall</span>. A landmark name gives the exact fare.</p>
            @unless ($smsEnabled)
                <p class="caption-5 mt-2 rounded-lg bg-amber-50 dark:bg-amber-400/10 p-2 text-amber-900 dark:text-amber-300">Texts are not connected yet: iPasada still needs an SMS number or shortcode. You can set the codes now.</p>
            @endunless
        </div>
        @forelse ($terminals as $t)
            <div class="flex items-center gap-3">
                <label for="code_{{ $t->id }}" class="body-6 flex-1 text-ink-2">{{ $t->name }}</label>
                <input id="code_{{ $t->id }}" name="codes[{{ $t->id }}]" value="{{ old('codes.'.$t->id, $t->sms_code) }}" maxlength="10" class="input w-28 font-mono uppercase" placeholder="BAY1">
            </div>
        @empty
            <p class="body-6 text-muted">Your TODA has no active terminals.</p>
        @endforelse
        @error('codes')<p class="field-error">{{ $message }}</p>@enderror
        @error('codes.*')<p class="field-error">{{ $message }}</p>@enderror
        @if ($terminals->isNotEmpty())
            <button class="btn-ghost w-full"><i class="ph ph-floppy-disk" aria-hidden="true"></i> Save codes</button>
        @endif
    </form>
    @endif

    <div class="card space-y-2 p-6">
        <h2 class="heading-6 text-ink">TODA hotline</h2>
        <p class="body-6 text-muted">When someone calls, choose <strong>Phoned in</strong>, pin where they are waiting and where they are going, and read the boarding PIN back to them. Their number gets a text with the driver's name and plate.</p>
    </div>
@endsection
