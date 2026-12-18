<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Toda;
use App\Models\Town;
use App\Models\User;
use App\Services\ActivityLoggerService;
use App\Support\StaffAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Portal accounts (ADMIN, TODA_PRESIDENT, LGU). Drivers and passengers register through the app.
 * Phase 25: only a super admin creates LGU accounts, each fixed to one town.
 */
class UserManagementController extends Controller
{
    public function index(Request $request): View
    {
        $role = $request->query('role');

        $users = User::with(['toda:id,code', 'assignedTowns:id,name'])
            ->when($role, fn ($q) => $q->where('role', $role))
            ->orderBy('role')
            ->orderBy('full_name')
            ->paginate(25)
            ->withQueryString();

        return view('admin.users.index', ['users' => $users, 'role' => $role, 'roles' => UserRole::cases()]);
    }

    public function create(Request $request): View
    {
        return view('admin.users.form', ['user' => new User(['role' => UserRole::TODA_PRESIDENT, 'is_active' => true]), 'roles' => $this->assignableRoles($request), 'canSetStaffRole' => $request->user()->hasRole('SUPER_ADMIN'), 'towns' => $this->towns(), 'townRecords' => Town::orderBy('name')->get(['id', 'name'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->withStaffRole($request, $request->validate($this->rules($request)));

        $towns = $this->pullTowns($request, $data);
        $user = User::create([...$data, 'phone_verified_at' => now(), 'is_active' => true]);
        $this->syncTowns($request, $user, $towns);

        return redirect()->route('admin.users.index')->with('status', "{$user->full_name} can now sign in to the portal.");
    }

    public function edit(Request $request, User $user): View
    {
        abort_unless($user->hasRole('ADMIN', 'TODA_PRESIDENT', 'LGU'), 403, 'Only portal accounts are edited here.');
        abort_if($user->hasRole('ADMIN', 'LGU') && ! $request->user()->hasRole('SUPER_ADMIN'), 403, 'Only a super admin can change an admin or LGU account.');

        return view('admin.users.form', ['user' => $user, 'roles' => $this->assignableRoles($request), 'canSetStaffRole' => $request->user()->hasRole('SUPER_ADMIN'), 'towns' => $this->towns(), 'townRecords' => Town::orderBy('name')->get(['id', 'name'])]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->hasRole('ADMIN', 'TODA_PRESIDENT', 'LGU'), 403, 'Only portal accounts are edited here.');
        abort_if($user->hasRole('ADMIN', 'LGU') && ! $request->user()->hasRole('SUPER_ADMIN'), 403, 'Only a super admin can change an admin or LGU account.');

        $data = $this->withStaffRole($request, $request->validate($this->rules($request, $user)));
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }
        $data['is_active'] = $request->boolean('is_active');

        $towns = $this->pullTowns($request, $data);
        $user->update($data);
        $this->syncTowns($request, $user, $towns);

        return redirect()->route('admin.users.index')->with('status', "{$user->full_name} was updated.");
    }

    /**
     * Phase 41: flag a demo driver or passenger account for App Store / Google Play review.
     * A flagged account signs in on a new phone without the texted code (reviewers abroad
     * cannot receive a PH SMS). Never for portal accounts.
     */
    public function storeReviewer(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->hasRole(UserRole::DRIVER, UserRole::PASSENGER), 403, 'Only driver and passenger accounts can be store reviewer accounts.');
        $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = $request->boolean('enabled');

        $before = (bool) $user->is_store_reviewer;
        if ($before !== $enabled) {
            // Not fillable on purpose: only this action sets it. The audit observer records the change too.
            $user->forceFill(['is_store_reviewer' => $enabled])->save();
            app(ActivityLoggerService::class)->log($enabled ? 'store_reviewer_flagged' : 'store_reviewer_unflagged', $user, ['is_store_reviewer' => $before], ['is_store_reviewer' => $enabled]);
        }

        return back()->with('status', $enabled
            ? "{$user->full_name} is a store reviewer account: it signs in without the texted code. Turn this off after the app is approved."
            : "{$user->full_name} is a normal account again: a new phone needs the texted code.");
    }

    private function rules(Request $request, ?User $user = null): array
    {
        return [
            'full_name' => ['required', 'string', 'max:150'],
            'phone_number' => ['required', 'regex:/^\+639\d{9}$/', Rule::unique('users', 'phone_number')->ignore($user?->id)],
            'email' => ['nullable', 'email', 'max:255'],
            'role' => ['required', Rule::in(array_map(fn ($r) => $r->value, $this->assignableRoles($request)))],
            'password' => [$user ? 'nullable' : 'required', 'confirmed', Password::min(10)->letters()->numbers()],
            'staff_role' => ['nullable', Rule::in(array_keys(StaffAccess::ROLES))],
            'lgu_municipality' => ['nullable', 'required_if:role,'.UserRole::LGU->value, Rule::in($this->towns()->all())],
            'admin_towns' => ['nullable', 'array'],
            'admin_towns.*' => ['uuid', Rule::exists('towns', 'id')->where('is_delete', 0)],
        ];
    }

    /** Only a super admin sets staff roles, and only admins have one. */
    private function withStaffRole(Request $request, array $data): array
    {
        if (! $request->user()->hasRole('SUPER_ADMIN')) {
            unset($data['staff_role'], $data['lgu_municipality']);

            return $data;
        }
        $data['staff_role'] = ($data['role'] ?? null) === UserRole::ADMIN->value ? ($data['staff_role'] ?? null) : null;
        $data['lgu_municipality'] = ($data['role'] ?? null) === UserRole::LGU->value ? ($data['lgu_municipality'] ?? null) : null;

        return $data;
    }

    /** @return list<string>|null the towns ticked, or null when this request may not set them */
    private function pullTowns(Request $request, array &$data): ?array
    {
        $towns = $data['admin_towns'] ?? [];
        unset($data['admin_towns']);

        return $request->user()->hasRole('SUPER_ADMIN') ? array_values($towns) : null;
    }

    /** Admins per town: only a super admin sets them, and only admins keep them. */
    private function syncTowns(Request $request, User $user, ?array $towns): void
    {
        if ($towns === null) {
            return;
        }
        $ids = $user->hasRole('ADMIN') ? $towns : [];
        $before = $user->assignedTowns()->pluck('towns.id')->sort()->values()->all();
        $user->assignedTowns()->syncWithPivotValues($ids, ['created_at' => now()]);
        $after = collect($ids)->sort()->values()->all();
        if ($before !== $after) {
            app(ActivityLoggerService::class)->log('admin_towns_changed', $user, ['towns' => $before], ['towns' => $after]);
        }
        $user->unsetRelation('assignedTowns');
    }

    /** Only a SUPER_ADMIN may create other admins. */
    private function assignableRoles(Request $request): array
    {
        return $request->user()->hasRole('SUPER_ADMIN')
            ? [UserRole::ADMIN, UserRole::TODA_PRESIDENT, UserRole::LGU]
            : [UserRole::TODA_PRESIDENT];
    }

    /** Towns that have a TODA, for LGU accounts. */
    private function towns()
    {
        return Town::names();
    }
}
