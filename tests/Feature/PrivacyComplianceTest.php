<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DataBreach;
use App\Models\DataRequest;
use App\Models\SupportTicket;
use App\Models\SystemActivityLog;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\DataRetentionService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Phase 9: data requests, the breach record and retention (RA 10173). */
class PrivacyComplianceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->admin = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'COMPLIANCE']);
    }

    private function request(string $type, ?User $user): DataRequest
    {
        $this->actingAs($this->admin)->post('/admin/privacy/requests', [
            'type' => $type, 'requester_name' => 'Maria Santos', 'contact' => 'maria@example.com', 'account_phone' => $user?->phone_number,
            'channel' => 'EMAIL', 'received_at' => now()->toDateString(), 'details' => 'Please handle my data request.',
        ])->assertRedirect();

        return DataRequest::where('user_id', $user?->id)->latest('created_at')->firstOrFail();
    }

    public function test_a_copy_request_downloads_the_passengers_data_and_closes(): void
    {
        $passenger = User::factory()->role(UserRole::PASSENGER)->create(['full_name' => 'Maria Santos']);
        $dr = $this->request('COPY', $passenger);
        $this->assertSame([$passenger->id, now()->addDays(30)->toDateString()], [$dr->user_id, $dr->due_on->toDateString()]);

        $this->post('/admin/privacy/requests', ['type' => 'COPY', 'requester_name' => 'X', 'contact' => 'x', 'account_phone' => '+639999999999',
            'channel' => 'EMAIL', 'received_at' => now()->toDateString(), 'details' => 'Unknown number'])->assertSessionHasErrors('account_phone');

        $this->get('/admin/privacy')->assertOk()->assertSee('Maria Santos');
        $this->get("/admin/privacy/requests/{$dr->id}")->assertOk()->assertSee('Download copy');
        $json = json_decode($this->get("/admin/privacy/requests/{$dr->id}/export")->assertOk()->streamedContent(), true);
        $this->assertSame('Maria Santos', $json['account']['full_name']);
        $this->assertArrayHasKey('rides', $json);

        $this->post("/admin/privacy/requests/{$dr->id}/close", ['status' => 'DONE', 'outcome' => ''])->assertSessionHasErrors('outcome');
        $this->post("/admin/privacy/requests/{$dr->id}/close", ['status' => 'DONE', 'outcome' => 'Emailed the file on Dec 1.'])->assertRedirect();
        $this->assertSame('DONE', $dr->fresh()->status);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'data_request_export']);

        // Support staff do not see privacy pages.
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']))->get('/admin/privacy')->assertForbidden();
    }

    public function test_an_erasure_request_erases_the_passenger_and_keeps_old_audit_entries(): void
    {
        $passenger = User::factory()->role(UserRole::PASSENGER)->create(['full_name' => 'Juan Dela Cruz', 'email' => 'juan@example.com']);
        SystemActivityLog::create(['user_id' => $passenger->id, 'action' => 'profile_updated', 'new_values' => ['full_name' => 'Juan Dela Cruz']]);
        $dr = $this->request('ERASURE', $passenger);

        $this->get("/admin/privacy/requests/{$dr->id}")->assertSee('Erase account');
        $this->post("/admin/privacy/requests/{$dr->id}/erase", ['confirm' => 'yes'])->assertSessionHasErrors('confirm');
        $this->post("/admin/privacy/requests/{$dr->id}/erase", ['confirm' => 'ERASE'])->assertSessionHas('status');

        $erased = User::withoutGlobalScopes()->find($passenger->id);
        $this->assertSame('Deleted passenger', $erased->full_name);
        $this->assertNull($erased->email);
        $this->assertTrue((bool) $erased->is_delete);
        $this->assertSame('DONE', $dr->fresh()->status);
        // Decision 2026-12-01: past audit entries are not edited.
        $this->assertSame('Juan Dela Cruz', SystemActivityLog::where('action', 'profile_updated')->sole()->new_values['full_name']);

        // A driver cannot be erased from a data request.
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $dr2 = $this->request('ERASURE', $driver);
        $this->get("/admin/privacy/requests/{$dr2->id}")->assertSee('Only a linked passenger account');
        $this->post("/admin/privacy/requests/{$dr2->id}/erase", ['confirm' => 'ERASE'])->assertSessionHasErrors('confirm');
        $this->assertFalse((bool) $driver->fresh()->is_delete);
    }

    public function test_the_app_account_deletion_still_works(): void
    {
        $passenger = User::factory()->role(UserRole::PASSENGER)->create(['password' => 'Secret12345']);
        Sanctum::actingAs($passenger);
        $this->deleteJson('/api/v1/me', ['password' => 'Secret12345'])->assertOk();
        $this->assertSame('Deleted passenger', User::withoutGlobalScopes()->find($passenger->id)->full_name);
    }

    public function test_breach_record_flags_the_72_hour_notice(): void
    {
        $this->actingAs($this->admin)->post('/admin/privacy/breaches', [
            'title' => 'Driver list sent to the wrong email', 'description' => 'A spreadsheet went to an outside address.',
            'data_involved' => 'Names and numbers of 40 drivers', 'people_affected' => 40,
            'discovered_at' => now()->subHours(2)->format('Y-m-d\TH:i'), 'serious_harm_likely' => '1',
        ])->assertRedirect();
        $breach = DataBreach::sole();
        $this->assertTrue($breach->npcNoticeOwed());
        $this->get('/admin/privacy?tab=breaches')->assertOk()->assertSee('Notify the NPC and the people affected by');
        $this->get('/admin/privacy')->assertSee('Breach record');

        $this->post("/admin/privacy/breaches/{$breach->id}", ['status' => 'CLOSED', 'npc_notified_at' => now()->format('Y-m-d\TH:i'), 'measures' => 'Asked the recipient to delete it.'])->assertSessionHas('status');
        $this->assertFalse($breach->fresh()->npcNoticeOwed());
        $this->get('/admin/privacy?tab=breaches')->assertDontSee('Notify the NPC and the people affected by');
    }

    public function test_retention_settings_and_nightly_cleanup(): void
    {
        $user = User::factory()->role(UserRole::PASSENGER)->create();
        $old = SystemActivityLog::create(['user_id' => $user->id, 'action' => 'old_thing']);
        $old->forceFill(['created_at' => now()->subDays(2000)])->saveQuietly();
        SystemActivityLog::create(['user_id' => $user->id, 'action' => 'new_thing']);
        $ticket = SupportTicket::create(['user_id' => $user->id, 'category' => 'OTHER', 'message' => 'Private message text', 'status' => 'RESOLVED']);
        $ticket->forceFill(['updated_at' => now()->subDays(800)])->saveQuietly();

        $this->actingAs($this->admin)->get('/admin/privacy?tab=retention')->assertOk()->assertSee('would be removed tonight');
        $this->post('/admin/privacy/retention', ['days' => ['RETENTION_GPS_TRACK_DAYS' => 5, 'RETENTION_HELP_REQUEST_DAYS' => 730, 'RETENTION_AUDIT_LOG_DAYS' => 1825, 'RETENTION_AD_EVENT_DAYS' => 90, 'RETENTION_NOTIFICATION_DAYS' => 90, 'RETENTION_TRIP_CHAT_DAYS' => 30, 'RETENTION_BOOKING_CONTACT_DAYS' => 30]])
            ->assertSessionHasErrors('days.RETENTION_GPS_TRACK_DAYS');
        $this->post('/admin/privacy/retention', ['days' => ['RETENTION_GPS_TRACK_DAYS' => 0, 'RETENTION_HELP_REQUEST_DAYS' => 730, 'RETENTION_AUDIT_LOG_DAYS' => 1825, 'RETENTION_AD_EVENT_DAYS' => 90, 'RETENTION_NOTIFICATION_DAYS' => 90, 'RETENTION_TRIP_CHAT_DAYS' => 30, 'RETENTION_BOOKING_CONTACT_DAYS' => 30]])
            ->assertSessionHas('status');
        $this->assertSame('0', SystemConfiguration::where('key', 'RETENTION_GPS_TRACK_DAYS')->value('value'));

        $removed = app(DataRetentionService::class)->run();
        $this->assertSame(1, $removed['RETENTION_AUDIT_LOG_DAYS']);
        $this->assertSame(1, $removed['RETENTION_HELP_REQUEST_DAYS']);
        $this->assertNull(SystemActivityLog::find($old->id));
        $this->assertNotNull(SystemActivityLog::where('action', 'new_thing')->first());
        $this->assertSame('[removed after the retention period]', SupportTicket::withoutGlobalScopes()->find($ticket->id)->message);

        // A floor protects recent data even if the setting is set too low directly.
        SystemConfiguration::where('key', 'RETENTION_AUDIT_LOG_DAYS')->update(['value' => '1']);
        $this->assertSame(365, DataRetentionService::days('RETENTION_AUDIT_LOG_DAYS'));
    }
}
