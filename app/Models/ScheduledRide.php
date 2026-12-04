<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;

/** One ride booked for later (Phase 20). Becomes a normal booking 10 minutes before pickup. */
class ScheduledRide extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'pickup_at' => 'datetime',
            'claimed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'has_baggage' => 'boolean',
            'assistance' => 'array',
            'estimated_fare' => 'float',
        ];
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function recurringRide(): BelongsTo
    {
        return $this->belongsTo(RecurringRide::class);
    }

    public function pickupPoint(): Point
    {
        return new Point((float) $this->pickup_latitude, (float) $this->pickup_longitude, 4326);
    }

    public function dropoffPoint(): Point
    {
        return new Point((float) $this->dropoff_latitude, (float) $this->dropoff_longitude, 4326);
    }

    /** What the passenger app shows. */
    public function toPassengerApi(): array
    {
        $vehicle = $this->driver_id ? Vehicle::where('driver_id', $this->driver_id)->where('is_active', true)->latest()->first() : null;
        $body = $this->driver_id ? DriverTodaMembership::where('driver_id', $this->driver_id)->where('is_active', true)->value('body_number') : null;

        return [
            ...$this->common(),
            'driver' => $this->driver ? ['first_name' => Str::before((string) $this->driver->full_name, ' '), 'body_number' => $body, 'plate_number' => $vehicle?->plate_number] : null,
            'booking_id' => $this->booking_id,
            'repeats' => (bool) $this->recurring_ride_id,
        ];
    }

    /** What the rider app shows: first name only, never the phone number. */
    public function toDriverApi(User $viewer): array
    {
        return [
            ...$this->common(),
            'passenger' => ['first_name' => $this->passenger?->first_name ?: Str::before((string) $this->passenger?->full_name, ' ')],
            'mine' => $this->driver_id === $viewer->id,
        ];
    }

    private function common(): array
    {
        return [
            'id' => $this->id,
            'pickup_at' => $this->pickup_at->toIso8601String(),
            'status' => $this->status,
            'status_note' => $this->status_note,
            'pickup' => ['latitude' => (float) $this->pickup_latitude, 'longitude' => (float) $this->pickup_longitude, 'address' => $this->pickup_address],
            'dropoff' => ['latitude' => (float) $this->dropoff_latitude, 'longitude' => (float) $this->dropoff_longitude, 'address' => $this->dropoff_address],
            'pickup_note' => $this->pickup_note,
            'has_baggage' => $this->has_baggage,
            'assistance' => $this->assistance ?? [],
            'estimated_fare' => $this->estimated_fare,
            'accepted' => (bool) $this->driver_id,
        ];
    }
}
