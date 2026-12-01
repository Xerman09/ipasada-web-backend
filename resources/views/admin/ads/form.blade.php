@extends('layouts.portal')

@php
    $editing = $campaign->exists;
    $old = fn ($k, $d = null) => old($k, $campaign->{$k} ?? $d);
    $placements = (array) old('placements', $campaign->placements ?? []);
    $todaIds = (array) old('toda_ids', $campaign->toda_ids ?? []);
    $chosenTowns = (array) old('towns', $campaign->towns ?? []);
    $time = fn ($v) => $v ? substr($v, 0, 5) : '';
@endphp
@section('title', $editing ? 'Edit ad campaign' : 'New ad campaign')
@section('heading', $editing ? 'Edit '.$campaign->name : 'New ad campaign')
@section('breadcrumb', 'Advertising')

@section('content')
    @if ($editing && $campaign->needsReapprovalOnEdit())
        <div class="mb-6 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-900">
            <i class="ph-fill ph-info mt-0.5 text-xl" aria-hidden="true"></i>
            <p class="body-6">This ad is {{ strtolower($campaign->stateLabel()) }}. If you change it, it goes back to draft and stops showing until another admin approves the new version.</p>
        </div>
    @endif

    @if ($advertisers->isEmpty())
        <section class="card p-6">
            <x-empty-state icon="ph-storefront" title="Add an advertiser first" body="Every ad belongs to a business. Add one, then come back." />
            <div class="text-center"><a class="btn-primary" href="{{ route('admin.ads.advertisers.index') }}">Add an advertiser</a></div>
        </section>
    @else
    <form method="POST" action="{{ $editing ? route('admin.ads.update', $campaign) : route('admin.ads.store') }}" enctype="multipart/form-data"
          x-data="{
              title: @js($old('title', '')), body: @js($old('body', '')), cta: @js($old('cta_type', 'LINK')),
              image: @js($campaign->imageUrl()), sponsor: '',
              pick(e) { const f = e.target.files[0]; if (f) this.image = URL.createObjectURL(f); },
          }"
          x-init="sponsor = $refs.adv.selectedOptions[0]?.text ?? ''"
          class="grid gap-6 xl:grid-cols-[1fr_360px]">
        @csrf
        @if ($editing) @method('PUT') @endif

        <div class="space-y-6">
            <section class="card space-y-4 p-6">
                <h2 class="heading-6 text-brand-navy">The ad</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="advertiser_id" class="label">Advertiser</label>
                        <select id="advertiser_id" name="advertiser_id" x-ref="adv" @change="sponsor = $event.target.selectedOptions[0]?.text ?? ''" class="input" required>
                            <option value="">Choose a business</option>
                            @foreach ($advertisers as $a)<option value="{{ $a->id }}" @selected($old('advertiser_id') === $a->id)>{{ $a->business_name }}</option>@endforeach
                        </select>
                        @error('advertiser_id')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <x-field name="name" label="Campaign name (only staff see it)" :value="$campaign->name" maxlength="120" required placeholder="Kapehan sa Kanto, December" />
                </div>
                <div>
                    <label for="title" class="label">Headline</label>
                    <input id="title" name="title" x-model="title" maxlength="60" required class="input" placeholder="Free pandesal with any coffee">
                    <p class="caption-5 mt-1 text-slate-500"><span x-text="60 - title.length"></span> characters left.</p>
                    @error('title')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="body" class="label">Short text (optional)</label>
                    <textarea id="body" name="body" x-model="body" rows="2" maxlength="140" class="input" placeholder="Show this in the shop until Dec 31. Near the Poblacion terminal."></textarea>
                    <p class="caption-5 mt-1 text-slate-500"><span x-text="140 - body.length"></span> characters left.</p>
                    @error('body')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="image" class="label">Image</label>
                    <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" @change="pick" class="input">
                    <p class="caption-5 mt-1 text-slate-500">JPG, PNG or WebP, up to 1 MB, at least 600 × 300. A wide 1200 × 600 image works best. {{ $campaign->image_path ? 'Leave empty to keep the current one.' : 'Needed before it can be sent for approval.' }}</p>
                    @error('image')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <fieldset>
                    <legend class="label">Button</legend>
                    <div class="flex flex-wrap gap-4">
                        @foreach (\App\Models\AdCampaign::CTA_TYPES as $k => $label)
                            <label class="body-6 flex items-center gap-2"><input type="radio" name="cta_type" value="{{ $k }}" x-model="cta" class="accent-brand-amber"> {{ $label }}</label>
                        @endforeach
                    </div>
                    <div x-show="cta !== 'NONE'" class="mt-3">
                        <label for="cta_value" class="sr-only">Button target</label>
                        <input id="cta_value" name="cta_value" value="{{ $old('cta_value') }}" maxlength="500" class="input"
                               :placeholder="cta === 'CALL' ? '0917 123 4567' : 'https://www.facebook.com/yourshop'" :required="cta !== 'NONE'">
                        <p class="caption-5 mt-1 text-slate-500" x-text="cta === 'CALL' ? 'Opens the phone dialer with this number.' : 'Opens in the browser. Full https:// links only, no link shorteners.'"></p>
                    </div>
                    @error('cta_value')<p class="field-error">{{ $message }}</p>@enderror
                </fieldset>
            </section>

            <section class="card space-y-4 p-6">
                <h2 class="heading-6 text-brand-navy">Where and who</h2>
                <fieldset>
                    <legend class="label">Spots in the passenger app</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach (\App\Models\AdCampaign::PLACEMENTS as $k => $label)
                            <label class="body-6 flex items-center gap-2"><input type="checkbox" name="placements[]" value="{{ $k }}" class="accent-brand-amber" @checked(in_array($k, $placements, true))> {{ $label }}</label>
                        @endforeach
                    </div>
                    <p class="caption-5 mt-1 text-slate-500">Ads never show during a trip, on the SOS screen, at sign-up, in payment steps or on the terms prompt.</p>
                    @error('placements')<p class="field-error">{{ $message }}</p>@enderror
                </fieldset>
                <div class="grid gap-4 sm:grid-cols-2">
                    <fieldset>
                        <legend class="label">TODAs (optional)</legend>
                        <div class="max-h-44 space-y-1 overflow-y-auto rounded-lg border border-slate-200 p-3">
                            @foreach ($todas as $t)
                                <label class="body-6 flex items-center gap-2"><input type="checkbox" name="toda_ids[]" value="{{ $t->id }}" class="accent-brand-amber" @checked(in_array($t->id, $todaIds, true))> {{ $t->code }} <span class="caption-5 text-slate-500">{{ $t->name }}</span></label>
                            @endforeach
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend class="label">Towns (optional)</legend>
                        <div class="max-h-44 space-y-1 overflow-y-auto rounded-lg border border-slate-200 p-3">
                            @forelse ($towns as $town)
                                <label class="body-6 flex items-center gap-2"><input type="checkbox" name="towns[]" value="{{ $town }}" class="accent-brand-amber" @checked(in_array($town, $chosenTowns, true))> {{ $town }}</label>
                            @empty
                                <p class="caption-5 text-slate-500">No towns yet.</p>
                            @endforelse
                        </div>
                    </fieldset>
                </div>
                <p class="caption-5 text-slate-500">Choose none to show it to all passengers. A passenger sees it when their pickup is in a chosen TODA or town.</p>
            </section>

            <section class="card space-y-4 p-6">
                <h2 class="heading-6 text-brand-navy">When and how often</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="starts_on" label="Start date" type="date" :value="$campaign->starts_on?->toDateString()" required />
                    <x-field name="ends_on" label="End date" type="date" :value="$campaign->ends_on?->toDateString()" required />
                    <x-field name="daily_start_time" label="Daily from (optional)" type="time" :value="$time($campaign->daily_start_time)" />
                    <x-field name="daily_end_time" label="Daily until (optional)" type="time" :value="$time($campaign->daily_end_time)" help="Leave both empty to show all day." />
                    <x-field name="daily_cap" label="Times a passenger sees it per day" type="number" min="1" max="20" :value="$campaign->daily_cap" required help="3 is a good start, so nobody gets tired of it." />
                    <div>
                        <label for="priority" class="label">Priority</label>
                        <select id="priority" name="priority" class="input">
                            @foreach (\App\Models\AdCampaign::PRIORITIES as $k => $label)<option value="{{ $k }}" @selected((int) $old('priority', 2) === $k)>{{ $label }}</option>@endforeach
                        </select>
                        <p class="caption-5 mt-1 text-slate-500">When several ads want the same spot, higher priority goes first.</p>
                    </div>
                </div>
            </section>

            <div class="flex flex-wrap gap-2">
                <button class="btn-primary">{{ $editing ? 'Save changes' : 'Save as draft' }}</button>
                <a href="{{ $editing ? route('admin.ads.show', $campaign) : route('admin.ads.index') }}" class="btn-ghost">Cancel</a>
            </div>
        </div>

        <aside class="h-fit space-y-4 xl:sticky xl:top-24">
            <section class="card p-6">
                <h2 class="heading-6 text-brand-navy">Preview</h2>
                <p class="caption-5 mb-4 text-slate-500">About how it looks in the passenger app.</p>
                <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div class="relative aspect-[2/1] bg-slate-100">
                        <template x-if="image"><img :src="image" alt="" class="h-full w-full object-cover"></template>
                        <span class="caption-3 absolute left-2 top-2 rounded-full bg-white/90 px-2 py-0.5 text-slate-700">Sponsored</span>
                        <span class="absolute right-2 top-2 flex size-6 items-center justify-center rounded-full bg-white/90 text-slate-600"><i class="ph ph-x text-xs" aria-hidden="true"></i></span>
                    </div>
                    <div class="p-3">
                        <p class="caption-5 text-slate-500" x-text="sponsor && sponsor !== 'Choose a business' ? sponsor : 'Advertiser'"></p>
                        <p class="body-4 text-brand-navy" x-text="title || 'Your headline'"></p>
                        <p class="body-6 text-slate-600" x-show="body" x-text="body"></p>
                        <span x-show="cta !== 'NONE'" class="button-sm mt-2 inline-flex rounded-lg bg-brand-amber px-3 py-1.5 text-brand-navy" x-text="cta === 'CALL' ? 'Call now' : 'Learn more'"></span>
                    </div>
                </div>
            </section>
            @include('admin.ads._policy')
        </aside>
    </form>
    @endif
@endsection
