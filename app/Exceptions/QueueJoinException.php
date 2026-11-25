<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A driver could not join a terminal queue. `reason` is a stable code the apps can
 * switch on; the message is a sentence to show the driver.
 */
class QueueJoinException extends RuntimeException
{
    public const NOT_ELIGIBLE = 'NOT_ELIGIBLE';

    public const TERMINAL_CLOSED = 'TERMINAL_CLOSED';

    public const ALREADY_QUEUED = 'ALREADY_QUEUED';

    public const MOCK_GPS = 'MOCK_GPS';

    public const OUTSIDE_GEOFENCE = 'OUTSIDE_GEOFENCE';

    public const FACE_MISMATCH = 'FACE_MISMATCH';

    public const QUEUE_BUSY = 'QUEUE_BUSY';

    public const SELFIE_CHECK_UNAVAILABLE = 'SELFIE_CHECK_UNAVAILABLE';

    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], $this->status);
    }
}
