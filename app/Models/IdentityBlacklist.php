<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdentityBlacklist extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** SHA-256 of an ID number, ignoring case, spaces and dashes. Raw numbers are never stored. */
    public static function hashIdentifier(string $value): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value)));
    }

    public static function hasLicense(string $licenseNumber): bool
    {
        return static::where('license_number_hash', static::hashIdentifier($licenseNumber))->exists();
    }

    public function blacklistedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blacklisted_by');
    }
}
