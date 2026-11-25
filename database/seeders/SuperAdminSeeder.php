<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $password = env('SUPER_ADMIN_PASSWORD');

        if (! $password) {
            throw new RuntimeException('Set SUPER_ADMIN_PASSWORD in .env before seeding the SUPER_ADMIN account.');
        }

        User::updateOrCreate(
            ['phone_number' => env('SUPER_ADMIN_PHONE', '+639000000000')],
            [
                'full_name' => 'iTrike Super Admin',
                'email' => env('SUPER_ADMIN_EMAIL', 'superadmin@itrike.local'),
                'password' => Hash::make($password), // bcrypt
                'role' => UserRole::SUPER_ADMIN,
                'phone_verified_at' => now(),
                'is_active' => true,
            ],
        );
    }
}
