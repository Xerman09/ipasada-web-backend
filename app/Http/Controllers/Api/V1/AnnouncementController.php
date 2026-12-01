<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The announcement banners in the passenger and rider apps. */
class AnnouncementController extends Controller
{
    public function __construct(private readonly AnnouncementService $announcements) {}

    /** GET /announcements: live announcements for this person, not yet dismissed, newest first. */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->announcements->forUser($request->user())->map->toApi()->values());
    }

    /** POST /announcements/{announcement}/dismiss: hide this banner for this person. */
    public function dismiss(Request $request, Announcement $announcement): JsonResponse
    {
        DB::table('announcement_dismissals')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'announcement_id' => $announcement->id, 'user_id' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Dismissed.']);
    }
}
