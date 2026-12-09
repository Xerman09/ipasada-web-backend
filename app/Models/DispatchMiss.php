<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A ride that found no driver (Phase 32.3). */
class DispatchMiss extends Model
{
    use HasUuids;

    /** Nobody was waiting when the passenger booked, so no booking was made. */
    public const NONE_WAITING = 'NONE_WAITING';

    /** The booking was offered, but every driver let it time out or declined. */
    public const NONE_ACCEPTED = 'NONE_ACCEPTED';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** Never throws: counting a miss must not change what the passenger sees. */
    public static function record(?string $todaId, string $reason, ?string $bookingId = null): void
    {
        rescue(fn () => self::create(['toda_id' => $todaId, 'reason' => $reason, 'booking_id' => $bookingId]), null, false);
    }
}
