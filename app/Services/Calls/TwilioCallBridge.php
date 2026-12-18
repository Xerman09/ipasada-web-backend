<?php

namespace App\Services\Calls;

use App\Contracts\CallBridge;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Phase 39.5: CALLS_DRIVER=twilio. Rings the caller from CALLS_FROM_NUMBER and, when they answer,
 * dials the other person from the same number (TwiML <Dial>), so both see only the iPasada number.
 * An Infobip adapter would implement CallBridge the same way (its Calls API: create call, then
 * connect), and be picked in AppServiceProvider.
 */
class TwilioCallBridge implements CallBridge
{
    public function __construct(private readonly string $sid, private readonly string $token, private readonly string $from) {}

    public function connect(string $caller, string $callee): array
    {
        $twiml = '<Response><Say voice="alice">Connecting your iPasada call.</Say><Dial callerId="'.e($this->from).'" timeLimit="600">'.e($callee).'</Dial></Response>';
        try {
            $r = Http::asForm()->withBasicAuth($this->sid, $this->token)->timeout(10)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$this->sid}/Calls.json", ['To' => $caller, 'From' => $this->from, 'Twiml' => $twiml]);
        } catch (Throwable $e) {
            return ['ok' => false, 'call_id' => null, 'error' => $e->getMessage()];
        }

        return $r->successful()
            ? ['ok' => true, 'call_id' => (string) $r->json('sid'), 'error' => null]
            : ['ok' => false, 'call_id' => null, 'error' => 'HTTP '.$r->status()];
    }
}
