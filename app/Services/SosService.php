<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Events\SosStatusChanged;
use App\Models\Booking;
use App\Models\SosIncident;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Support\Text;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Dual-sided SOS (Task 7.2): either the passenger or the driver can raise an alarm.
 * The incident goes to the command center at once, and the reporter's emergency
 * contacts get an SMS with the live tracking link.
 */
class SosService
{
    /** A second press within this window returns the same incident instead of re-alerting. */
    public const REPEAT_WINDOW_SECONDS = 120;

    public function __construct(
        private readonly SmsService $sms,
        private readonly ActivityLoggerService $logger,
    ) {}

    /**
     * @return array{incident: SosIncident, contacts_notified: int, tracking_url: ?string, repeated: bool}
     */
    public function triggerSos(User $user, ?string $tripId, Point $currentLocation): array
    {
        $trip = $tripId ? Trip::find($tripId) : $this->activeTripOf($user);
        if ($tripId && (! $trip || ! $this->isOnTrip($user, $trip))) {
            abort(403, 'You are not on this trip.');
        }

        $recent = SosIncident::where('reported_by_user_id', $user->id)->where('status', 'TRIGGERED')
            ->where('trip_id', $trip?->id)->where('created_at', '>=', now()->subSeconds(self::REPEAT_WINDOW_SECONDS))->latest()->first();
        if ($recent) {
            // Keep the location fresh, but do not text everyone again.
            $recent->update(['location' => $currentLocation]);
            SosStatusChanged::safeDispatch($recent->fresh());

            return ['incident' => $recent, 'contacts_notified' => 0, 'tracking_url' => $this->trackingUrl($user, $trip), 'repeated' => true];
        }

        $incident = SosIncident::create([
            'trip_id' => $trip?->id,
            'reported_by_user_id' => $user->id,
            'location' => $currentLocation,
            'status' => 'TRIGGERED',
        ]);

        SosStatusChanged::safeDispatch($incident);

        $url = $this->trackingUrl($user, $trip);
        $where = $url ?? sprintf('https://maps.google.com/?q=%.6f,%.6f', $currentLocation->latitude, $currentLocation->longitude);
        // Contacts get the text in the reporter's language: they are usually family.
        $vars = ['name' => $user->full_name ?? 'An iTrike user', 'where' => $where];
        $message = $trip
            ? Text::for($user, 'iTrike SOS: {name} pressed the emergency button during a tricycle ride. Live location: {where} If you cannot reach them, call 911.', $vars)
            : Text::for($user, 'iTrike SOS: {name} pressed the emergency button. Live location: {where} If you cannot reach them, call 911.', $vars);

        $contacts = UserEmergencyContact::where('user_id', $user->id)->get();
        $notified = $contacts->filter(fn (UserEmergencyContact $c) => $this->sms->send($c->contact_phone, $message))->count();

        $this->logger->log('sos_triggered', $incident, null, [
            'trip_id' => $trip?->id, 'role' => $user->role->value, 'contacts' => $contacts->count(), 'sms_sent' => $notified,
        ]);

        return ['incident' => $incident, 'contacts_notified' => $notified, 'tracking_url' => $url, 'repeated' => false];
    }

    /** https://itrike.ph/track/{share_token} for the trip, using the reporter's own booking when they are a passenger. */
    public function trackingUrl(User $user, ?Trip $trip): ?string
    {
        if (! $trip) {
            return null;
        }

        $booking = Booking::where('trip_id', $trip->id)
            ->orderByRaw('passenger_id = ? DESC', [$user->id])
            ->orderByRaw("FIELD(status, 'BOARDED', 'ACCEPTED', 'COMPLETED') ASC")
            ->first();

        return $booking ? rtrim((string) config('services.tracking.base_url'), '/').'/'.$booking->share_token : null;
    }

    private function activeTripOf(User $user): ?Trip
    {
        $active = ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'];

        if ($user->hasRole(UserRole::DRIVER)) {
            return Trip::where('driver_id', $user->id)->whereIn('status', $active)->latest()->first();
        }

        return Trip::whereIn('status', $active)
            ->whereHas('bookings', fn ($q) => $q->where('passenger_id', $user->id)->whereIn('status', ['ACCEPTED', 'BOARDED']))
            ->latest()->first();
    }

    private function isOnTrip(User $user, Trip $trip): bool
    {
        return $trip->driver_id === $user->id || $trip->bookings()->where('passenger_id', $user->id)->exists();
    }
}
