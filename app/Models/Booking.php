<?php

namespace App\Models;

use App\Observers\AuditObserver;
use App\Services\RewardService;
use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

/**
 * @property Carbon|null $dropped_off_at
 */
#[ObservedBy([AuditObserver::class])]
class Booking extends Model
{
    use HasCustomSoftDeletes, HasSpatial, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected $hidden = ['boarding_pin'];

    protected static function booted(): void
    {
        // Phase 23: points earned, rewards paid to the driver, or given back when a ride does not happen.
        static::updated(function (Booking $booking) {
            if ($booking->wasChanged('status')) {
                app(RewardService::class)->onStatusChanged($booking);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'calculated_fare' => 'decimal:2',
            'fare_at_dropoff' => 'boolean',
            'fare_ceiling' => 'decimal:2',
            'fare_set_at' => 'datetime',
            'assistance' => 'array',
            'discount_amount_applied' => 'decimal:2',
            'reward_discount' => 'decimal:2',
            'reward_points' => 'integer',
            'pickup_distance_offset_meters' => 'decimal:2',
            'origin_risk_score' => 'integer',
            'has_baggage' => 'boolean',
            'driver_arrived_at' => 'datetime',
            'boarded_at' => 'datetime',
            'trip_shared_at' => 'datetime',
            'dropped_off_at' => 'datetime',
            'pickup_location' => Point::class,
            'dropoff_location' => Point::class,
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class, 'trip_id');
    }

    /** @return BelongsTo<User, $this> */
    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'booking_id');
    }

    /** Phase 45.7: pesos the driver must not collect: paid by GCash or Maya, or held in or paid by Pitaka. */
    public function paidInApp(): float
    {
        $payments = $this->relationLoaded('payments') ? $this->payments : $this->payments()->get();

        return round((float) $payments->filter(fn (Payment $p) => in_array($p->payment_method, ['GCASH', 'MAYA', 'PITAKA'], true)
            && ($p->status === 'PAID' || ($p->status === 'PENDING' && $p->payment_method === 'PITAKA')))->sum('amount'), 2);
    }

    public function dispatchLogs(): HasMany
    {
        return $this->hasMany(DispatchLog::class, 'booking_id');
    }

    public function rating(): HasOne
    {
        return $this->hasOne(RatingFeedback::class, 'booking_id');
    }

    /** Phase 24: set when this booking is a pabili or padala. */
    /** @return HasOne<Errand, $this> */
    public function errand(): HasOne
    {
        return $this->hasOne(Errand::class, 'booking_id');
    }
}
