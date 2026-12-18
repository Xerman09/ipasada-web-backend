<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 37.5: one block of the weekly on-call rota: a staff member, a weekday and hours (Manila time). */
class SupportOnCallShift extends Model
{
    use HasUuids;

    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'start_hour' => 'integer', 'end_hour' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function hoursLabel(): string
    {
        $fmt = fn (int $h) => $h === 0 || $h === 24 ? 'midnight' : ($h === 12 ? 'noon' : ($h % 12).($h < 12 ? ' AM' : ' PM'));

        return $this->start_hour === 0 && $this->end_hour === 24 ? 'All day' : $fmt($this->start_hour).' to '.$fmt($this->end_hour);
    }
}
