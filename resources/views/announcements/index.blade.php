@extends('layouts.portal')

@php
    $statusBadge = ['LIVE' => 'ACTIVE', 'SCHEDULED' => 'PENDING', 'ENDED' => 'INACTIVE'];
    $statusLabel = ['LIVE' => 'Live', 'SCHEDULED' => 'Scheduled', 'ENDED' => 'Ended'];
@endphp
@section('title', 'Announcements')
@section('heading', 'Announcements')
@section('breadcrumb', $isAdmin ? 'Overview' : 'My TODA')

@section('content')
    <div class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">{{ $isAdmin ? 'Banners in the apps' : 'Messages to your drivers' }}</h2>
            <p class="caption-5 text-slate-500">
                {{ $isAdmin ? 'Shown as a banner in the passenger and rider apps until they end or each person dismisses them. Promos only reach passengers who turned promos on.' : 'Shown as a banner in your drivers’ rider app until it ends or they dismiss it.' }}
            </p>
        </div>
        @if ($announcements->isEmpty())
            <x-empty-state icon="ph-megaphone" title="No announcements yet" body="Write one on the right." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($announcements as $a)
                    @php $st = $a->status(); @endphp
                    <li class="flex flex-wrap items-start gap-4 px-6 py-4">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="title-4 text-brand-navy">{{ $a->title }}</p>
                                <span class="caption-3 rounded-full px-2 py-0.5 {{ $st === 'LIVE' ? 'bg-emerald-100 text-emerald-800' : ($st === 'SCHEDULED' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700') }}">{{ $statusLabel[$st] }}</span>
                                @if ($a->kind === 'PROMO')<span class="caption-3 rounded-full bg-sky-100 px-2 py-0.5 text-sky-800">Promo</span>@endif
                            </div>
                            <p class="body-6 mt-1 whitespace-pre-line text-slate-600">{{ $a->body }}</p>
                            <p class="caption-5 mt-1 text-slate-500">
                                To {{ $a->toda ? $a->toda->code.' drivers' : strtolower(\App\Models\Announcement::AUDIENCES[$a->audience]) }}
                                · {{ $a->starts_at->timezone('Asia/Manila')->format('M j, g:i A') }}{{ $a->ends_at ? ' to '.$a->ends_at->timezone('Asia/Manila')->format('M j, g:i A') : ', no end date' }}
                                · {{ number_format($service->recipients($a)->count()) }} people
                                @if ($a->send_push) · push {{ $a->pushed_at ? 'sent to '.($a->push_count ?? 0).' phones' : 'waiting for the start' }} @endif
                                · by {{ $a->creator?->full_name ?? 'staff' }}
                            </p>
                        </div>
                        @if ($st !== 'ENDED')
                            <form method="POST" action="{{ route($routes.'.end', $a) }}">
                                @csrf
                                <button class="btn-ghost">End now</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="p-4">{{ $announcements->links() }}</div>
        @endif
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ route($routes.'.store') }}" class="card space-y-4 p-6">
        @csrf
        <h2 class="heading-6 text-brand-navy">New announcement</h2>
        <x-field name="title" label="Title" maxlength="80" required placeholder="Road closure on Rizal Avenue" />
        <div>
            <label for="body" class="label">Message</label>
            <textarea id="body" name="body" rows="4" required maxlength="600" class="input" placeholder="Rizal Ave is closed for the fiesta from 2 to 6 PM. Use the Mabini Street route.">{{ old('body') }}</textarea>
            @error('body')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        @if ($isAdmin)
            <div>
                <label for="audience" class="label">Send to</label>
                <select id="audience" name="audience" class="input">
                    @foreach (\App\Models\Announcement::AUDIENCES as $k => $v)<option value="{{ $k }}" @selected(old('audience') === $k)>{{ $v }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="toda_id" class="label">Only one TODA’s drivers (optional)</label>
                <select id="toda_id" name="toda_id" class="input">
                    <option value="">All TODAs</option>
                    @foreach ($todas as $t)<option value="{{ $t->id }}" @selected(old('toda_id') === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
                </select>
                @error('toda_id')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="kind" class="label">Type</label>
                <select id="kind" name="kind" class="input">
                    <option value="INFO" @selected(old('kind') !== 'PROMO')>Information</option>
                    <option value="PROMO" @selected(old('kind') === 'PROMO')>Promo (passengers who opted in)</option>
                </select>
                @error('kind')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @else
            <p class="caption-5 text-slate-500">Goes to your TODA’s drivers.</p>
        @endif
        <x-field name="starts_at" label="Starts (optional, Philippine time)" type="datetime-local" help="Leave empty to start now." />
        <x-field name="ends_at" label="Ends (optional)" type="datetime-local" help="Leave empty to keep it until you end it." />
        <label class="flex items-start gap-2">
            <input type="checkbox" name="send_push" value="1" class="mt-1" @checked(old('send_push'))>
            <span class="body-6 text-slate-700">Also send a push notification when it starts</span>
        </label>
        <button class="btn-primary w-full"><i class="ph ph-megaphone" aria-hidden="true"></i> Publish</button>
    </form>
@endsection
