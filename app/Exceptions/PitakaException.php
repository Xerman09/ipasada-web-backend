<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/** Phase 45: Pitaka refused a payment or a top-up. `reason` is a code the apps can act on. */
class PitakaException extends \DomainException
{
    public const OFF = 'PITAKA_OFF';

    public const FROZEN = 'PITAKA_FROZEN';

    public const SHORT = 'PITAKA_SHORT';

    public const NOT_ALLOWED = 'PITAKA_NOT_ALLOWED';

    public const LIMIT = 'PITAKA_LIMIT';

    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], $this->status);
    }
}
