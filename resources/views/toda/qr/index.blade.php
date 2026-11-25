@extends('layouts.portal')

@section('title', 'Destination QR codes')
@section('heading', 'Destination QR codes')
@section('breadcrumb', $currentToda->name)

@section('content')
    <div class="card overflow-hidden">
        @if ($codes->isEmpty())
            <x-empty-state icon="ph-qr-code" title="No QR posters yet" body="Create a poster for a popular landmark so passengers can scan it and book without typing an address." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($codes as $qr)
                    <li class="flex flex-wrap items-center gap-4 p-6">
                        <span class="flex size-12 items-center justify-center rounded-xl {{ $qr->qr_type === 'TERMINAL_CHECKIN' ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800' }}">
                            <i class="ph {{ $qr->qr_type === 'TERMINAL_CHECKIN' ? 'ph-map-pin-area' : 'ph-flag' }} text-2xl" aria-hidden="true"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="title-3 text-brand-navy">{{ $qr->landmark_name }}</p>
                            <p class="caption-5 text-slate-500">
                                {{ $qr->qr_type === 'TERMINAL_CHECKIN' ? 'Terminal check-in · '.$qr->terminal?->name : 'Destination landmark' }}
                                @if ($qr->fixed_fare) · fixed fare ₱{{ number_format($qr->fixed_fare, 2) }} @endif
                                · created {{ $qr->created_at->format('M j, Y') }}
                            </p>
                        </div>
                        <a href="{{ route('toda.qr.poster', $qr) }}" target="_blank" rel="noopener" class="btn-ghost"><i class="ph ph-printer" aria-hidden="true"></i> Print poster</a>
                        <form method="POST" action="{{ route('toda.qr.destroy', $qr) }}" x-data @submit="if (!confirm('Retire this QR code? Printed posters stop working.')) $event.preventDefault()">@csrf @method('DELETE')
                            <button class="btn-ghost px-2 text-brand-crimson" title="Retire"><i class="ph ph-trash" aria-hidden="true"></i><span class="sr-only">Retire</span></button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection

@section('inspector')
    @php $first = $terminals->first(); @endphp
    <form method="POST" action="{{ route('toda.qr.store') }}" class="card space-y-4 p-6"
          x-data="{ type: @js(old('qr_type', 'DESTINATION_LANDMARK')) }">
        @csrf
        <h2 class="heading-6 text-brand-navy">New QR poster</h2>
        <fieldset>
            <legend class="label">Poster type</legend>
            <div class="grid grid-cols-2 gap-2">
                @foreach (['DESTINATION_LANDMARK' => 'Landmark', 'TERMINAL_CHECKIN' => 'Terminal check-in'] as $v => $l)
                    <label class="button-sm flex cursor-pointer items-center justify-center rounded-lg border px-3 py-2 transition duration-300 ease-brand"
                           :class="type === @js($v) ? 'border-brand-navy bg-brand-navy text-white' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-100'">
                        <input type="radio" name="qr_type" value="{{ $v }}" x-model="type" class="sr-only">{{ $l }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        <x-field name="landmark_name" label="Name on the poster" required maxlength="150" placeholder="San Pablo City Hall" />

        <div x-show="type === 'TERMINAL_CHECKIN'" x-cloak>
            <label for="terminal_id" class="label">Terminal</label>
            <select id="terminal_id" name="terminal_id" class="input">
                @foreach ($terminals as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach
            </select>
            <p class="caption-5 mt-1 text-slate-500">Drivers scan this when indoor GPS drifts outside the geofence.</p>
        </div>

        <div x-show="type === 'DESTINATION_LANDMARK'" x-data="pointPicker({ lat: @js(old('latitude') ? (float) old('latitude') : null), lng: @js(old('longitude') ? (float) old('longitude') : null), radius: 25, context: @js($first ? [[$first->location->latitude, $first->location->longitude]] : []) })">
            <p class="label">Landmark location</p>
            <div x-ref="map" class="h-56 w-full overflow-hidden rounded-xl bg-slate-100" role="application" aria-label="Click to place the landmark"></div>
            <input type="hidden" name="latitude" :value="lat"><input type="hidden" name="longitude" :value="lng">
            <p class="caption-5 mt-1" :class="lat ? 'text-slate-500' : 'text-amber-700'" x-text="lat ? lat.toFixed(5) + ', ' + lng.toFixed(5) : 'Click the map to place the landmark.'"></p>
            @error('latitude')<p class="field-error">{{ $message }}</p>@enderror
        </div>

        <x-field name="fixed_fare" label="Fixed fare (₱, optional)" type="number" step="0.25" min="0" help="Leave empty to use the distance based fare." />
        <button class="btn-primary w-full"><i class="ph ph-qr-code" aria-hidden="true"></i> Generate QR code</button>
    </form>
@endsection

