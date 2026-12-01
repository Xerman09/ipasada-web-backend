<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverConductAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rider app → Account → Conduct notices: the warnings and suspensions on the driver's own record. */
class DriverConductNoticeController extends Controller
{
    /** GET /driver/conduct */
    public function index(Request $request): JsonResponse
    {
        $notices = DriverConductAction::where('driver_id', $request->user()->id)->latest()->limit(50)->get();

        return response()->json([
            'unread' => $notices->whereNull('acknowledged_at')->count(),
            'active_suspension' => $notices->first(fn ($n) => $n->isActiveSuspension())?->toApi(),
            'notices' => $notices->map->toApi()->values(),
        ]);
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
