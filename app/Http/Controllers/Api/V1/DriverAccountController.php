<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LostItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The rider app's Account extras: lost items about the driver's tricycle, and the app language. */
class DriverAccountController extends Controller
{
    /**
     * GET /driver/lost-items: items left in this driver's tricycle, whether a passenger reported
     * them or the driver did ("I found something"). The passenger is never named.
     */
    public function lostItems(Request $request): JsonResponse
    {
        $items = LostItem::where('driver_id', $request->user()->id)
            ->with(['booking:id,created_at,dropoff_address', 'supportTicket:id,user_id'])->latest()->limit(50)->get();

        return response()->json($items->map(fn (LostItem $i) => [
            'id' => $i->id,
            'description' => $i->description,
            'status' => $i->status,
            'note' => $i->note,
            'reported_by_me' => $i->supportTicket?->user_id === $request->user()->id,
            'ride' => $i->booking ? ['id' => $i->booking->id, 'date' => $i->booking->created_at?->toIso8601String(), 'dropoff' => $i->booking->dropoff_address] : null,
            'reported_at' => $i->created_at?->toIso8601String(),
        ])->values());
    }

    /** GET /driver/preferences */
    public function preferences(Request $request): JsonResponse
    {
        return response()->json(self::preferencesOf($request->user()));
    }

    /** PATCH /driver/preferences {locale?, text_size?}: the app's language and text size. */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['required_without:text_size', Rule::in(PassengerAccountController::LOCALES)],
            'text_size' => ['sometimes', Rule::in(PassengerAccountController::TEXT_SIZES)],
        ]);
        $request->user()->update($data);

        return response()->json(self::preferencesOf($request->user()->refresh()));
    }

    private static function preferencesOf(User $user): array
    {
        return [
            'locale' => in_array($user->locale, PassengerAccountController::LOCALES, true) ? $user->locale : 'en',
            'text_size' => in_array($user->text_size, PassengerAccountController::TEXT_SIZES, true) ? $user->text_size : 'NORMAL',
        ];
    }
}
