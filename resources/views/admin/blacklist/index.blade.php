@extends('layouts.portal')

@section('title', 'Identity blacklist')
@section('heading', 'Identity blacklist')
@section('breadcrumb', 'Compliance')

@section('content')
    <div class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Blocked identities</h2>
            <p class="caption-5 text-slate-500">Driver registration checks new license and national ID numbers against these SHA-256 hashes. Raw numbers are never stored.</p>
        </div>
        @if ($entries->isEmpty())
            <x-empty-state icon="ph-shield-check" title="No blocked identities" body="Add a license or national ID when a driver is banned for fraud or safety reasons." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">License hash</th><th class="table-head">National ID hash</th><th class="table-head">Reason</th><th class="table-head">Added by</th><th class="table-head">Date</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($entries as $e)
                            <tr>
                                <td class="table-cell font-mono caption-5" title="{{ $e->license_number_hash }}">{{ $e->license_number_hash ? Str::limit($e->license_number_hash, 16, '…') : '—' }}</td>
                                <td class="table-cell font-mono caption-5" title="{{ $e->national_id_hash }}">{{ $e->national_id_hash ? Str::limit($e->national_id_hash, 16, '…') : '—' }}</td>
                                <td class="table-cell max-w-xs">{{ $e->reason }}</td>
                                <td class="table-cell">{{ $e->blacklistedBy?->full_name }}</td>
                                <td class="table-cell caption-5 text-slate-500">{{ $e->created_at->format('M j, Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $entries->links() }}</div>
        @endif
    </div>
@endsection

@section('inspector')
    <form method="POST" action="{{ route('admin.blacklist.store') }}" class="card space-y-4 p-6">
        @csrf
        <h2 class="heading-6 text-brand-navy">Block an identity</h2>
        <x-field name="license_number" label="LTO license number" placeholder="N01-12-345678" autocomplete="off" />
        <x-field name="national_id" label="PhilSys or national ID" autocomplete="off" />
        <div>
            <label for="reason" class="label">Reason</label>
            <textarea id="reason" name="reason" rows="3" required minlength="10" class="input" placeholder="Used a forged MTOP permit during onboarding.">{{ old('reason') }}</textarea>
            @error('reason')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <button class="btn-danger w-full"><i class="ph ph-prohibit" aria-hidden="true"></i> Add to blacklist</button>
        <p class="caption-5 text-slate-500">Numbers are normalised and hashed before saving.</p>
    </form>
@endsection
