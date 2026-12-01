@extends('layouts.portal')

@php $e = $editing; @endphp
@section('title', 'Advertisers')
@section('heading', 'Advertisers')
@section('breadcrumb', 'Advertising')
@section('actions')
    <a href="{{ route('admin.ads.index') }}" class="btn-ghost"><i class="ph ph-image-square" aria-hidden="true"></i> Ad campaigns</a>
@endsection

@section('content')
    <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
        <section class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-brand-navy">Businesses</h2>
                <p class="caption-5 text-slate-500">Outside businesses that advertise to passengers. Turning one off stops all its ads.</p>
            </div>
            @if ($advertisers->isEmpty())
                <x-empty-state icon="ph-storefront" title="No advertisers yet" body="Add the first business on the right." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[680px]">
                        <thead class="bg-slate-50"><tr><th class="table-head">Business</th><th class="table-head">Contact</th><th class="table-head">Campaigns</th><th class="table-head"></th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($advertisers as $a)
                                <tr @class(['bg-amber-50/50' => $e?->id === $a->id])>
                                    <td class="table-cell">
                                        <span class="body-5 text-brand-navy">{{ $a->business_name }}</span>
                                        @unless ($a->is_active)<span class="caption-3 ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-slate-600">Off</span>@endunless
                                        @if ($a->notes)<span class="caption-5 block max-w-[280px] truncate text-slate-500">{{ $a->notes }}</span>@endif
                                    </td>
                                    <td class="table-cell body-6">{{ $a->contact_person }}<span class="caption-5 block text-slate-500">{{ collect([$a->phone, $a->email])->filter()->implode(' · ') }}</span></td>
                                    <td class="table-cell body-6"><a class="underline" href="{{ route('admin.ads.index', ['tab' => 'LIVE', 'advertiser' => $a->id]) }}">{{ $a->live_count }} live</a><span class="caption-5 block text-slate-500">{{ $a->campaigns_count }} in all</span></td>
                                    <td class="table-cell text-right whitespace-nowrap">
                                        <a href="{{ route('admin.ads.advertisers.index', ['edit' => $a->id]) }}" class="btn-ghost">Edit</a>
                                        @if ($a->is_active)<a href="{{ route('admin.ads.create', ['advertiser' => $a->id]) }}" class="btn-ghost">New ad</a>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="p-4">{{ $advertisers->links() }}</div>
            @endif
        </section>

        <section class="card h-fit p-6">
            <h2 class="heading-6 text-brand-navy">{{ $e ? 'Edit '.$e->business_name : 'Add an advertiser' }}</h2>
            <form method="POST" action="{{ $e ? route('admin.ads.advertisers.update', $e) : route('admin.ads.advertisers.store') }}" class="mt-4 space-y-4">
                @csrf
                @if ($e) @method('PUT') @endif
                <x-field name="business_name" label="Business name" :value="$e?->business_name" maxlength="120" required />
                <x-field name="contact_person" label="Contact person" :value="$e?->contact_person" maxlength="120" />
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1">
                    <x-field name="phone" label="Phone" type="tel" :value="$e?->phone" placeholder="0917 123 4567" />
                    <x-field name="email" label="Email" type="email" :value="$e?->email" maxlength="150" />
                </div>
                <div>
                    <label for="notes" class="label">Notes (optional)</label>
                    <textarea id="notes" name="notes" rows="3" maxlength="1000" class="input" placeholder="Agreement, DTI permit number, how they pay.">{{ old('notes', $e?->notes) }}</textarea>
                </div>
                @if ($e)
                    <label class="body-6 flex items-start gap-2"><input type="checkbox" name="is_active" value="1" class="mt-1 accent-brand-amber" @checked(old('is_active', $e->is_active))>
                        <span>Active<span class="caption-5 block text-slate-500">Turn off to stop all of this business’s ads at once.</span></span></label>
                @endif
                <div class="flex gap-2">
                    <button class="btn-primary flex-1">{{ $e ? 'Save' : 'Add advertiser' }}</button>
                    @if ($e)<a href="{{ route('admin.ads.advertisers.index') }}" class="btn-ghost">Cancel</a>@endif
                </div>
            </form>
        </section>
    </div>
@endsection
