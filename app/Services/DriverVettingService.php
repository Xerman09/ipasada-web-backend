<?php

namespace App\Services;

use App\Models\DriverTodaMembership;
use App\Rules\UniqueActiveTodaMembership;
use App\Support\Text;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gate 5: TODA president vetting, shared by the web portal and the API (Task 3.3).
 */
class DriverVettingService
{
    public function __construct(
        private readonly ActivityLoggerService $logger,
        private readonly PushNotificationService $push,
    ) {}

    /** Validation for the physical body number: unique among active drivers of this TODA. */
    public static function bodyNumberRules(DriverTodaMembership $membership): array
    {
        return ['required', 'string', 'max:30', 'alpha_dash',
            Rule::unique('driver_toda_memberships', 'body_number')
                ->where('toda_id', $membership->toda_id)->where('is_active', 1)->where('is_delete', 0)
                ->ignore($membership->id)];
    }

    public const BODY_NUMBER_TAKEN = 'Body number :input is already assigned to another active driver in your TODA.';

    /**
     * Endorses the application with a body number and passes it to the admin for final approval.
     *
     * @throws ValidationException
     */
    public function endorse(DriverTodaMembership $membership, string $bodyNumber): DriverTodaMembership
    {
        $bodyNumber = strtoupper(trim($bodyNumber));

        $this->assertSubmitted($membership);

        Validator::make(['body_number' => $bodyNumber], ['body_number' => self::bodyNumberRules($membership)], ['body_number.unique' => self::BODY_NUMBER_TAKEN])->validate();

        // Same check as UniqueActiveTodaMembership, worded for the president.
        $elsewhere = Validator::make(['toda_id' => $membership->toda_id], ['toda_id' => [new UniqueActiveTodaMembership($membership->driver_id)]]);
        if ($elsewhere->fails()) {
            throw ValidationException::withMessages(['body_number' => 'This driver is still an active member of another TODA. They must leave it first.']);
        }

        DB::transaction(function () use ($membership, $bodyNumber) {
            $membership->update(['body_number' => $bodyNumber, 'is_active' => true, 'endorsed_at' => now()]);
            $membership->driver->driverProfile->update([
                'verification_status' => 'ENDORSED_BY_TODA', 'rejection_reason' => null, 'rejected_at' => null,
            ]);
        });

        $this->logger->log('driver_endorsed_by_toda', $membership, null, ['body_number' => $bodyNumber]);
        $this->push->send($membership->driver, Text::for($membership->driver, 'Your TODA endorsed you'),
            Text::for($membership->driver, 'Body number {body}. An iTrike administrator will give the final approval.', ['body' => $bodyNumber]),
            ['type' => 'DRIVER_ENDORSED', 'body_number' => $bodyNumber]);

        return $membership->fresh();
    }

    /** Sends the application back with a reason; the driver can fix it and resubmit. */
    public function reject(DriverTodaMembership $membership, string $reason): void
    {
        $this->assertSubmitted($membership);
        $driver = $membership->driver;

        DB::transaction(function () use ($membership, $driver, $reason) {
            $driver->driverProfile->update(['verification_status' => 'REJECTED', 'rejection_reason' => $reason, 'rejected_at' => now()]);
            $membership->delete();
        });

        $this->logger->log('driver_rejected_by_toda', $membership, null, ['reason' => $reason]);
        $this->push->send($driver, Text::for($driver, 'Your application needs changes'), $reason, ['type' => 'DRIVER_REJECTED']);
    }

    /** Only a submitted application that the TODA has not acted on can be vetted. */
    private function assertSubmitted(DriverTodaMembership $membership): void
    {
        if ($membership->endorsed_at || $membership->driver?->driverProfile?->verification_status !== 'SUBMITTED') {
            abort(409, 'This application is not waiting for TODA review.');
        }
    }
}
