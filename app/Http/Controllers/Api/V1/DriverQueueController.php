<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Exceptions\QueueJoinException;
use App\Http\Controllers\Controller;
use App\Models\DestinationQrCode;
use App\Models\DriverDocument;
use App\Models\DriverTodaMembership;
use App\Models\QueueLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Services\ActivityLoggerService;
use App\Services\TerminalQueueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Driver terminal queue API (Task 4.4).
 */
class DriverQueueController extends Controller
{
    /** Queue events that mean a tricycle left the terminal, used for the wait estimate. */
    public const DEPARTURE_EVENTS = ['WALKIN_DEPARTED', 'TRIP_DEPARTED'];

    /** Assumed minutes per place in line when the terminal has no recent departures. */
    public const DEFAULT_MINUTES_PER_PLACE = 5;

    public function __construct(
        private readonly TerminalQueueService $queue,
        private readonly ActivityLoggerService $logger,
    ) {}

    /** POST /driver/queue/join (multipart): terminal_id, latitude, longitude, is_mock_gps, selfie_image */
    public function join(Request $request): JsonResponse
    {
        $data = $request->validate([
            'terminal_id' => ['required', 'uuid'],
            ...$this->locationRules(),
            'selfie_image' => ['required', 'image', 'mimes:jpeg,jpg,png', 'max:5120'],
        ]);

        return $this->joinWith($request->user(), $data['terminal_id'], $data, $request->file('selfie_image'), 'GPS');
    }

    /** POST /driver/queue/checkin-qr (multipart): qr (hash or scanned URL), latitude, longitude, is_mock_gps, selfie_image */
    public function checkinQr(Request $request): JsonResponse
    {
        $data = $request->validate([
            'qr' => ['required', 'string', 'max:255'],
            ...$this->locationRules(),
            'selfie_image' => ['required', 'image', 'mimes:jpeg,jpg,png', 'max:5120'],
        ]);

        // The poster encodes .../api/v1/qr/{64-hex hash}; accept the URL or the bare hash.
        preg_match('/([a-f0-9]{64})$/i', trim($data['qr']), $m);
        $qr = isset($m[1]) ? DestinationQrCode::where('qr_hash', strtolower($m[1]))->first() : null;

        if (! $qr || $qr->qr_type !== 'TERMINAL_CHECKIN' || ! $qr->terminal_id) {
            throw new QueueJoinException(QueueJoinException::NOT_ELIGIBLE, 'This is not a terminal check-in QR code. Scan the poster at the terminal.');
        }

        return $this->joinWith($request->user(), $qr->terminal_id, $data, $request->file('selfie_image'), 'QR');
    }

    /** POST /driver/queue/heartbeat: latitude, longitude, is_mock_gps. Keeps the slot alive (every 30-60 s). */
    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate($this->locationRules());
        $entry = $this->liveSlot($request->user()) ?? abort(404, 'You are not in a terminal queue.');

        if ($request->boolean('is_mock_gps')) {
            $this->logger->log('queue_heartbeat_mock_gps_blocked', $entry, null, ['lat' => $data['latitude'], 'lng' => $data['longitude']]);
            throw new QueueJoinException(QueueJoinException::MOCK_GPS, 'Turn off mock location apps. This was recorded, and your place will be lost if your real location stops updating.');
        }

        $this->queue->heartbeat($entry, new Point((float) $data['latitude'], (float) $data['longitude'], 4326));
        $missed = $entry->fresh()->status === 'OFFLINE' && $entry->selfie_check_due_at?->isPast();

        return response()->json([
            ...$this->statusPayload($request->user()),
            ...($missed ? ['removed_reason' => 'SELFIE_CHECK_MISSED', 'message' => 'You left the line because the selfie check was not sent in time. Join again with a new selfie.'] : []),
        ]);
    }

    /** POST /driver/queue/selfie-check (multipart selfie_image): the mid-shift selfie (Phase 19). */
    public function selfieCheck(Request $request): JsonResponse
    {
        $request->validate(['selfie_image' => ['required', 'image', 'mimes:jpeg,jpg,png', 'max:5120']]);
        $entry = $this->liveSlot($request->user()) ?? abort(404, 'You are not in a terminal queue.');
        $this->queue->completeSelfieCheck($entry->load(['driver', 'terminal']), $this->storeSelfie($request->user(), $request->file('selfie_image')));

        return response()->json(['message' => 'Thanks, selfie checked. You keep your place.', ...$this->statusPayload($request->user())]);
    }

    /** POST /driver/queue/leave */
    public function leave(Request $request): JsonResponse
    {
        $entry = $this->liveSlot($request->user()) ?? abort(404, 'You are not in a terminal queue.');

        if (! $this->queue->removeFromQueue($entry, 'LEFT_QUEUE', 'Left the queue from the app.')) {
            abort(409, 'Your place changed while leaving. Check your queue status.');
        }
        TerminalQueueUpdated::safeDispatch($entry->terminal_id, 'driver_left');

        return response()->json(['message' => 'You left the queue.', 'in_queue' => false]);
    }

    /**
     * POST /driver/queue/depart-walkin: driver #1 (or the TODA president, with terminal_id)
     * records leaving with a street passenger; driver #2 becomes #1.
     */
    public function departWalkin(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasRole(UserRole::TODA_PRESIDENT)) {
            $data = $request->validate(['terminal_id' => ['required', 'uuid']]);
            $terminal = Terminal::find($data['terminal_id']);
            abort_unless($terminal && $user->presidesOver($terminal->toda_id), 403, 'This terminal belongs to another TODA.');
            $entry = TerminalQueue::where('terminal_id', $terminal->id)->where('status', 'WAITING')->where('queue_position', 1)->first()
                ?? abort(404, 'No driver is waiting at #1 in this terminal.');
        } else {
            $entry = $this->liveSlot($user) ?? abort(404, 'You are not in a terminal queue.');
            if ($entry->status !== 'WAITING' || $entry->queue_position !== 1) {
                abort(409, $entry->status === 'OFFERED'
                    ? 'Answer your trip offer first.'
                    : "Only the driver at #1 can leave with a walk-in passenger. You are #{$entry->queue_position}.");
            }
        }

        $by = $user->hasRole(UserRole::TODA_PRESIDENT) ? 'Recorded by the TODA president.' : 'Recorded by the driver.';
        if (! $this->queue->removeFromQueue($entry, 'WALKIN_DEPARTED', "Left with a walk-in passenger. {$by}", 'OFFLINE', ['WAITING'])) {
            abort(409, 'The queue changed. Refresh and try again.');
        }
        TerminalQueueUpdated::safeDispatch($entry->terminal_id, 'walkin_departed');

        $next = TerminalQueue::with('driver:id,full_name')->where('terminal_id', $entry->terminal_id)
            ->whereIn('status', TerminalQueueService::LIVE_STATUSES)->where('queue_position', 1)->first();

        return response()->json([
            'message' => 'Walk-in departure recorded. Rejoin the queue when you are back at the terminal.',
            'departed_driver_id' => $entry->driver_id,
            'next_driver' => $next ? ['driver_id' => $next->driver_id, 'full_name' => $next->driver?->full_name] : null,
        ]);
    }

    /**
     * GET /driver/queue/terminals?latitude=&longitude= (Task 9.5): the open terminals of the
     * driver's TODA, nearest first, with the line length and whether the driver may join now.
     */
    public function terminals(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ]);
        $driver = $request->user();
        $todaId = DriverTodaMembership::where('driver_id', $driver->id)->where('is_active', true)->whereNotNull('approved_at')->value('toda_id');
        $here = isset($data['latitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null;
        // Said before the selfie, not after it: without a verified license photo the selfie cannot pass.
        $licenseProblem = TerminalQueueService::hasVerifiedLicense($driver)
            ? null : new QueueJoinException(QueueJoinException::NOT_ELIGIBLE, TerminalQueueService::NO_VERIFIED_LICENSE, 403);

        $terminals = Terminal::where('toda_id', $todaId)->where('is_active', true)->get()->map(function (Terminal $t) use ($driver, $here, $licenseProblem) {
            $distance = $here ? $this->queue->distanceMeters($t, $here) : null;
            $problem = $this->queue->eligibilityProblem($driver, $t) ?? $licenseProblem;

            return [
                'id' => $t->id,
                'name' => $t->name,
                'latitude' => $t->location->latitude,
                'longitude' => $t->location->longitude,
                'drivers_in_line' => TerminalQueue::where('terminal_id', $t->id)->whereIn('status', TerminalQueueService::LIVE_STATUSES)->count(),
                'allowed_distance_meters' => TerminalQueueService::allowedDistance($t, 'GPS'),
                'your_distance_meters' => $distance === null ? null : (int) round($distance),
                'can_join' => $problem === null,
                'reason' => $problem?->reason,
                'message' => $problem?->getMessage(),
            ];
        });

        return response()->json($terminals->sortBy(fn ($t) => $t['your_distance_meters'] ?? PHP_INT_MAX)->values());
    }

    /** GET /driver/queue/status */
    public function status(Request $request): JsonResponse
    {
        return response()->json($this->statusPayload($request->user()));
    }

    private function joinWith(User $driver, string $terminalId, array $data, UploadedFile $selfie, string $method): JsonResponse
    {
        $entry = $this->queue->joinQueue(
            $driver,
            $terminalId,
            new Point((float) $data['latitude'], (float) $data['longitude'], 4326),
            filter_var($data['is_mock_gps'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $this->storeSelfie($driver, $selfie),
            $method,
        );

        return response()->json([
            'message' => "You are #{$entry->queue_position} in the queue.",
            ...$this->statusPayload($driver),
        ], 201);
    }

    private function locationRules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'is_mock_gps' => ['required', 'boolean'],
        ];
    }

    /** Pre-shift selfie kept in the private vault as evidence for the Gate 6 check. */
    private function storeSelfie(User $driver, UploadedFile $selfie): string
    {
        $key = "drivers/{$driver->id}/selfies/".hash('sha256', (string) Str::uuid()).'.'.($selfie->guessExtension() ?: 'jpg');
        Storage::disk('private_vault')->putFileAs(dirname($key), $selfie, basename($key), ['visibility' => 'private']);
        DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'PRE_SHIFT_SELFIE', 'file_path' => $key]);

        return $key;
    }

    private function liveSlot(User $driver): ?TerminalQueue
    {
        return TerminalQueue::where('driver_id', $driver->id)->whereIn('status', TerminalQueueService::LIVE_STATUSES)->first();
    }

    private function statusPayload(User $driver): array
    {
        $entry = $this->liveSlot($driver)?->load('terminal');
        if (! $entry) {
            return ['in_queue' => false];
        }

        $terminal = $entry->terminal;
        $waiting = TerminalQueue::where('terminal_id', $terminal->id)->whereIn('status', TerminalQueueService::LIVE_STATUSES)->count();
        $ahead = max(0, $entry->queue_position - 1);
        $minutesPerPlace = $this->minutesPerDeparture($terminal);
        $ping = json_decode((string) rescue(fn () => Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $driver->id)), null, false), true);
        $distance = isset($ping['lat'], $ping['lng'])
            ? $this->queue->distanceMeters($terminal, new Point((float) $ping['lat'], (float) $ping['lng'], 4326))
            : null;

        return [
            'in_queue' => true,
            'queue_id' => $entry->id,
            'status' => $entry->status,
            'position' => $entry->queue_position,
            'drivers_ahead' => $ahead,
            'estimated_wait_minutes' => (int) round($ahead * $minutesPerPlace),
            'joined_at' => $entry->joined_at,
            'check_in_method' => $entry->check_in_method,
            // Phase 19: set while a mid-shift selfie is needed; send it before this time.
            'selfie_check_due_at' => $entry->selfie_check_due_at?->toIso8601String(),
            'terminal' => [
                'id' => $terminal->id,
                'name' => $terminal->name,
                'drivers_in_line' => $waiting,
                'geofence_radius_meters' => $terminal->geofence_radius_meters,
                'allowed_distance_meters' => TerminalQueueService::allowedDistance($terminal, $entry->check_in_method ?? 'GPS'),
                'your_distance_meters' => $distance === null ? null : (int) round($distance),
                'last_heartbeat_at' => $entry->last_heartbeat_at,
                'minutes_per_departure' => round($minutesPerPlace, 1),
                'departures_last_2h' => $this->departures($terminal)->count(),
            ],
        ];
    }

    /** Average gap between recent departures at this terminal, or the default. */
    private function minutesPerDeparture(Terminal $terminal): float
    {
        $times = $this->departures($terminal)->sort()->values();
        if ($times->count() < 2) {
            return self::DEFAULT_MINUTES_PER_PLACE;
        }

        return max(1.0, $times->first()->diffInSeconds($times->last()) / 60 / ($times->count() - 1));
    }

    private function departures(Terminal $terminal)
    {
        return once(fn () => QueueLog::where('terminal_id', $terminal->id)->whereIn('event', self::DEPARTURE_EVENTS)
            ->where('created_at', '>=', now()->subHours(2))->pluck('created_at'));
    }
}
