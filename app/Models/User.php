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
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
        'first_name',
        'middle_name',
        'last_name',
        'birth_date',
        'sex',
        'phone_number',
        'phone_verified_at',
        'email',
        'password',
        'role',
        'staff_role',
        'lgu_municipality',
        'toda_id',
        'device_fingerprint',
        'fcm_token',
        'locale',
        'notify_promos',
        'auto_share_trips',
        'default_payment_method',
        'assistance_needs',
        'text_size',
        'simple_mode',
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
            'birth_date' => 'date:Y-m-d',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'notify_promos' => 'boolean',
            'auto_share_trips' => 'boolean',
            'assistance_needs' => 'array',
            'simple_mode' => 'boolean',
            'is_store_reviewer' => 'boolean',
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

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::SUPER_ADMIN, UserRole::ADMIN);
    }

    /** TODA president whose own TODA is $todaId. */
    public function presidesOver(?string $todaId): bool
    {
        return $todaId !== null && $this->hasRole(UserRole::TODA_PRESIDENT) && $this->toda_id === $todaId;
    }

    /** TODA president of any TODA this driver has applied to or belongs to (non-deleted memberships). */
    public function presidesOverDriver(User $driver): bool
    {
        return $this->hasRole(UserRole::TODA_PRESIDENT) && $this->toda_id !== null
            && $driver->todaMemberships()->where('toda_id', $this->toda_id)->exists();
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

    /** Rides this passenger booked. */
    public function passengerBookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'passenger_id');
    }

    /** Admins per town: the towns an admin looks after (none means every town). */
    public function assignedTowns(): BelongsToMany
    {
        return $this->belongsToMany(Town::class, 'admin_towns')->withPivot('created_at');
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
