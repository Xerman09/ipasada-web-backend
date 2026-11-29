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

    /**
     * Uploaded papers: form key => [column, label, required, help].
     * Accreditation, the president's ID and proof of presidency are required.
     */
    public const DOCUMENTS = [
        'accreditation' => ['accreditation_file_path', 'TODA accreditation or LGU registration', true, 'Certificate of accreditation, Sangguniang Bayan resolution or franchising office permit.'],
        'president_proof' => ['president_proof_file_path', 'Proof you are the TODA president', true, 'Board resolution, certified list of officers, or minutes of the election.'],
        'president_id' => ['president_id_file_path', 'Government ID of the president', true, 'Any valid ID: driver’s license, UMID, PhilSys, passport.'],
        'registration' => ['registration_file_path', 'Association registration (optional)', false, 'DOLE, CDA or SEC certificate of registration, if the TODA has one.'],
        'member_list' => ['member_list_file_path', 'Member list (optional)', false, 'Names with body numbers and franchise (MTOP) numbers. A photo, PDF or spreadsheet.'],
    ];

    public const REGISTRATION_AGENCIES = ['DOLE' => 'DOLE (workers’ association)', 'CDA' => 'CDA (cooperative)', 'SEC' => 'SEC'];

    protected $guarded = ['id'];

    protected $hidden = ['password', 'accreditation_file_path', 'president_id_file_path', 'president_proof_file_path', 'registration_file_path', 'member_list_file_path'];

    protected function casts(): array
    {
        return [
            'boundary_points' => 'array',
            'member_count' => 'integer',
            'accreditation_valid_until' => 'date',
            'password' => 'hashed',
            'consented_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'ai_findings' => 'array',
            'ai_checked_at' => 'datetime',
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
