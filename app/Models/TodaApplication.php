<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A TODA's request to join iPasada, sent from the public form and approved or rejected by an admin.
 * The *_file_path columns are private_vault keys; serve them only through temporaryUrl().
 */
class TodaApplication extends Model
{
    use HasUuids;

    public const DOCUMENTS = [
        'accreditation' => ['accreditation_file_path', 'TODA accreditation or LGU registration'],
        'president_id' => ['president_id_file_path', 'President’s government ID'],
    ];

    protected $guarded = ['id'];

    protected $hidden = ['password', 'accreditation_file_path', 'president_id_file_path'];

    protected function casts(): array
    {
        return [
            'boundary_points' => 'array',
            'member_count' => 'integer',
            'password' => 'hashed',
            'consented_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'PENDING';
    }
}
