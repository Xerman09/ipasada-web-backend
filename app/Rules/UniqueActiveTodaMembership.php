<?php

namespace App\Rules;

use App\Models\DriverTodaMembership;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates a TODA id: the driver must not be an active member of any other TODA.
 * A driver may hold one active TODA membership at a time.
 */
class UniqueActiveTodaMembership implements ValidationRule
{
    public function __construct(private readonly string $driverId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $other = DriverTodaMembership::with('toda:id,name')
            ->where('driver_id', $this->driverId)
            ->where('is_active', true)
            ->where('toda_id', '!=', (string) $value)
            ->first();

        if ($other) {
            $fail('You are still an active member of '.($other->toda?->name ?? 'another TODA').'. Leave it before joining a different TODA.');
        }
    }
}
