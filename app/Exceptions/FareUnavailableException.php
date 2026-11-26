<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The TODA has no active fare rule for the requested trip type. */
class FareUnavailableException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => 'FARE_UNAVAILABLE'], 422);
    }
}
