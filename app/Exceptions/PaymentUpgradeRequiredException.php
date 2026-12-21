<?php

namespace App\Exceptions;

use App\Services\PitakaService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A higher-risk booking needs a verified (Tier 2) passenger or digital pre-payment.
 * The response lists why and the two ways forward, so the app can offer both.
 */
class PaymentUpgradeRequiredException extends RuntimeException
{
    /** @param  list<array{trigger: string, detail: string}>  $triggers */
    public function __construct(public readonly array $triggers, public readonly int $riskScore)
    {
        parent::__construct('For this ride, verify your identity (Tier 2) or pay ahead with GCash or Maya.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'reason' => 'PAYMENT_UPGRADE_REQUIRED',
            'origin_risk_score' => $this->riskScore,
            'triggers' => $this->triggers,
            'options' => self::options(),
        ], 422);
    }

    /** The two ways forward, also shown by the fare estimate before booking (Task 9.3). */
    public static function options(): array
    {
        return [
            ['action' => 'COMPLETE_TIER_2_KYC', 'endpoint' => '/api/v1/kyc/verify', 'label' => 'Verify your identity'],
            ['action' => 'SWITCH_TO_DIGITAL_PREPAYMENT', 'payment_methods' => PitakaService::enabled() ? ['GCASH', 'MAYA', 'PITAKA'] : ['GCASH', 'MAYA'], 'label' => 'Pay ahead with GCash or Maya'],
        ];
    }
}
