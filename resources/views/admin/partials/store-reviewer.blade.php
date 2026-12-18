{{-- Phase 41: flag a demo account for App Store / Google Play review. Expects $account (a DRIVER or PASSENGER user). --}}
@if (\App\Support\StaffAccess::allows(auth()->user(), 'admin.users.store-reviewer'))
    <form method="POST" action="{{ route('admin.users.store-reviewer', $account) }}" class="card space-y-4 p-6">
        @csrf
        <input type="hidden" name="enabled" value="{{ $account->is_store_reviewer ? 0 : 1 }}">
        <h2 class="heading-6 text-ink">Store reviewer: signs in without the texted code</h2>
        <p class="caption-5 text-muted">
            @if ($account->is_store_reviewer)
                <span class="text-brand-crimson">On.</span> This account signs in on any phone with its number and password alone. Turn it off once the App Store and Google Play have approved the app.
            @else
                Off. For an App Store or Google Play reviewer abroad, who cannot get a PH text. Use only a demo account, never a real person's.
            @endif
        </p>
        @if ($account->is_store_reviewer)
            <button class="btn-ghost w-full"><i class="ph ph-shield-check" aria-hidden="true"></i> Turn off store reviewer</button>
        @else
            <button class="btn-primary w-full"><i class="ph ph-storefront" aria-hidden="true"></i> Make this a store reviewer account</button>
        @endif
    </form>
@endif
