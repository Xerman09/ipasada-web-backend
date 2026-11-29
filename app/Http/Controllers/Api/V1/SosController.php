<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UserEmergencyContact;
use App\Services\OtpService;
use App\Services\SosService;
use App\Support\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * SOS button for passengers and drivers, and the emergency contacts it texts (Task 7.2).
 */
class SosController extends Controller
{
    public const MAX_CONTACTS = 3;

    public function __construct(private readonly SosService $sos) {}

    /** POST /sos {latitude, longitude, trip_id?}: the current trip is used when trip_id is left out. */
    public function trigger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'trip_id' => ['nullable', 'uuid'],
        ]);

        return $this->respond($request, $data['trip_id'] ?? null, $data);
    }

    /** POST /trips/{trip}/sos {latitude, longitude}: the passenger app's in-trip SOS slider. */
    public function triggerForTrip(Request $request, string $trip): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return $this->respond($request, $trip, $data);
    }

    private function respond(Request $request, ?string $tripId, array $data): JsonResponse
    {
        $result = $this->sos->triggerSos($request->user(), $tripId, new Point((float) $data['latitude'], (float) $data['longitude'], 4326));
        $incident = $result['incident'];

        return response()->json([
            'message' => 'Help is on the way. The iTrike command center has your location'
                .($result['contacts_notified'] > 0 ? " and {$result['contacts_notified']} emergency contact(s) were texted." : '.'),
            'incident_id' => $incident->id,
            'status' => $incident->status,
            'trip_id' => $incident->trip_id,
            'tracking_url' => $result['tracking_url'],
            'contacts_notified' => $result['contacts_notified'],
            'repeated' => $result['repeated'],
        ], $result['repeated'] ? 200 : 201);
    }

    /** GET /me/emergency-contacts */
    public function contacts(Request $request): JsonResponse
    {
        return response()->json(UserEmergencyContact::where('user_id', $request->user()->id)->oldest()->get(['id', 'contact_name', 'relationship', 'contact_phone']));
    }

    /** POST /me/emergency-contacts {contact_name, relationship?, contact_phone} (up to 3) */
    public function addContact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_name' => ['required', 'string', 'max:100'],
            'relationship' => ['nullable', 'string', 'max:50'],
            'contact_phone' => ['required', 'string', 'regex:'.OtpService::PHONE_REGEX],
        ], ['contact_phone.regex' => 'Use the +639XXXXXXXXX format, for example +639171234567.']);

        $user = $request->user();
        abort_if($data['contact_phone'] === $user->phone_number, 422, 'Add someone else\'s number, not your own.');
        abort_if(UserEmergencyContact::where('user_id', $user->id)->count() >= self::MAX_CONTACTS, 422, 'You can save up to '.self::MAX_CONTACTS.' emergency contacts.');

        $contact = UserEmergencyContact::create([
            'user_id' => $user->id,
            'contact_name' => PersonName::clean($data['contact_name']),
            'relationship' => PersonName::clean($data['relationship'] ?? null),
            'contact_phone' => $data['contact_phone'],
        ]);

        return response()->json($contact->only(['id', 'contact_name', 'relationship', 'contact_phone']), 201);
    }

    /** DELETE /me/emergency-contacts/{contact} */
    public function removeContact(Request $request, UserEmergencyContact $contact): JsonResponse
    {
        abort_unless($contact->user_id === $request->user()->id, 404, 'Contact not found.');
        $contact->delete();

        return response()->json(['message' => 'Emergency contact removed.']);
    }
}
