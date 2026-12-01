<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One Help center question and answer, for the passenger app, the Rider app, or both. */
class HelpArticle extends Model
{
    use HasUuids;

    public const APPS = ['PASSENGER' => 'Passenger app', 'DRIVER' => 'Rider app (drivers)', 'BOTH' => 'Both apps'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'sort_order' => 'integer'];
    }
}
