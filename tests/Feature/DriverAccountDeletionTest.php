<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\MoneyAdjustment;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 41: drivers delete their own account in the app (both app stores require it). */
class DriverAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function driver(): User
    {
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $toda = Toda::firstOrFail();
        $driver = User::create(['full_name' => 'Pedro Driver', 'phone_number' => '+639171234500', 'email' => 'pedro@example.com',
            'password' => 'Secret-pass1', 'role' => UserRole::DRIVER, 'toda_id' => $toda->id]);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'N01-23-456789', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $toda->id, 'body_number' => '042', 'is_active' => true, 'endorsed_at' => now()]);
        DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'LTO_LICENSE', 'file_path' => "drivers/{$driver->id}/license.jpg",
            'expiration_date' => now()->addYear(), 'is_verified' => true]);
        Vehicle::create(['driver_id' => $driver->id, 'plate_number' => 'ABC123', 'mtop_number' => 'M-1', 'mtop_expiration_date' => now()->addYear(),
            'chassis_number' => 'C1', 'engine_number' => 'E1', 'is_active' => true]);
        DriverWallet::create(['driver_id' => $driver->id, 'balance' => 0]);

        return $driver;
    }

    public function test_a_driver_cannot_delete_while_working_or_with_money_not_at_zero(): void
    {
        $driver = $this->driver();
        $this->actingAs($driver, 'sanctum');
        $this->withoutMiddleware(ThrottleRequests::class); // more tries here than the 5 a minute allowed
        $delete = fn () => $this->deleteJson('/api/v1/me', ['password' => 'Secret-pass1']);

        $this->deleteJson('/api/v1/me', ['password' => 'wrong'])->assertJsonValidationErrors('password');

        $terminal = Terminal::firstOrFail();
        $queue = TerminalQueue::create(['terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now()]);
        $delete()->assertStatus(409)->assertJsonPath('message', 'Leave the terminal queue and go off shift before deleting your account.');
        $queue->update(['status' => 'OFFLINE']);

        DriverWallet::where('driver_id', $driver->id)->update(['balance' => 12.50]);
        $delete()->assertStatus(409)->assertJsonPath('message', 'Your wallet must be at ₱0 first. Settle it with your TODA or iPasada support, then try again.');
        DriverWallet::where('driver_id', $driver->id)->update(['balance' => -40]);
        $delete()->assertStatus(409);
        DriverWallet::where('driver_id', $driver->id)->update(['balance' => 0]);

        // A wallet credit waiting for approval is money still on its way to the driver.
        $adjustment = MoneyAdjustment::forceCreate(['kind' => 'WALLET_CREDIT', 'amount' => 50, 'driver_id' => $driver->id,
            'reason' => 'Missed payout', 'status' => 'PENDING', 'requested_by' => $driver->id]);
        $delete()->assertStatus(409);
        $adjustment->forceFill(['status' => 'APPLIED'])->save();

        DriverProfile::where('user_id', $driver->id)->update(['verification_status' => 'SUSPENDED']);
        $delete()->assertStatus(409);

        $this->assertFalse($driver->fresh()->is_delete);
    }

    public function test_deleting_a_driver_frees_the_number_and_body_number_and_keeps_documents(): void
    {
        $driver = $this->driver();
        $phone = $driver->phone_number;
        $token = $driver->createToken('itrike-rider')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/me', ['password' => 'Secret-pass1'])->assertOk();

        $gone = User::withoutGlobalScopes()->find($driver->id);
        $this->assertTrue($gone->is_delete);
        $this->assertSame('Deleted driver', $gone->full_name);
        $this->assertNull($gone->email);
        $this->assertNotSame($phone, $gone->phone_number);
        $this->assertSame(0, $gone->tokens()->count());
        $this->assertFalse(User::withoutGlobalScopes()->where('phone_number', $phone)->exists());

        // The body number is free for another driver in the TODA.
        $this->assertSame(0, DriverTodaMembership::where('driver_id', $driver->id)->count());
        $this->assertNull(DB::table('driver_toda_memberships')->where('driver_id', $driver->id)->value('active_body_virtual'));
        $this->assertSame(0, Vehicle::where('driver_id', $driver->id)->count());
        $this->assertSame(0, DriverProfile::where('user_id', $driver->id)->count());

        // License and papers stay for the law.
        $this->assertDatabaseHas('driver_documents', ['driver_id' => $driver->id, 'document_type' => 'LTO_LICENSE']);
        $this->assertDatabaseHas('driver_profiles', ['user_id' => $driver->id, 'license_number' => 'N01-23-456789']);
    }
}
