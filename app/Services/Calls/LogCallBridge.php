<?php

namespace App\Services\Calls;

use App\Contracts\CallBridge;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Phase 39.5: CALLS_DRIVER=log, for trying the flow before a call provider is chosen. Nobody is rung. */
class LogCallBridge implements CallBridge
{
    public function connect(string $caller, string $callee): array
    {
        $id = 'log-'.Str::random(12);
        Log::info('Masked call (not placed: CALLS_DRIVER=log)', ['call_id' => $id, 'caller' => '…'.substr($caller, -4), 'callee' => '…'.substr($callee, -4)]);

        return ['ok' => true, 'call_id' => $id, 'error' => null];
    }
}
