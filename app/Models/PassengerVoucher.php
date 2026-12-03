<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** ₱ or % off one ride, from a promo code or a referral (Phase 23). */
class PassengerVoucher extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount_off' => 'decimal:2', 'max_off' => 'decimal:2', 'min_fare' => 'decimal:2', 'percent_off' => 'integer',
            'expires_at' => 'datetime', 'used_at' => 'datetime',
        ];
    }

    /** The discount on a fare of $total, or null when the fare is below the minimum. */
    public function discountOn(float $total): ?float
    {
        if ($this->min_fare !== null && $total < (float) $this->min_fare) {
            return null;
        }
        $off = $this->amount_off !== null
            ? (float) $this->amount_off
            : round($total * $this->percent_off / 100, 2);
        if ($this->max_off !== null) {
            $off = min($off, (float) $this->max_off);
        }

        return round(min($off, $total), 2);
    }

    public static function offText($amount, $percent, $max, $min): string
    {
        $p = fn ($v) => '₱'.rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
        $text = $amount !== null ? $p($amount).' off' : $percent.'% off'.($max !== null ? ', up to '.$p($max) : '');

        return $text.($min !== null && (float) $min > 0 ? ' a fare of '.$p($min).' or more' : '');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'source' => $this->source, 'label' => $this->label,
            'amount_off' => $this->amount_off !== null ? (float) $this->amount_off : null, 'percent_off' => $this->percent_off,
            'max_off' => $this->max_off !== null ? (float) $this->max_off : null, 'min_fare' => $this->min_fare !== null ? (float) $this->min_fare : null,
            'toda_id' => $this->toda_id, 'description' => self::offText($this->amount_off, $this->percent_off, $this->max_off, $this->min_fare),
            'expires_at' => $this->expires_at->toIso8601String(),
        ];
    }
}
