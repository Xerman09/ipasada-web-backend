<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SupportOnCallShift;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\ComplaintService;
use App\Services\OnCallService;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Phase 37.5: the weekly on-call rota, and late requests reaching whoever is on call twice. */
class SupportOnCallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Monday Dec 7, 10:00 AM.
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'Asia/Manila'));
        $this->seed(SystemConfigurationSeeder::class);
        config(['mail.default' => 'array', 'operations.alerts.email' => 'lead@example.test', 'operations.alerts.always' => true]);
    }

    /** @return array<int, array{to: string, subject: string, body: string}> */
    private function emails(): array
    {
        return collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->map(fn ($m) => [
            'to' => $m->getOriginalMessage()->getTo()[0]->getAddress(),
            'subject' => $m->getOriginalMessage()->getSubject(),
            'body' => $m->getOriginalMessage()->getTextBody(),
        ])->all();
    }

    public function test_the_rota_is_kept_in_the_portal_and_late_requests_reach_whoever_is_on_call_twice(): void
    {
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $lia = User::factory()->role(UserRole::ADMIN)->create(['full_name' => 'Lia Santos', 'staff_role' => 'SUPPORT', 'email' => 'lia@example.test']);
        $finance = User::factory()->role(UserRole::ADMIN)->create(['full_name' => 'Finance Fe', 'staff_role' => 'FINANCE']);

        $this->actingAs($admin)->get('/admin/support/on-call')->assertOk()->assertSee('No one')->assertSee('168 of 168')->assertSee('Lia Santos')->assertDontSee('Finance Fe');
        $this->post('/admin/support/on-call', ['user_id' => $lia->id, 'days' => [1, 2], 'start_hour' => 20, 'end_hour' => 8])->assertSessionHasErrors('end_hour');
        $this->post('/admin/support/on-call', ['user_id' => $finance->id, 'days' => [1], 'start_hour' => 8, 'end_hour' => 20])->assertSessionHasErrors('user_id');
        $this->post('/admin/support/on-call', ['user_id' => $lia->id, 'days' => [1, 2, 3, 4, 5], 'start_hour' => 8, 'end_hour' => 20])->assertSessionHasNoErrors();
        $this->assertSame(5, SupportOnCallShift::count());
        $this->get('/admin/support/on-call')->assertOk()->assertSee('8 AM to 8 PM')->assertSee('108 of 168');
        $this->get('/admin/support')->assertOk()->assertSee('On call now:')->assertSee('Lia Santos');

        $onCall = app(OnCallService::class);
        $this->assertSame($lia->id, $onCall->current()?->id);
        $this->assertNull($onCall->current(Carbon::parse('2026-12-07 21:00', 'Asia/Manila')), 'a gap at night');
        $this->assertNull($onCall->current(Carbon::parse('2026-12-12 10:00', 'Asia/Manila')), 'a gap on Saturday');

        // Support agents keep the rota; finance staff can't open it.
        $this->actingAs($lia)->get('/admin/support/on-call')->assertOk();
        $this->actingAs($finance)->get('/admin/support/on-call')->assertForbidden();

        // An iPasada request goes late: the lead and Lia are both told, then told again.
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        $ticket = SupportTicket::create(['user_id' => $passenger->id, 'category' => 'ACCOUNT', 'message' => 'I cannot change my number.']);
        app(ComplaintService::class)->open($ticket);
        $service = app(ComplaintService::class);
        $this->travel(48)->hours(); // Wednesday 10:00, Lia on call
        $this->assertSame(1, $service->tick()['late']);
        $first = collect($this->emails());
        $this->assertTrue($first->contains(fn ($m) => $m['to'] === 'lead@example.test' && str_contains($m['body'], 'Lia Santos is on call')));
        $toLia = $first->firstWhere('to', 'lia@example.test');
        $this->assertSame('[iPasada] Support requests are late', $toLia['subject']);
        $this->assertStringContainsString('- Late: account, due', $toLia['body']);
        $this->assertStringContainsString('Lia Santos (on call)', $ticket->events()->where('kind', 'LATE')->value('note'));
        $this->assertDatabaseHas('user_notifications', ['user_id' => $lia->id, 'type' => 'SUPPORT_ON_CALL']);

        $this->travel(4)->hours();
        $this->assertSame(1, $service->tick()['late_again']);
        $again = collect($this->emails())->where('to', 'lia@example.test')->pluck('subject');
        $this->assertContains('[iPasada] Support requests still late', $again);

        // A block can be removed.
        $this->actingAs($admin)->delete('/admin/support/on-call/'.SupportOnCallShift::where('weekday', 1)->value('id'))->assertRedirect();
        $this->assertSame(4, SupportOnCallShift::count());

        // A request that goes late in a gap (Saturday): the lead's alert says no one is on call.
        $other = SupportTicket::create(['user_id' => $passenger->id, 'category' => 'OTHER', 'message' => 'Another question here.']);
        app(ComplaintService::class)->open($other);
        $before = count($this->emails());
        $this->travel(72)->hours(); // Saturday 14:00
        $this->assertSame(1, $service->tick()['late']);
        $new = collect($this->emails())->slice($before);
        $this->assertTrue($new->contains(fn ($m) => $m['to'] === 'lead@example.test' && str_contains($m['body'], 'No one is on call right now')));
        $this->assertFalse($new->contains(fn ($m) => $m['to'] === 'lia@example.test'));
        $this->assertStringContainsString('flagged to the support lead.', $other->events()->where('kind', 'LATE')->value('note'));
    }
}
