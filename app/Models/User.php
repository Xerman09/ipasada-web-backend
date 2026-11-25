<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Observers\AuditObserver;
use App\Traits\HasCustomSoftDeletes;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[ObservedBy([AuditObserver::class])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasCustomSoftDeletes, HasFactory, HasUuids, Notifiable;

    protected $fillable = [
        'full_name',
        'phone_number',
        'phone_verified_at',
        'email',
        'password',
        'role',
        'toda_id',
        'device_fingerprint',
        'fcm_token',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'fcm_token',
        'device_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function hasRole(UserRole|string ...$roles): bool
    {
        foreach ($roles as $role) {
            $value = $role instanceof UserRole ? $role->value : $role;
            if ($this->role?->value === $value) {
                return true;
            }
        }

        return false;
    }

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function driverProfile(): HasOne
    {
        return $this->hasOne(DriverProfile::class, 'user_id');
    }

    public function passengerProfile(): HasOne
    {
        return $this->hasOne(PassengerProfile::class, 'user_id');
    }

    public function todaMemberships(): HasMany
    {
        return $this->hasMany(DriverTodaMembership::class, 'driver_id');
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class, 'driver_id');
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(DriverWallet::class, 'driver_id');
    }

    public function consents(): HasMany
    {
        return $this->hasMany(UserConsent::class, 'user_id');
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(UserEmergencyContact::class, 'user_id');
    }
}
