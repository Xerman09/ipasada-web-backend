@extends('layouts.portal')

@php $editing = $user->exists; @endphp
@section('title', $editing ? 'Edit account' : 'Add portal account')
@section('heading', $editing ? 'Edit '.$user->full_name : 'Add portal account')
@section('breadcrumb')<a href="{{ route('admin.users.index') }}" class="hover:underline">Accounts</a>@endsection

@section('content')
<form method="POST" action="{{ $editing ? route('admin.users.update', $user) : route('admin.users.store') }}" class="card max-w-2xl space-y-4 p-6">
    @csrf
    @if ($editing) @method('PUT') @endif
    <x-field name="full_name" label="Full name" :value="$user->full_name" required maxlength="150" placeholder="Rodel Macaraeg" />
    <div class="grid gap-4 sm:grid-cols-2">
        <x-field name="phone_number" label="Mobile number" type="tel" :value="$user->phone_number ?? '+639'" required pattern="\+639\d{9}" help="Used to sign in. Format +639XXXXXXXXX." />
        <x-field name="email" label="Email (optional)" type="email" :value="$user->email" />
    </div>
    <div>
        <label for="role" class="label">Role</label>
        <select id="role" name="role" class="input" required>
            @foreach ($roles as $r)
                <option value="{{ $r->value }}" @selected(old('role', $user->role?->value) === $r->value)>{{ ucwords(strtolower(str_replace('_', ' ', $r->value))) }}</option>
            @endforeach
        </select>
        <p class="caption-5 mt-1 text-slate-500">Attach a TODA president to their TODA from the TODA edit page. An LGU account reads every TODA in its town and changes nothing.</p>
    </div>
    @if ($canSetStaffRole)
        <div>
            <label for="lgu_municipality" class="label">Town (LGU accounts only)</label>
            <select id="lgu_municipality" name="lgu_municipality" class="input">
                <option value="">Not an LGU account</option>
                @foreach ($towns as $t)
                    <option value="{{ $t }}" @selected(old('lgu_municipality', $user->lgu_municipality) === $t)>{{ $t }}</option>
                @endforeach
            </select>
            @error('lgu_municipality')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif
    @if ($canSetStaffRole)
        <fieldset>
            <legend class="label">Staff role (admins only)</legend>
            <div class="space-y-2">
                <label class="flex items-start gap-2"><input type="radio" name="staff_role" value="" class="mt-1 accent-brand-amber" @checked(! old('staff_role', $user->staff_role))>
                    <span><span class="body-5 text-brand-navy">General admin</span><span class="caption-5 block text-slate-500">Every admin page.</span></span></label>
                @foreach (\App\Support\StaffAccess::ROLES as $key => $label)
                    <label class="flex items-start gap-2"><input type="radio" name="staff_role" value="{{ $key }}" class="mt-1 accent-brand-amber" @checked(old('staff_role', $user->staff_role) === $key)>
                        <span><span class="body-5 text-brand-navy">{{ $label }}</span><span class="caption-5 block text-slate-500">{{ \App\Support\StaffAccess::DESCRIPTIONS[$key] }}</span></span></label>
                @endforeach
            </div>
            <p class="caption-5 mt-1 text-slate-500">Ignored for TODA presidents. Portal accounts, configuration and app releases stay with general admins and super admins.</p>
        </fieldset>
        <fieldset>
            <legend class="label">Towns this admin looks after (admins only)</legend>
            @php $picked = collect(old('admin_towns', $user->exists ? $user->assignedTowns->pluck('id')->all() : [])); @endphp
            <div class="flex flex-wrap gap-x-4 gap-y-2">
                @foreach ($townRecords as $t)
                    <label class="body-6 flex items-center gap-1.5"><input type="checkbox" name="admin_towns[]" value="{{ $t->id }}" class="accent-brand-amber" @checked($picked->contains($t->id))> {{ $t->name }}</label>
                @endforeach
            </div>
            <p class="caption-5 mt-1 text-slate-500">Leave all unticked for every town. With towns ticked, the admin only sees TODAs, terminals, drivers, rides, SOS alerts, ordinances and roads in those towns, and cannot add towns.</p>
        </fieldset>
    @endif
    <div class="grid gap-4 sm:grid-cols-2">
        <x-field name="password" label="{{ $editing ? 'New password (optional)' : 'Password' }}" type="password" autocomplete="new-password" :required="! $editing" help="At least 10 characters with letters and numbers." />
        <x-field name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" :required="! $editing" />
    </div>
    @if ($editing)
        <label class="body-6 flex items-center gap-2 text-slate-700">
            <input type="checkbox" name="is_active" value="1" class="size-4 accent-brand-amber" @checked(old('is_active', $user->is_active))> Account can sign in
        </label>
    @endif
    <div class="flex flex-wrap gap-2 pt-2">
        <button type="submit" class="btn-primary">{{ $editing ? 'Save changes' : 'Create account' }}</button>
        <a href="{{ route('admin.users.index') }}" class="btn-ghost">Cancel</a>
    </div>
</form>
@endsection
