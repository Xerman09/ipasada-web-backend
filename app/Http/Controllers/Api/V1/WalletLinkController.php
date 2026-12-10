<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WalletLink;
use App\Services\Payments\GatewayPaymentService;
use App\Services\Payments\WalletLinkService;
use App\Support\Payments\GatewayError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 33.7: the passenger's linked GCash and Maya accounts (Account → Payment methods). */
class WalletLinkController extends Controller
{
    public function __construct(private readonly WalletLinkService $links) {}

    /** GET /me/wallet-links */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'available' => $this->links->available(),
            'methods' => GatewayPaymentService::METHODS,
            'links' => $this->links->linksOf($request->user())->map->toApi()->values(),
        ]);
    }

    /** POST /me/wallet-links {method}: returns the page where the passenger approves the link. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['method' => ['required', Rule::in(GatewayPaymentService::METHODS)]]);
        try {
            [$link, $authUrl] = $this->links->start($request->user(), $data['method']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (GatewayError) {
            return response()->json(['message' => 'GCash and Maya are not answering right now. Try again later.', 'reason' => 'GATEWAY_UNAVAILABLE'], 503);
        }

        return response()->json(['link' => $link->toApi(), 'auth_url' => $authUrl], 201);
    }

    /** DELETE /me/wallet-links/{link} */
    public function destroy(Request $request, WalletLink $link): JsonResponse
    {
        abort_unless($link->user_id === $request->user()->id, 404);
        try {
            $this->links->unlink($link);
        } catch (GatewayError) {
            return response()->json(['message' => 'Could not unlink right now. Try again later.', 'reason' => 'GATEWAY_UNAVAILABLE'], 503);
        }

        return response()->json(['link' => $link->fresh()->toApi()]);
    }
}
