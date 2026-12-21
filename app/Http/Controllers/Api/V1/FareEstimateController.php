<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\FareUnavailableException;
use App\Exceptions\PaymentUpgradeRequiredException;
use App\Http\Controllers\Controller;
use App\Models\Errand;
use App\Models\Town;
use App\Services\BookingOriginTrackerService;
use App\Services\DispatchService;
use App\Services\ErrandService;
use App\Services\FareCalculatorService;
use App\Services\Payments\RidePaymentService;
use App\Services\PitakaService;
use App\Services\RoadRestrictionService;
use App\Services\TodaAreaService;
use App\Services\TravelTimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * POST /passenger/fare-estimate (Task 9.3): what the passenger sees before booking.
 *
 * Prices iRide and weRide for the TODA that serves the pickup, says whether peak pricing is
 * on, and runs the same origin checks as booking: mock GPS and poor accuracy are refused,
 * and a ride that would need Tier 2 KYC or digital pre-payment is flagged up front instead
 * of failing at the booking step. Nothing is stored.
 */
class FareEstimateController extends Controller
{
    public function __construct(
        private readonly FareCalculatorService $fares,
        private readonly BookingOriginTrackerService $origin,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pickup_latitude' => ['required', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_latitude' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_longitude' => ['required', 'numeric', 'between:-180,180'],
            'booker_latitude' => ['required', 'numeric', 'between:-90,90'],
            'booker_longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy_meters' => ['required', 'numeric', 'min:0'],
            'is_mock_gps' => ['required', 'boolean'],
            'payment_method' => ['sometimes', Rule::in(BookingOriginTrackerService::PAYMENT_METHODS)],
            // Phase 24: for a pabili the pickup is the store and the passenger waits at the drop-off.
            'errand_kind' => ['nullable', Rule::in(Errand::KINDS)],
        ]);

        $passenger = $request->user();
        $pickup = new Point((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], 4326);
        $dropoff = new Point((float) $data['dropoff_latitude'], (float) $data['dropoff_longitude'], 4326);
        $booker = new Point((float) $data['booker_latitude'], (float) $data['booker_longitude'], 4326);
        $payment = $data['payment_method'] ?? 'CASH';

        // Phase 25: refused up front, like at booking, when a pin is on a road closed to tricycles.
        app(RoadRestrictionService::class)->assertAllowed($pickup, $dropoff);

        // Same refusal as booking (BookingOriginException renders a 422 with a reason).
        $assessment = $this->origin->assess($passenger, ($data['errand_kind'] ?? null) === 'PABILI' ? $dropoff : $pickup, $booker, (float) $data['gps_accuracy_meters'], (bool) $data['is_mock_gps']);

        // TODA areas: the TODA whose area holds the pickup prices and serves the ride, even when
        // another TODA's terminal is nearer.
        $areaToda = app(TodaAreaService::class)->todaAt($pickup);
        $terminal = $areaToda ? DB::table('terminals')
            ->join('todas', 'todas.id', '=', 'terminals.toda_id')
            ->selectRaw('terminals.id, terminals.name, terminals.toda_id, todas.name AS toda_name, todas.lgu_municipality AS town, ST_Distance_Sphere(terminals.location, ST_SRID(Point(?, ?), 4326)) AS meters', [$pickup->longitude, $pickup->latitude])
            ->where('terminals.is_active', true)->where('terminals.is_delete', 0)
            ->where('terminals.toda_id', $areaToda->id)
            ->havingRaw('meters <= ?', [DispatchService::MAX_DISPATCH_METERS])
            ->orderBy('meters')->first() : null;

        if (! $terminal) {
            return response()->json([
                'message' => $areaToda ? "{$areaToda->name} has no open terminal near this pickup yet." : TodaAreaService::OUTSIDE_AREA_MESSAGE,
                'reason' => 'OUTSIDE_SERVICE_AREA',
            ], 422);
        }

        // Phase 28: a town still being set up, or paused, takes no bookings.
        if (! Town::isOpen($terminal->town)) {
            // Phase 35.1: the town too, so the app can show a proper "coming soon" screen.
            $town = Town::where('name', $terminal->town)->first(['id', 'name', 'status', 'hotline_phone']);

            return response()->json([
                'message' => Town::closedMessage($terminal->town),
                'reason' => 'TOWN_NOT_OPEN',
                'town' => ['name' => $terminal->town, 'status' => $town?->status ?? 'SETUP', 'hotline_phone' => $town?->hotline_phone,
                    // Phase 35.2: whether this passenger already asked to be told when it opens.
                    'waiting' => $town ? TownWaitlistController::isWaiting($town, $passenger->id) : false],
            ], 422);
        }

        // weRide from a terminal pools at that terminal; anywhere else it joins a passing shared ride.
        $atTerminal = (float) $terminal->meters <= DispatchService::TERMINAL_POOL_RADIUS_METERS;
        $options = [
            'IRIDE' => $this->option('IRIDE', $terminal->toda_id, $pickup, $dropoff, $passenger, 'Solo ride straight to your drop-off.'),
            'WERIDE' => $this->option($atTerminal ? 'WERIDE' : 'WERIDE_SHARED', $terminal->toda_id, $pickup, $dropoff, $passenger, $atTerminal
                ? 'Shared from '.$terminal->name.'. Leaves when the tricycle fills up.'
                : 'Joins a shared tricycle already heading your way. You pay only your own distance.'),
        ];

        $multiplier = collect($options)->pluck('quote.peak_multiplier')->filter()->max() ?? 1.0;
        $triggers = $this->origin->upgradeTriggers($passenger, $assessment, $payment);

        return response()->json([
            'toda' => ['id' => $terminal->toda_id, 'name' => $terminal->toda_name],
            'terminal' => ['id' => $terminal->id, 'name' => $terminal->name, 'distance_meters' => (int) round((float) $terminal->meters), 'at_terminal' => $atTerminal],
            'distance_meters' => (int) round($this->fares->distanceMeters($pickup, $dropoff)),
            // Phase 36.4: about how long the ride takes, from the town's past rides at this hour.
            'trip_minutes' => app(TravelTimeService::class)->minutes($pickup, $dropoff, $terminal->town),
            'options' => $options,
            'peak' => ['active' => $multiplier > 1, 'multiplier' => (float) $multiplier],
            // Phase 33.3: GCash and Maya show on the fare sheet only when a gateway is connected.
            'online_payment' => ['available' => app(RidePaymentService::class)->available(), 'methods' => RidePaymentService::ONLINE],
            // Phase 45.5: Pitaka shows on the fare sheet with what can be spent now.
            'pitaka' => PitakaService::enabled() ? ['available' => true, 'balance' => app(PitakaService::class)->wallet($passenger)->available(), 'is_frozen' => app(PitakaService::class)->wallet($passenger)->is_frozen] : ['available' => false],
            // Phase 24: pabili and padala ride as an iRide plus this fee.
            'errands' => [
                'fees' => ['PABILI' => (float) ErrandService::setting('ERRAND_FEE_PABILI', $terminal->town), 'PADALA' => (float) ErrandService::setting('ERRAND_FEE_PADALA', $terminal->town)],
                // Phase 38.3: the TODA's own pabili limit when it set a lower one.
                'max_budget' => (float) ErrandService::maxBudget($terminal->toda_id),
            ],
            'payment' => [
                'method' => $payment,
                'kyc_tier' => $passenger->passengerProfile?->kyc_tier ?? 'TIER_1_BASIC',
                'upgrade_required' => $triggers !== [],
                'origin_risk_score' => $assessment->riskScore,
                'triggers' => $triggers,
                'options' => $triggers === [] ? [] : PaymentUpgradeRequiredException::options(),
            ],
        ]);
    }

    private function option(string $type, string $todaId, Point $pickup, Point $dropoff, $passenger, string $note): array
    {
        try {
            $quote = $this->fares->calculateFare($todaId, $type, $pickup, $dropoff, now(), $passenger)->toArray();

            return ['trip_type' => $type, 'available' => true, 'quote' => $quote, 'note' => $note];
        } catch (FareUnavailableException) {
            return ['trip_type' => $type, 'available' => false, 'quote' => null, 'note' => 'This TODA does not offer this ride yet.'];
        }
    }
}
