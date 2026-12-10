<?php

namespace App\Services;

use App\Contracts\KycProvider;
use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Exceptions\KycProviderException;
use App\Exceptions\QueueJoinException;
use App\Models\DriverDocument;
use App\Models\DriverTodaMembership;
use App\Models\QueueLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Support\Text;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Geofenced FIFO terminal queue (Task 4.2).
 *
 * Checks run cheapest first: eligibility, mock GPS, geofence, then the paid
 * pre-shift selfie match (Gate 6), and finally the atomic placement.
 */
class TerminalQueueService
{
    public const FACE_MATCH_THRESHOLD = 90.0;

    /** Queue slots that hold a place in line. */
    public const LIVE_STATUSES = ['WAITING', 'OFFERED'];

    /** Gate 6 compares the selfie with the license photo an iTrike administrator verified. */
    public const NO_VERIFIED_LICENSE = 'Your license photo has not been verified by iTrike yet, so your selfie cannot be checked. Ask your TODA to contact iTrike support.';

    public static function hasVerifiedLicense(User $driver): bool
    {
        return DriverDocument::where('driver_id', $driver->id)->where('document_type', 'LTO_LICENSE')->where('is_verified', true)->exists();
    }

    /** Latest GPS fix per driver, read by the geofence watchdog (Task 4.3). */
    public const LOCATION_KEY = 'driver:location:%s';

    public const LOCATION_TTL_SECONDS = 600;

    /**
     * QR check-in is the fallback when indoor GPS drifts: scanning the terminal's poster
     * proves presence, so GPS only has to be within this many metres (or the geofence, if larger).
     */
    public const QR_CHECKIN_MAX_DRIFT_METERS = 300;

    /**
     * Mid-shift selfie check (Phase 19): at a random time 3 to 4 hours after joining (or after the
     * last check), a driver waiting in line is asked for a new selfie and has 10 minutes to send it,
     * or they leave the line. Proves the approved driver is still the one driving.
     */
    public const SELFIE_CHECK_MIN_MINUTES = 180;

    public const SELFIE_CHECK_MAX_MINUTES = 240;

    public const SELFIE_CHECK_WINDOW_MINUTES = 10;

    public function __construct(
        private readonly KycProvider $kyc,
        private readonly ActivityLoggerService $logger,
    ) {}

    /**
     * @param  string  $selfieImagePath  private_vault key of the live selfie taken at the terminal
     * @param  'GPS'|'QR'  $checkInMethod  QR = the driver scanned the terminal's TERMINAL_CHECKIN poster
     *
     * @throws QueueJoinException
     */
    public function joinQueue(User $driverUser, string $terminalId, Point $currentLocation, bool $isGpsMocked, string $selfieImagePath, string $checkInMethod = 'GPS'): TerminalQueue
    {
        $terminal = Terminal::find($terminalId);
        $this->assertEligible($driverUser, $terminal);

        if ($isGpsMocked) {
            $this->logger->log('queue_join_mock_gps_blocked', $terminal, null, [
                'driver_id' => $driverUser->id,
                'lat' => $currentLocation->latitude,
                'lng' => $currentLocation->longitude,
            ]);
            throw new QueueJoinException(QueueJoinException::MOCK_GPS, 'Turn off mock location apps to join the queue. This attempt was recorded.');
        }

        $distance = $this->distanceMeters($terminal, $currentLocation);
        $limit = self::allowedDistance($terminal, $checkInMethod);
        if ($distance === null || $distance > $limit) {
            throw new QueueJoinException(QueueJoinException::OUTSIDE_GEOFENCE, sprintf(
                $checkInMethod === 'QR'
                    ? 'Driver outside terminal geofence. You are about %d m from %s, too far for a QR check-in (limit %d m).'
                    : 'Driver outside terminal geofence. You are about %d m from %s; come within %d m to join.',
                (int) round($distance ?? 0), $terminal->name, $limit,
            ));
        }

        $this->assertFaceMatches($driverUser, $terminal, $selfieImagePath);
        $this->rememberLocation($driverUser, $currentLocation);

        try {
            $entry = Cache::lock("lock:terminal_queue:{$terminal->id}", 10)->block(5, fn () => $this->place($driverUser, $terminal, $checkInMethod));
        } catch (LockTimeoutException) {
            throw new QueueJoinException(QueueJoinException::QUEUE_BUSY, 'The queue is busy. Try again in a moment.', 409);
        }

        TerminalQueueUpdated::safeDispatch($terminal->id, 'joined');
        $entry->update(['next_selfie_check_at' => self::nextSelfieCheck(), 'selfie_check_due_at' => null]);

        return $entry;
    }

    /**
     * Takes a driver out of line and moves everyone behind them up one place.
     * Runs under the same lock as joining. Returns false when the slot was no longer
     * in $onlyIfStatus (for example the driver was offered a trip meanwhile).
     *
     * @param  list<string>  $onlyIfStatus
     */
    public function removeFromQueue(TerminalQueue $entry, string $event, ?string $notes = null, string $newStatus = 'OFFLINE', array $onlyIfStatus = self::LIVE_STATUSES): bool
    {
        $removed = Cache::lock("lock:terminal_queue:{$entry->terminal_id}", 10)->block(5, fn () => DB::transaction(function () use ($entry, $event, $notes, $newStatus, $onlyIfStatus) {
            $current = TerminalQueue::whereKey($entry->id)->lockForUpdate()->first();
            if (! $current || ! in_array($current->status, $onlyIfStatus, true)) {
                return false;
            }

            $position = $current->queue_position;
            $current->update(['status' => $newStatus]);

            TerminalQueue::where('terminal_id', $current->terminal_id)
                ->whereIn('status', self::LIVE_STATUSES)
                ->where('queue_position', '>', $position)
                ->decrement('queue_position');

            QueueLog::create(['terminal_id' => $current->terminal_id, 'driver_id' => $current->driver_id, 'event' => $event, 'notes' => $notes]);

            return true;
        }));

        if ($removed) {
            $entry->refresh();
        }

        return $removed;
    }

    /**
     * Sends a driver to the back of the line (Task 6.2: an offer timed out or was declined).
     * Everyone behind them moves up one place and the slot becomes WAITING at MAX + 1.
     */
    public function demoteToBack(TerminalQueue $entry, string $event, ?string $notes = null): bool
    {
        return Cache::lock("lock:terminal_queue:{$entry->terminal_id}", 10)->block(5, fn () => DB::transaction(function () use ($entry, $event, $notes) {
            $current = TerminalQueue::whereKey($entry->id)->lockForUpdate()->first();
            if (! $current || ! in_array($current->status, self::LIVE_STATUSES, true)) {
                return false;
            }

            TerminalQueue::where('terminal_id', $current->terminal_id)->whereIn('status', self::LIVE_STATUSES)
                ->where('queue_position', '>', $current->queue_position)->lockForUpdate()
                ->decrement('queue_position');

            $last = (int) TerminalQueue::where('terminal_id', $current->terminal_id)->whereIn('status', self::LIVE_STATUSES)
                ->whereKeyNot($current->id)->max('queue_position');
            $current->update(['status' => 'WAITING', 'queue_position' => $last + 1]);

            QueueLog::create(['terminal_id' => $current->terminal_id, 'driver_id' => $current->driver_id, 'event' => $event,
                'notes' => trim(($notes ?? '').' Moved to #'.($last + 1).'.')]);

            return true;
        }));
    }

    /**
     * Puts a driver back at #1 (Task 6.4: their passenger was a no-show, so they keep their
     * place). Everyone in line moves down one; the slot becomes WAITING with a fresh heartbeat.
     */
    public function restoreToFront(TerminalQueue $entry, string $event, ?string $notes = null): bool
    {
        return Cache::lock("lock:terminal_queue:{$entry->terminal_id}", 10)->block(5, fn () => DB::transaction(function () use ($entry, $event, $notes) {
            $current = TerminalQueue::whereKey($entry->id)->lockForUpdate()->first();
            if (! $current || in_array($current->status, self::LIVE_STATUSES, true)) {
                return false;
            }
            // The driver must not already hold a live slot somewhere else.
            if (TerminalQueue::where('driver_id', $current->driver_id)->whereIn('status', self::LIVE_STATUSES)->exists()) {
                return false;
            }

            TerminalQueue::where('terminal_id', $current->terminal_id)->whereIn('status', self::LIVE_STATUSES)
                ->lockForUpdate()->increment('queue_position');
            $current->update(['status' => 'WAITING', 'queue_position' => 1, 'last_heartbeat_at' => now()]);

            QueueLog::create(['terminal_id' => $current->terminal_id, 'driver_id' => $current->driver_id, 'event' => $event, 'notes' => $notes]);

            return true;
        }));
    }

    /** Why this driver could not join this terminal's queue right now, or null if they can (before location and selfie checks). */
    public function eligibilityProblem(User $driver, ?Terminal $terminal): ?QueueJoinException
    {
        try {
            $this->assertEligible($driver, $terminal);
        } catch (QueueJoinException $e) {
            return $e;
        }

        return null;
    }

    /** How far from the terminal a driver may be: its geofence, or the QR drift allowance for QR check-ins. */
    public static function allowedDistance(Terminal $terminal, string $checkInMethod): int
    {
        return $checkInMethod === 'QR'
            ? max($terminal->geofence_radius_meters, self::QR_CHECKIN_MAX_DRIFT_METERS)
            : $terminal->geofence_radius_meters;
    }

    /** Records a heartbeat (and GPS fix) for the driver's live queue slot. */
    public function heartbeat(TerminalQueue $entry, Point $location): void
    {
        $entry->update(['last_heartbeat_at' => now()]);
        $this->rememberLocation($entry->driver, $location);
        $this->checkSelfieDue($entry);
    }

    public static function nextSelfieCheck(): Carbon
    {
        return now()->addMinutes(random_int(self::SELFIE_CHECK_MIN_MINUTES, self::SELFIE_CHECK_MAX_MINUTES));
    }

    /**
     * Asks for the mid-shift selfie when it is time, or takes the driver out of line when the
     * 10 minutes ran out. Only while WAITING: never during an offer or a trip.
     *
     * @return 'REQUESTED'|'MISSED'|null
     */
    public function checkSelfieDue(TerminalQueue $entry): ?string
    {
        if ($entry->status !== 'WAITING') {
            return null;
        }
        if ($entry->selfie_check_due_at && $entry->selfie_check_due_at->isPast()) {
            $this->removeFromQueue($entry, 'SELFIE_CHECK_MISSED', 'Did not send the mid-shift selfie within '.self::SELFIE_CHECK_WINDOW_MINUTES.' minutes.');
            $this->logger->log('selfie_check_missed', $entry, null, ['driver_id' => $entry->driver_id]);
            TerminalQueueUpdated::safeDispatch($entry->terminal_id, 'selfie_check_missed');

            return 'MISSED';
        }
        if (! $entry->selfie_check_due_at && $entry->next_selfie_check_at && $entry->next_selfie_check_at->isPast()) {
            $entry->update(['selfie_check_due_at' => now()->addMinutes(self::SELFIE_CHECK_WINDOW_MINUTES)]);
            rescue(fn () => app(PushNotificationService::class)->send($entry->driver, Text::for($entry->driver, 'Quick selfie check'),
                Text::for($entry->driver, 'Take a selfie in the app within {minutes} minutes to keep your place in line.', ['minutes' => self::SELFIE_CHECK_WINDOW_MINUTES]), ['type' => 'SELFIE_CHECK']), report: true);

            return 'REQUESTED';
        }

        return null;
    }

    /**
     * The mid-shift selfie: compared with the verified license photo like the pre-shift one. On a
     * match the next check is set 3 to 4 hours later.
     *
     * @throws QueueJoinException on a mismatch (the driver can try again until the time runs out)
     */
    public function completeSelfieCheck(TerminalQueue $entry, string $selfiePath): void
    {
        abort_unless($entry->selfie_check_due_at, 409, 'No selfie check is needed right now.');
        $this->assertFaceMatches($entry->driver, $entry->terminal, $selfiePath);
        $entry->update(['selfie_check_due_at' => null, 'next_selfie_check_at' => self::nextSelfieCheck()]);
        $this->logger->log('selfie_check_passed', $entry, null, ['driver_id' => $entry->driver_id]);
    }

    /** Metres from the terminal using the checklist's ST_Distance_Sphere query (MySQL 8). */
    public function distanceMeters(Terminal $terminal, Point $location): ?float
    {
        $row = DB::selectOne(
            'SELECT ST_Distance_Sphere(location, ST_SRID(Point(?, ?), 4326)) AS meters FROM terminals WHERE id = ? AND is_delete = 0',
            [$location->longitude, $location->latitude, $terminal->id],
        );

        return $row?->meters === null ? null : (float) $row->meters;
    }

    private function assertEligible(User $driver, ?Terminal $terminal): void
    {
        if (! $terminal || ! $terminal->is_active) {
            throw new QueueJoinException(QueueJoinException::TERMINAL_CLOSED, 'This terminal is not open for queueing.');
        }

        if (! $driver->hasRole(UserRole::DRIVER) || $driver->driverProfile?->verification_status !== 'APPROVED') {
            throw new QueueJoinException(QueueJoinException::NOT_ELIGIBLE, 'Only approved drivers can join a terminal queue.', 403);
        }

        $member = DriverTodaMembership::where('driver_id', $driver->id)->where('toda_id', $terminal->toda_id)
            ->where('is_active', true)->whereNotNull('approved_at')->exists();
        if (! $member) {
            throw new QueueJoinException(QueueJoinException::NOT_ELIGIBLE, 'You can only queue at terminals of your own TODA.', 403);
        }

        if ($driver->wallet?->is_locked) {
            throw new QueueJoinException(QueueJoinException::NOT_ELIGIBLE, 'Your wallet is locked because of an unpaid balance. Top up with your TODA to queue again.', 403);
        }

        $current = TerminalQueue::with('terminal:id,name')->where('driver_id', $driver->id)->whereIn('status', [...self::LIVE_STATUSES, 'ON_TRIP'])->first();
        if ($current) {
            throw new QueueJoinException(QueueJoinException::ALREADY_QUEUED, $current->status === 'ON_TRIP'
                ? 'Finish your current trip before joining a queue.'
                : "You are already #{$current->queue_position} in the queue at {$current->terminal?->name}.", 409);
        }
    }

    /** Gate 6: the live selfie must match the photo on the driver's verified license (>= 90%). */
    private function assertFaceMatches(User $driver, Terminal $terminal, string $selfiePath): void
    {
        $vault = Storage::disk('private_vault');
        $reference = DriverDocument::where('driver_id', $driver->id)->where('document_type', 'LTO_LICENSE')
            ->where('is_verified', true)->latest()->first();

        if (! $reference || ! $vault->exists($reference->file_path)) {
            throw new QueueJoinException(QueueJoinException::NOT_ELIGIBLE, self::NO_VERIFIED_LICENSE, 403);
        }
        if (! $vault->exists($selfiePath)) {
            throw new QueueJoinException(QueueJoinException::FACE_MISMATCH, 'Take a new selfie and try again.');
        }

        try {
            $score = round($this->kyc->compareFaces($vault->get($selfiePath), $vault->get($reference->file_path)), 2);
        } catch (KycProviderException $e) {
            report($e);
            throw new QueueJoinException(QueueJoinException::SELFIE_CHECK_UNAVAILABLE, 'The selfie check is unavailable right now. Try again in a few minutes.', 503);
        }

        if ($score < self::FACE_MATCH_THRESHOLD) {
            $this->logger->log('queue_join_face_mismatch', $terminal, null, ['driver_id' => $driver->id, 'face_match_score' => $score]);
            throw new QueueJoinException(QueueJoinException::FACE_MISMATCH,
                "Your selfie did not match your license photo ({$score}%). Face the camera in good light and try again.");
        }
    }

    /** Atomic FIFO placement under the Redis lock and a row lock on the terminal. */
    private function place(User $driver, Terminal $terminal, string $checkInMethod): TerminalQueue
    {
        return DB::transaction(function () use ($driver, $terminal, $checkInMethod) {
            Terminal::whereKey($terminal->id)->lockForUpdate()->first();

            $last = (int) TerminalQueue::where('terminal_id', $terminal->id)->whereIn('status', self::LIVE_STATUSES)
                ->lockForUpdate()->max('queue_position');

            $entry = TerminalQueue::create([
                'terminal_id' => $terminal->id,
                'driver_id' => $driver->id,
                'queue_position' => $last + 1,
                'status' => 'WAITING',
                'check_in_method' => $checkInMethod,
                'joined_at' => now(),
                'last_heartbeat_at' => now(),
            ]);

            QueueLog::create([
                'terminal_id' => $terminal->id,
                'driver_id' => $driver->id,
                'event' => 'JOINED_QUEUE',
                'notes' => 'Joined at position '.$entry->queue_position.($checkInMethod === 'QR' ? ' by QR check-in.' : '.'),
            ]);

            return $entry;
        });
    }

    private function rememberLocation(User $driver, Point $location): void
    {
        // Queue heartbeats count as online time for the driver-hours report.
        app(DriverActivityTracker::class)->touch($driver->id);
        rescue(fn () => Redis::setex(sprintf(self::LOCATION_KEY, $driver->id), self::LOCATION_TTL_SECONDS, json_encode([
            'lat' => $location->latitude, 'lng' => $location->longitude, 'at' => now()->toIso8601String(),
        ])), report: true);
    }
}
