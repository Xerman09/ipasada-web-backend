<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A booking or offer could not go ahead. `reason` is a stable code for the apps. */
class DispatchException extends RuntimeException
{
    public const NO_DRIVER = 'NO_DRIVER_AVAILABLE';

    public const NOT_AT_TERMINAL = 'NOT_AT_TERMINAL';

    public const ACTIVE_BOOKING = 'ACTIVE_BOOKING_EXISTS';

    public const DUPLICATE_REQUEST = 'DUPLICATE_REQUEST_IN_PROGRESS';

    public const OFFER_UNAVAILABLE = 'OFFER_NO_LONGER_AVAILABLE';

    public const NO_VEHICLE = 'NO_ACTIVE_VEHICLE';

    public const CANNOT_CANCEL = 'BOOKING_ALREADY_TAKEN';

    public const REWARD_UNAVAILABLE = 'REWARD_UNAVAILABLE';

    /** Phase 24: a pabili or padala request that is missing something. */
    public const ERRAND_INVALID = 'ERRAND_INVALID';

    /** Phase 25: a pin on a road or area where the town does not allow tricycles to stop. */
    public const ROAD_RESTRICTED = 'ROAD_RESTRICTED';

    /** Phase 28: the town is still being set up, or paused. */
    public const TOWN_NOT_OPEN = 'TOWN_NOT_OPEN';

    /** The pickup is outside every TODA's area (a TODA only picks up inside its own area). */
    public const OUTSIDE_SERVICE_AREA = 'OUTSIDE_SERVICE_AREA';

    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], $this->status);
    }
}
