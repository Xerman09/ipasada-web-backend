<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The booker's device location cannot be trusted, so the booking is refused. */
class BookingOriginException extends RuntimeException
{
    public const MOCK_GPS = 'MOCK_GPS';

    public const LOW_ACCURACY = 'LOW_GPS_ACCURACY';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], 422);
    }
}
