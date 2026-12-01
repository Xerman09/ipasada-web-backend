<?php

namespace App\Services;

use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Which of a driver's papers have expired, shared by the nightly expiry check
 * (CheckDocumentExpiries), the expiry reminders and the renewal review. A document is valid
 * through its printed expiry date. A renewal an admin hasn't approved yet doesn't count.
 */
class DriverComplianceService
{
    /** Document types a driver must keep current. Selfies and discount IDs are not compliance items. */
    public const COMPLIANCE_DOCUMENTS = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR', 'TODA_ENDORSEMENT'];

    /** Papers a working driver can renew from the app (the ones with a printed expiry date). */
    public const RENEWABLE = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE'];

    public const LABELS = [
        'LTO_LICENSE' => 'driver\'s license',
        'NBI_CLEARANCE' => 'NBI clearance',
        'MTOP_FRANCHISE' => 'MTOP franchise',
        'VEHICLE_OR' => 'vehicle OR',
        'VEHICLE_CR' => 'vehicle CR',
        'TODA_ENDORSEMENT' => 'TODA endorsement',
    ];

    /**
     * Each paper's current expiry date: the license and MTOP from the profile and vehicle, the
     * rest from the newest counted copy (a renewal counts only once it is approved).
     *
     * @return array<string, Carbon> keyed by document type
     */
    public function expiryDates(DriverProfile $profile): array
    {
        $dates = [];
        if ($profile->license_expiration_date) {
            $dates['LTO_LICENSE'] = Carbon::parse($profile->license_expiration_date);
        }

        /** @var Collection<string, Carbon> $latestByType */
        $latestByType = DriverDocument::where('driver_id', $profile->user_id)
            ->whereIn('document_type', self::COMPLIANCE_DOCUMENTS)->whereNotNull('expiration_date')
            ->where(fn ($q) => $q->where('is_renewal', false)->orWhere('is_verified', true))
            ->get(['document_type', 'expiration_date'])
            ->groupBy('document_type')->map(fn ($docs) => $docs->max('expiration_date'));
        foreach ($latestByType as $type => $expiresOn) {
            // The license counts as expired if either the profile date or the newest counted
            // copy has passed; approving a renewal updates both.
            $dates[$type] = isset($dates[$type]) ? min($dates[$type], Carbon::parse($expiresOn)) : Carbon::parse($expiresOn);
        }

        $mtop = Vehicle::where('driver_id', $profile->user_id)->where('is_active', true)->min('mtop_expiration_date');
        if ($mtop) {
            $dates['MTOP_FRANCHISE'] = isset($dates['MTOP_FRANCHISE']) ? min($dates['MTOP_FRANCHISE'], Carbon::parse($mtop)) : Carbon::parse($mtop);
        }

        return $dates;
    }

    /** @return array{0: bool, 1: list<string>} whether the license itself expired, and every expired item */
    public function expiredItems(DriverProfile $profile, ?Carbon $today = null): array
    {
        $today ??= Carbon::today();
        $reasons = [];
        $licenseExpired = false;

        foreach ($this->expiryDates($profile) as $type => $expiresOn) {
            if ($expiresOn->gte($today)) {
                continue;
            }
            $licenseExpired = $licenseExpired || $type === 'LTO_LICENSE';
            $reasons[] = self::LABELS[$type].' expired on '.$expiresOn->toDateString();
        }

        return [$licenseExpired, $reasons];
    }

    /**
     * Lifts a hold the nightly check set once nothing has expired any more. A hold an admin set
     * (compliance_hold false) is left alone. Returns true when the driver can work again.
     */
    public function liftHoldIfClear(DriverProfile $profile): bool
    {
        if (! $profile->compliance_hold || ! in_array($profile->verification_status, ['SUSPENDED', 'EXPIRED'], true)) {
            return false;
        }
        if ($this->expiredItems($profile->fresh())[1] !== []) {
            return false;
        }
        // Papers are fine now, but a conduct suspension still holds the driver (DriverConductService).
        if ($profile->conduct_hold) {
            $profile->update(['compliance_hold' => false, 'verification_status' => 'SUSPENDED']);

            return false;
        }
        $profile->update(['verification_status' => 'APPROVED', 'compliance_hold' => false]);

        return true;
    }
}
