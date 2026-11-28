<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A drop-off the passenger saved: Home, Work (one each) or any other named place. */
class PassengerSavedPlace extends Model
{
    use HasUuids;

    public const LABELS = ['HOME', 'WORK', 'OTHER'];

    /** Home and Work plus this many others. */
    public const MAX_OTHER = 8;

    protected $fillable = ['user_id', 'label', 'name', 'latitude', 'longitude'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'name' => $this->name, 'latitude' => $this->latitude, 'longitude' => $this->longitude];
    }
}
