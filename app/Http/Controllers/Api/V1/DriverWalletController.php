<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverWallet;
use App\Models\WalletTopup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The driver's credit wallet (Task 6.5). */
class DriverWalletController extends Controller
{
    public const MIN_TOP_UP = 20;

    public const MAX_TOP_UP = 5000;

    /** GET /driver/wallet */
    public function show(Request $request): JsonResponse
    {
        $wallet = DriverWallet::firstOrCreate(['driver_id' => $request->user()->id], ['balance' => 0, 'is_locked' => false]);

        return response()->json([
            'balance' => (float) $wallet->balance,
            'is_locked' => $wallet->is_locked,
            'message' => $wallet->is_locked ? 'Your wallet is below ₱0.00. Top up to join a queue again.' : null,
            'transactions' => $wallet->transactions()->latest()->limit(20)->get(['id', 'amount', 'type', 'source', 'description', 'created_at']),
            'pending_top_ups' => WalletTopup::where('driver_id', $request->user()->id)->where('status', 'PENDING')->latest()->get(['id', 'provider', 'amount', 'reference_number', 'created_at']),
        ]);
    }

    /**
     * POST /driver/wallet/topup {amount, provider}: starts a GCash / Maya top-up. The wallet is
     * credited only when the provider's signed webhook confirms payment.
     */
    public function topUp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'between:'.self::MIN_TOP_UP.','.self::MAX_TOP_UP],
            'provider' => ['required', Rule::in(['GCASH', 'MAYA'])],
        ], ['amount.between' => 'Top-ups must be between ₱'.self::MIN_TOP_UP.' and ₱'.number_format(self::MAX_TOP_UP).'.']);

        $topUp = WalletTopup::create([
            'driver_id' => $request->user()->id,
            'provider' => $data['provider'],
            'amount' => round((float) $data['amount'], 2),
            'status' => 'PENDING',
            'reference_number' => 'ITK-'.strtoupper(Str::random(10)),
        ]);

        return response()->json([
            'message' => 'Complete the payment in '.($topUp->provider === 'GCASH' ? 'GCash' : 'Maya').'. Your wallet is credited as soon as the payment is confirmed.',
            'top_up' => $topUp->only(['id', 'provider', 'amount', 'reference_number', 'status']),
            // Filled in once a payment gateway account is connected (see PaymentWebhookController).
            'checkout_url' => null,
        ], 201);
    }
}
