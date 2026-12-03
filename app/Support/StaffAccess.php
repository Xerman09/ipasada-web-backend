<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Which admin pages each staff role may open. A SUPER_ADMIN, and an ADMIN without a staff role
 * (a general admin), open every admin page; an ADMIN with a staff role only opens that role's
 * pages. Patterns are route names under "admin.". The same map hides menu items.
 */
final class StaffAccess
{
    public const ROLES = [
        'SUPPORT' => 'Support agent',
        'FINANCE' => 'Finance',
        'COMPLIANCE' => 'Compliance',
        'MARKETING' => 'Marketing',
    ];

    public const DESCRIPTIONS = [
        'SUPPORT' => 'Support inbox, lost and found, passengers, rides, ratings, SOS, live map and announcements.',
        'FINANCE' => 'Earnings, demand reports, fare changes, driver bonuses, promo codes, wallet adjustments and refunds, rides and passengers.',
        'COMPLIANCE' => 'Driver approvals and discipline, renewals, discount checks, fraud flags, blacklist, privacy, TODAs, terminals and the audit trail.',
        'MARKETING' => 'Advertisers and ad campaigns, including approving another admin’s ads, and promo codes.',
    ];

    private const PAGES = [
        'SUPPORT' => [
            'admin.support.*', 'admin.lost-items.*', 'admin.passengers.*', 'admin.rides.index', 'admin.rides.show',
            'admin.ratings.*', 'admin.sos.*', 'admin.live-map.*', 'admin.announcements.*',
        ],
        'FINANCE' => [
            'admin.earnings.*', 'admin.reports.*', 'admin.fare-changes.*', 'admin.adjustments.*', 'admin.incentives.*', 'admin.promos.*', 'admin.rides.*',
            'admin.passengers.index', 'admin.passengers.show', 'admin.passengers.settle-penalty',
        ],
        'COMPLIANCE' => [
            'admin.drivers.*', 'admin.conduct.*', 'admin.renewals.*', 'admin.discounts.*', 'admin.blacklist.*', 'admin.fraud.*',
            'admin.audit.*', 'admin.privacy.*', 'admin.toda-applications.*', 'admin.todas.*', 'admin.terminals.*', 'admin.rides.index', 'admin.rides.show',
        ],
        'MARKETING' => ['admin.ads.*', 'admin.promos.*'],
    ];

    public static function allows(?User $user, string $routeName): bool
    {
        if (! $user || ! $user->isAdmin()) {
            return false;
        }
        if (! str_starts_with($routeName, 'admin.') || $user->hasRole('SUPER_ADMIN') || ! $user->staff_role) {
            return true;
        }

        return Str::is(self::PAGES[$user->staff_role] ?? [], $routeName);
    }

    public static function label(User $user): string
    {
        if ($user->hasRole('ADMIN') && $user->staff_role) {
            return self::ROLES[$user->staff_role] ?? 'Admin';
        }

        return ucwords(strtolower(str_replace('_', ' ', $user->role->value)));
    }
}
