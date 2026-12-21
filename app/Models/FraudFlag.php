<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One fraud signal found by the scan, waiting for (or after) an admin's review. */
class FraudFlag extends Model
{
    use HasUuids;

    public const LABELS = [
        'SHARED_DEVICE' => 'Several accounts on one phone',
        'FREQUENT_PAIR' => 'Same driver and passenger again and again',
        'FAKE_GPS' => 'Faked GPS',
        'HIGH_RISK_BOOKINGS' => 'Repeated high-risk bookings',
        'PAYMENT_MISMATCH' => 'Online payment does not match',
        'REFERRAL_BURST' => 'Many friends signed up with one code',
        'SIGNUP_BURST' => 'Many sign-ups from one network',
        'PITAKA' => 'Pitaka over a limit or used unusually',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'reviewed_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function relatedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'related_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
