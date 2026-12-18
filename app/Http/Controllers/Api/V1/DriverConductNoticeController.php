<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ConductReview;
use App\Models\DriverConductAction;
use App\Services\ComplaintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rider app → Account → Conduct notices: the warnings and suspensions on the driver's own record, and reviews to answer. */
class DriverConductNoticeController extends Controller
{
    /** GET /driver/conduct */
    public function index(Request $request): JsonResponse
    {
        $notices = DriverConductAction::where('driver_id', $request->user()->id)->latest()->limit(50)->get();
        // Phase 37.6: open reviews, then the last few closed ones.
        $reviews = ConductReview::where('driver_id', $request->user()->id)->orderByRaw("status = 'OPEN' DESC")->latest()->limit(5)->get();

        return response()->json([
            'unread' => $notices->whereNull('acknowledged_at')->count(),
            'active_suspension' => $notices->first(fn ($n) => $n->isActiveSuspension())?->toApi(),
            'notices' => $notices->map->toApi()->values(),
            'reviews' => $reviews->map->toDriverApi()->values(),
            'reviews_waiting' => $reviews->where('status', 'OPEN')->whereNull('driver_response')->count(),
        ]);
    }

    /** POST /driver/conduct/reviews/{review}/response {response}: the driver's side, until the review closes. */
    public function respond(Request $request, ConductReview $review, ComplaintService $complaints): JsonResponse
    {
        $data = $request->validate(['response' => ['required', 'string', 'min:10', 'max:1000']], ['response.min' => 'Tell them a little more (at least 10 characters).']);

        return response()->json($complaints->respond($review, $request->user(), $data['response'])->toDriverApi());
    }

    /** POST /driver/conduct/{action}/acknowledge: the driver has read it. */
    public function acknowledge(Request $request, DriverConductAction $action): JsonResponse
    {
        abort_unless($action->driver_id === $request->user()->id, 404, 'Notice not found.');
        if (! $action->acknowledged_at) {
            $action->update(['acknowledged_at' => now()]);
        }

        return response()->json($action->toApi());
    }
}
