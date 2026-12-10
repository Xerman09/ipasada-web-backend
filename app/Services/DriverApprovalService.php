<?php

namespace App\Services;

use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverWallet;
use App\Support\Text;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Gate 6: admin final approval and 5-minute document links, shared by the web
 * portal and the API (Task 3.4).
 */
class DriverApprovalService
{
    public const LINK_TTL_SECONDS = 300;

    /** ENDORSED_BY_TODA is the normal case; SUSPENDED and EXPIRED drivers are reinstated after renewing. */
    public const APPROVABLE = ['ENDORSED_BY_TODA', 'SUSPENDED', 'EXPIRED'];

    /** An admin can send back an application that is still in review. */
    public const REJECTABLE = ['SUBMITTED', 'ENDORSED_BY_TODA'];

    /** The queue's selfie check compares against this photo, so an approved driver without it could never work. */
    public const NEEDS_VERIFIED_LICENSE = "Verify the driver's LTO license photo first. Their selfie is checked against it before they can join a queue.";

    public function __construct(
        private readonly ActivityLoggerService $logger,
        private readonly PushNotificationService $push,
    ) {}

    /** @return array{url: string, expires_at: CarbonInterface} and records who opened which document */
    public function documentLink(DriverDocument $document): array
    {
        $expiresAt = now()->addSeconds(self::LINK_TTL_SECONDS);

        $this->logger->log('driver_document_viewed', $document, null, [
            'document_type' => $document->document_type,
            'driver_id' => $document->driver_id,
            'link_expires_at' => $expiresAt->toIso8601String(),
        ]);

        return ['url' => Storage::disk('private_vault')->temporaryUrl($document->file_path, $expiresAt), 'expires_at' => $expiresAt];
    }

    /** Needs a verified LTO license photo. Sets APPROVED, stamps the TODA membership and opens a ₱0.00 credit wallet. */
    public function approve(DriverProfile $profile): void
    {
        if (! in_array($profile->verification_status, self::APPROVABLE, true)) {
            abort(409, 'Only drivers endorsed by their TODA can be approved.');
        }
        if (! TerminalQueueService::hasVerifiedLicense($profile->user)) {
            abort(409, self::NEEDS_VERIFIED_LICENSE);
        }

        DB::transaction(function () use ($profile) {
            $profile->update(['verification_status' => 'APPROVED', 'rejection_reason' => null, 'rejected_at' => null]);
            $profile->user->todaMemberships()->where('is_active', true)->whereNotNull('endorsed_at')->whereNull('approved_at')
                ->update(['approved_at' => now()]);
            // An existing wallet (a reinstated driver) keeps its balance.
            DriverWallet::firstOrCreate(['driver_id' => $profile->user_id], ['balance' => 0.00, 'is_locked' => false]);
        });

        $this->logger->log('driver_approved', $profile, null, ['verification_status' => 'APPROVED']);
        $this->push->send($profile->user, Text::for($profile->user, 'Welcome to iTrike'), Text::for($profile->user, 'Your driver account is fully approved!'), ['type' => 'DRIVER_APPROVED']);
    }

    /**
     * Sends the application back with a reason. A TODA endorsement that was not yet
     * approved is withdrawn, so the TODA reviews the corrected application again.
     */
    public function reject(DriverProfile $profile, string $reason): void
    {
        if (! in_array($profile->verification_status, self::REJECTABLE, true)) {
            abort(409, 'Only applications still in review can be rejected. Suspend approved drivers instead.');
        }

        $old = $profile->verification_status;

        DB::transaction(function () use ($profile, $reason) {
            $profile->update(['verification_status' => 'REJECTED', 'rejection_reason' => $reason, 'rejected_at' => now()]);
            $profile->user->todaMemberships()->whereNull('approved_at')
                ->update(['is_active' => false, 'endorsed_at' => null]);
        });

        $this->logger->log('driver_rejected', $profile, ['verification_status' => $old], ['verification_status' => 'REJECTED', 'reason' => $reason]);
        $this->push->send($profile->user, Text::for($profile->user, 'Your application needs changes'), $reason, ['type' => 'DRIVER_REJECTED']);
    }
}
