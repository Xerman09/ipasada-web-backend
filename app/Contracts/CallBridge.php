<?php

namespace App\Contracts;

/**
 * Phase 39.5: a masked call between a passenger and a driver. The provider rings $caller first
 * from the iPasada number, then connects them to $callee, so neither sees the other's number.
 * Must not throw: a failed call is reported back, never a server error.
 */
interface CallBridge
{
    /** @return array{ok: bool, call_id: ?string, error: ?string} */
    public function connect(string $caller, string $callee): array;
}
