<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LostItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The notifications inbox in both apps, and the passenger's lost item reports. */
class InboxController extends Controller
{
    public const DAYS = 30;

    /** Types whose notifications open a screen in the app. */
    private const KEEP_DATA = ['booking_id', 'lost_item_id', 'ticket_id', 'application_id'];

    /** GET /me/notifications: the last 30 days, newest first, with the unread count. */
    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('user_notifications')->where('user_id', $request->user()->id)
            ->where('created_at', '>=', now()->subDays(self::DAYS))->orderByDesc('created_at')->limit(100)->get();

        return response()->json([
            'unread' => $rows->whereNull('read_at')->count(),
            'data' => $rows->map(fn ($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'title' => $n->title,
                'body' => $n->body,
                'data' => array_intersect_key((array) json_decode((string) $n->data, true), array_flip(self::KEEP_DATA)) ?: null,
                'read' => $n->read_at !== null,
                'created_at' => Carbon::parse($n->created_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /** POST /me/notifications/read: mark everything read (opening the inbox). */
    public function markRead(Request $request): JsonResponse
    {
        DB::table('user_notifications')->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    /** GET /me/lost-items: the passenger's lost item reports and where each stands. */
    public function lostItems(Request $request): JsonResponse
    {
        $items = LostItem::where('passenger_id', $request->user()->id)
            ->with('booking:id,created_at,dropoff_address')->latest()->limit(50)->get();

        return response()->json($items->map(fn (LostItem $i) => [
            'id' => $i->id,
            'description' => $i->description,
            'status' => $i->status,
            'note' => $i->note,
            'ride' => $i->booking ? ['id' => $i->booking->id, 'date' => $i->booking->created_at?->toIso8601String(), 'dropoff' => $i->booking->dropoff_address] : null,
            'reported_at' => $i->created_at?->toIso8601String(),
            'updated_at' => $i->updated_at?->toIso8601String(),
        ])->values());
    }
}
