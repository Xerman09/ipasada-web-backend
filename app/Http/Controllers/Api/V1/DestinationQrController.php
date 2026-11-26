<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Exceptions\FareUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\DestinationQrCode;
use App\Services\FareCalculatorService;
use App\Services\TerminalQueueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Destination QR resolver (Task 5.2): GET /api/v1/qr/{hash}.
 *
 * Public, because the printed posters are scanned before anyone signs in. A signed-in
 * caller (Sanctum token) gets more: drivers see whether they can check in at a
 * terminal poster. Passing ?latitude=&longitude= adds a fare estimate to a landmark.
 */
class DestinationQrController extends Controller
{
    public function __construct(
        private readonly FareCalculatorService $fares,
        private readonly TerminalQueueService $queue,
    ) {}

    public function show(Request $request, string $hash): JsonResponse
    {
        $hash = strtolower($hash);
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $hash) === 1, 404, 'This QR code is not an iTrike code.');

        $qr = DestinationQrCode::withoutGlobalScopes()->with('toda:id,name,code', 'terminal')->where('qr_hash', $hash)->first()
            ?? abort(404, 'This QR code is not an iTrike code.');
        abort_if($qr->is_delete, 410, 'This QR code was retired by the TODA. Ask the TODA for the current poster.');

        $payload = [
            'qr_type' => $qr->qr_type,
            'landmark_name' => $qr->landmark_name,
            'destination' => ['latitude' => $qr->destination_location->latitude, 'longitude' => $qr->destination_location->longitude],
            'toda' => $qr->toda?->only(['id', 'name', 'code']),
            'fixed_fare' => $qr->fixed_fare === null ? null : (float) $qr->fixed_fare,
        ];

        return response()->json($qr->qr_type === 'TERMINAL_CHECKIN'
            ? $payload + $this->terminalCheckin($request, $qr)
            : $payload + $this->landmark($request, $qr));
    }

    /** DESTINATION_LANDMARK: the fixed fare if the TODA set one, otherwise an estimate from the caller's pickup. */
    private function landmark(Request $request, DestinationQrCode $qr): array
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ]);

        if ($qr->fixed_fare !== null || ! isset($data['latitude'])) {
            return ['fare_estimates' => null];
        }

        $pickup = new Point((float) $data['latitude'], (float) $data['longitude'], 4326);
        $passenger = $request->user('sanctum');
        $estimates = [];
        foreach (['IRIDE', 'WERIDE'] as $type) {
            try {
                $estimates[$type] = $this->fares->calculateFare($qr->toda_id, $type, $pickup, $qr->destination_location, now(), $passenger)->toArray();
            } catch (FareUnavailableException) {
                $estimates[$type] = null;
            }
        }

        return ['fare_estimates' => $estimates];
    }

    /** TERMINAL_CHECKIN: the terminal, and for a signed-in driver whether they may check in there. */
    private function terminalCheckin(Request $request, DestinationQrCode $qr): array
    {
        $terminal = $qr->terminal;
        $result = [
            'terminal' => $terminal ? [
                'id' => $terminal->id,
                'name' => $terminal->name,
                'is_active' => $terminal->is_active,
                'geofence_radius_meters' => $terminal->geofence_radius_meters,
                'qr_allowed_distance_meters' => TerminalQueueService::allowedDistance($terminal, 'QR'),
            ] : null,
            'check_in' => ['endpoint' => '/api/v1/driver/queue/checkin-qr', 'eligible' => null, 'reason' => null, 'message' => 'Sign in to the iTrike Rider app to check in.'],
        ];

        $user = $request->user('sanctum');
        if ($user?->hasRole(UserRole::DRIVER)) {
            $problem = $this->queue->eligibilityProblem($user, $terminal);
            $result['check_in'] = [
                'endpoint' => '/api/v1/driver/queue/checkin-qr',
                'eligible' => $problem === null,
                'reason' => $problem?->reason,
                'message' => $problem?->getMessage() ?? 'Take a selfie to check in at '.($terminal?->name ?? 'this terminal').'.',
            ];
        }

        return $result;
    }
}
