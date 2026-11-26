<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\SosStatusChanged;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\SosIncident;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Models\Vehicle;
use App\Services\SmsService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Mockery;
use Tests\TestCase;

class SosTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<array{0: string, 1: string}> phone, message */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([SosStatusChanged::class]);
        config(['services.tracking.base_url' => 'https://itrike.ph/track']);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $sms = Mockery::mock(SmsService::class);
        $sms->shouldReceive('send')->andReturnUsing(function (string $to, string $message) {
            $this->texts[] = [$to, $message];

            return true;
        });
        $this->app->instance(SmsService::class, $sms);
    }

    private function user(UserRole $role, string $name): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6390070000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    private function contact(User $user, string $name): void
    {
        UserEmergencyContact::create(['user_id' => $user->id, 'contact_name' => $name, 'contact_phone' => '+6390070009'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT)]);
    }

    /** An IN_PROGRESS trip; returns [trip, driver, passenger, booking]. */
    private function trip(): array
    {
        $driver = $this->user(UserRole::DRIVER, 'Driver Dan');
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'SOS1', 'verification_status' => 'APPROVED']);
        $vehicle = Vehicle::create(['driver_id' => $driver->id, 'plate_number' => '911-SOS', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
        $passenger = $this->user(UserRole::PASSENGER, 'Rider Rosa');
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'IN_PROGRESS', 'started_at' => now()]);
        $p = $this->terminal->location;
        $booking = Booking::create(['trip_id' => $trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.02, $p->longitude, 4326),
            'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => 'BOARDED']);

        return [$trip, $driver, $passenger, $booking];
    }

    private function sos(User $user, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/sos', ['latitude' => 14.0731, 'longitude' => 121.3260, ...$body]);
    }

    public function test_passenger_sos_alerts_the_command_center_and_texts_contacts_the_tracking_link(): void
    {
        [$trip, , $passenger, $booking] = $this->trip();
        $this->contact($passenger, 'Mama');
        $this->contact($passenger, 'Kuya');

        $res = $this->sos($passenger)->assertCreated()
            ->assertJsonPath('status', 'TRIGGERED')->assertJsonPath('trip_id', $trip->id)->assertJsonPath('contacts_notified', 2)
            ->assertJsonPath('tracking_url', "https://itrike.ph/track/{$booking->share_token}");

        $incident = SosIncident::findOrFail($res->json('incident_id'));
        $this->assertSame($passenger->id, $incident->reported_by_user_id);
        $this->assertEqualsWithDelta(14.0731, $incident->location->latitude, 1e-6);
        Event::assertDispatched(SosStatusChanged::class, fn ($e) => $e->incident->id === $incident->id
            && $e->broadcastOn()[0]->name === 'private-command-center'
            && $e->broadcastWith()['priority'] === 'HIGH'
            && $e->broadcastWith()['reporter']['role'] === 'PASSENGER');

        $this->assertCount(2, $this->texts);
        $this->assertStringContainsString('Rider Rosa pressed the emergency button during a tricycle ride', $this->texts[0][1]);
        $this->assertStringContainsString("https://itrike.ph/track/{$booking->share_token}", $this->texts[0][1]);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'sos_triggered', 'model_id' => $incident->id]);
    }

    public function test_the_driver_can_raise_sos_too_and_their_contacts_get_the_trip_link(): void
    {
        [$trip, $driver, , $booking] = $this->trip();
        $this->contact($driver, 'Wife');
        $driver->driverProfile->update(['verification_status' => 'SUSPENDED']);   // SOS is never blocked by account status

        $this->sos($driver)->assertCreated()->assertJsonPath('trip_id', $trip->id)
            ->assertJsonPath('tracking_url', "https://itrike.ph/track/{$booking->share_token}");
        $this->assertStringContainsString('Driver Dan', $this->texts[0][1]);
    }

    public function test_without_a_trip_the_text_carries_a_map_link(): void
    {
        $passenger = $this->user(UserRole::PASSENGER, 'Walking Wena');
        $this->contact($passenger, 'Friend');

        $this->sos($passenger)->assertCreated()->assertJsonPath('trip_id', null)->assertJsonPath('tracking_url', null);
        $this->assertStringContainsString('https://maps.google.com/?q=14.073100,121.326000', $this->texts[0][1]);
        $this->assertStringNotContainsString('during a tricycle ride', $this->texts[0][1]);
    }

    public function test_pressing_again_within_two_minutes_updates_the_same_incident_without_texting_again(): void
    {
        [, , $passenger] = $this->trip();
        $this->contact($passenger, 'Mama');

        $first = $this->sos($passenger)->assertCreated()->json('incident_id');
        $this->sos($passenger, ['latitude' => 14.0740])->assertOk()->assertJsonPath('repeated', true)->assertJsonPath('incident_id', $first);

        $this->assertSame(1, SosIncident::count());
        $this->assertEqualsWithDelta(14.0740, SosIncident::first()->location->latitude, 1e-6);
        $this->assertCount(1, $this->texts);

        $this->travel(3)->minutes();
        $this->sos($passenger)->assertCreated();
        $this->assertSame(2, SosIncident::count());
    }

    public function test_cannot_attach_sos_to_someone_elses_trip(): void
    {
        [$trip] = $this->trip();
        $stranger = $this->user(UserRole::PASSENGER, 'Stranger');

        $this->sos($stranger, ['trip_id' => $trip->id])->assertForbidden();
        $this->assertSame(0, SosIncident::count());

        $admin = $this->user(UserRole::ADMIN, 'Admin');
        $this->sos($admin)->assertForbidden();
    }

    public function test_emergency_contacts_up_to_three(): void
    {
        $p = $this->user(UserRole::PASSENGER, 'Owner');
        $this->actingAs($p, 'sanctum');

        foreach (['+639171110001', '+639171110002', '+639171110003'] as $i => $phone) {
            $this->postJson('/api/v1/me/emergency-contacts', ['contact_name' => "C{$i}", 'contact_phone' => $phone])->assertCreated();
        }
        $this->postJson('/api/v1/me/emergency-contacts', ['contact_name' => 'C4', 'contact_phone' => '+639171110004'])->assertStatus(422);
        $this->postJson('/api/v1/me/emergency-contacts', ['contact_name' => 'Bad', 'contact_phone' => '0917'])->assertStatus(422);
        $this->getJson('/api/v1/me/emergency-contacts')->assertOk()->assertJsonCount(3);

        $id = UserEmergencyContact::where('user_id', $p->id)->value('id');
        $other = $this->user(UserRole::PASSENGER, 'Other');
        $this->app['auth']->forgetGuards();
        $this->actingAs($other, 'sanctum')->deleteJson("/api/v1/me/emergency-contacts/{$id}")->assertNotFound();
        $this->postJson('/api/v1/me/emergency-contacts', ['contact_name' => 'Me', 'contact_phone' => $other->phone_number])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->actingAs($p, 'sanctum')->deleteJson("/api/v1/me/emergency-contacts/{$id}")->assertOk();
        $this->getJson('/api/v1/me/emergency-contacts')->assertJsonCount(2);
    }
}
