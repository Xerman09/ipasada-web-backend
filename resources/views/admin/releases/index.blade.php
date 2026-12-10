@extends('layouts.portal')

@section('title', 'App releases')
@section('heading', 'App releases')
@section('breadcrumb', 'System')

@section('content')
    <div class="space-y-6">
        @foreach ($apps as $app => $appLabel)
            @php
                $list = $releases->get($app, collect()); $newestLive = $list->firstWhere('is_active', true);
                $versions = $inUse->get($app, collect()); $phonesOn = $versions->pluck('phones', 'version');
            @endphp
            <section class="card overflow-hidden" aria-labelledby="h_{{ $app }}">
                <div class="flex flex-wrap items-start justify-between gap-2 p-6">
                    <div>
                        <h2 id="h_{{ $app }}" class="heading-6 text-ink">{{ $appLabel }}</h2>
                        <p class="caption-5 text-muted">
                            @if ($newestLive)
                                Apps older than {{ $newestLive->version_name }} are offered the update when they open.
                            @else
                                No active release, so this app shows no update popup.
                            @endif
                        </p>
                    </div>
                </div>
                {{-- Phase 32.6: how many phones run each version, to know when an old one can be forced off. --}}
                <div class="border-t border-line-soft px-6 py-4">
                    <p class="caption-4 text-muted">Phones that used this app in the last {{ $activeDays }} days</p>
                    @if ($versions->isEmpty())
                        <p class="body-6 mt-1 text-ink-3">None counted yet. Only app builds made after this change send their version, so older ones are not counted.</p>
                    @else
                        <ul class="mt-2 space-y-1.5">
                            @foreach ($versions as $v)
                                <li class="flex items-center gap-3">
                                    <span class="body-6 w-16 font-semibold text-ink">{{ $v->version }}</span>
                                    <span class="h-2 flex-1 overflow-hidden rounded-full bg-surface-2" aria-hidden="true"><span class="block h-full rounded-full bg-brand-amber" style="width: {{ max(2, $v->share) }}%"></span></span>
                                    <span class="caption-5 w-36 text-right text-muted">{{ number_format($v->phones) }} {{ Str::plural('phone', $v->phones) }} · {{ $v->share }}%</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                @if ($list->isEmpty())
                    <x-empty-state icon="ph-package" title="No releases yet" body="Tagging v1.2.3 in the mobile repo builds both APKs and lists them here. You can also add one by hand." />
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[760px]">
                            <thead class="bg-surface-2"><tr><th class="table-head">Version</th><th class="table-head">Notes</th><th class="table-head">Phones</th><th class="table-head">Status</th><th class="table-head">Forced update</th><th class="table-head">Added</th><th class="table-head"><span class="sr-only">Actions</span></th></tr></thead>
                            <tbody class="divide-y divide-line-soft">
                                @foreach ($list as $r)
                                    <tr @class(['opacity-60' => ! $r->is_active])>
                                        <td class="table-cell">
                                            <a href="{{ $r->apk_download_url }}" class="font-semibold text-ink hover:underline" rel="noopener noreferrer" target="_blank">{{ $r->version_name }}</a>
                                            <div class="caption-5 text-muted">code {{ $r->version_code }}</div>
                                        </td>
                                        <td class="table-cell max-w-xs caption-5 whitespace-pre-line text-ink-3">{{ Str::limit($r->release_notes ?? '—', 160) }}</td>
                                        <td class="table-cell caption-5 text-ink">{{ number_format($phonesOn->get($r->version_name, 0)) }}</td>
                                        <td class="table-cell"><x-status-badge :status="$r->is_active ? 'ACTIVE' : 'INACTIVE'" /></td>
                                        <td class="table-cell">
                                            <form method="POST" action="{{ route('admin.releases.update', $r) }}">
                                                @csrf @method('PATCH')
                                                <input type="hidden" name="is_force_update" value="{{ $r->is_force_update ? 0 : 1 }}">
                                                @if ($r->is_force_update)
                                                    <button class="btn-danger" aria-label="Stop forcing version {{ $r->version_name }}"><i class="ph ph-lock" aria-hidden="true"></i> Forced</button>
                                                @else
                                                    <button class="btn-ghost" aria-label="Force version {{ $r->version_name }}"
                                                            data-confirm="Force everyone on an older version to install {{ $r->version_name }}? Their app is locked until they update."><i class="ph ph-lock-open" aria-hidden="true"></i> Optional</button>
                                                @endif
                                            </form>
                                        </td>
                                        <td class="table-cell caption-5 text-muted">{{ $r->created_at->format('M j, Y') }}</td>
                                        <td class="table-cell text-right">
                                            <form method="POST" action="{{ route('admin.releases.update', $r) }}">
                                                @csrf @method('PATCH')
                                                <input type="hidden" name="is_active" value="{{ $r->is_active ? 0 : 1 }}">
                                                <button class="btn-ghost">{{ $r->is_active ? 'Withdraw' : 'Offer again' }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endforeach
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ route('admin.releases.store') }}" class="card space-y-4 p-6">
        @csrf
        <h2 class="heading-6 text-ink">Add a release by hand</h2>
        <p class="caption-5 text-muted">Only needed when the build workflow did not list it. The APK's version must match.</p>
        <div>
            <label for="app" class="label">App</label>
            <select id="app" name="app" class="input" required>
                @foreach ($apps as $value => $label)
                    <option value="{{ $value }}" @selected(old('app') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <x-field name="tag" label="Version" required placeholder="1.2.3" help="Version code is worked out from it: 1.2.3 is 10203." />
        <x-field name="apk_download_url" label="APK download link" type="url" required placeholder="https://github.com/…/itrike-rider-v1.2.3.apk" />
        <div>
            <label for="release_notes" class="label">What's new (optional)</label>
            <textarea id="release_notes" name="release_notes" rows="3" maxlength="5000" class="input">{{ old('release_notes') }}</textarea>
            @error('release_notes')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <label class="body-6 flex items-center gap-2 text-ink-2">
            <input type="checkbox" name="is_force_update" value="1" class="size-4 accent-brand-amber" @checked(old('is_force_update'))> Forced update (security or compliance fix)
        </label>
        <button class="btn-primary w-full"><i class="ph ph-plus" aria-hidden="true"></i> Add release</button>
    </form>
@endsection
