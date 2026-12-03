<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 23: the passenger app's Rewards screen. */
class PassengerRewardController extends Controller
{
    public function __construct(private readonly RewardService $rewards) {}

    /** GET /passenger/rewards: points, vouchers and the passenger's invite code. */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->rewards->summary($request->user()));
    }

    /** POST /passenger/rewards/promo {code}: claims a promo code into a voucher. */
    public function promo(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        try {
            $voucher = $this->rewards->claimPromo($request->user(), $data['code']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['code' => [$e->getMessage()]]], 422);
        }

        return response()->json(['message' => 'Promo added: '.$voucher->label.'.', 'voucher' => $voucher->toApi()], 201);
    }

    /** POST /passenger/rewards/referral {code}: a friend's invite code, before the first ride. */
    public function referral(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        try {
            $this->rewards->enterReferral($request->user(), $data['code']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['code' => [$e->getMessage()]]], 422);
        }
        $amount = RewardService::setting('REFERRAL_REWARD_PESOS');

        return response()->json(['message' => "Code added. You and your friend each get ₱{$amount} off after your first ride."], 201);
    }
}
