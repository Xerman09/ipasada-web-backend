<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppRelease;
use App\Models\SystemActivityLog;
use App\Models\User;
use App\Services\AppInstallService;
use App\Services\AppReleaseService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Task 9.7: version check, the signed GitHub release webhook and the admin release manager. */
class AppReleaseTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-release-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.github.release_webhook_secret' => self::SECRET]);
    }

    private function release(string $app, string $name, bool $force = false, bool $active = true): AppRelease
    {
        [, $code] = AppReleaseService::parseTag($name);

        return AppRelease::create([
            'app' => $app, 'version_name' => $name, 'version_code' => $code, 'is_force_update' => $force, 'is_active' => $active,
            'apk_download_url' => "https://github.com/example/itrike/releases/download/v{$name}/itrike-{$app}-v{$name}.apk",
        ]);
    }

    private function github(array $body, string $event = 'release', ?string $secret = self::SECRET)
    {
        $raw = json_encode($body);
        $headers = ['X-GitHub-Event' => $event, 'Content-Type' => 'application/json'];
        if ($secret !== null) {
            $headers['X-Hub-Signature-256'] = 'sha256='.hash_hmac('sha256', $raw, $secret);
        }

        return $this->call('POST', '/api/v1/webhooks/github-release', [], [], [], $this->transformHeadersToServerVars($headers), $raw);
    }

    private function releaseEvent(string $tag, array $assets, string $body = 'Bug fixes', array $extra = []): array
    {
        return ['action' => 'published', 'release' => array_merge([
            'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'body' => $body,
            'assets' => array_map(fn ($n) => ['name' => $n, 'browser_download_url' => "https://github.com/example/itrike/releases/download/{$tag}/{$n}"], $assets),
        ], $extra)];
    }

    public function test_tags_map_to_version_codes(): void
    {
        $this->assertSame(['1.2.3', 10203], AppReleaseService::parseTag('v1.2.3'));
        $this->assertSame(['10.0.12', 100012], AppReleaseService::parseTag('10.0.12'));
        $this->assertNull(AppReleaseService::parseTag('v1.2'));
        $this->assertNull(AppReleaseService::parseTag('v1.200.0'));
        $this->assertNull(AppReleaseService::parseTag('v1.2.3-beta'));
    }

    public function test_version_check_offers_the_newest_active_release_for_that_app(): void
    {
        $this->release('rider', '1.0.0');
        $this->release('rider', '1.1.0');
        $this->release('rider', '1.2.0', active: false);
        $this->release('customer', '2.0.0');

        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000')
            ->assertOk()
            ->assertJsonPath('update_available', true)
            ->assertJsonPath('force_update', false)
            ->assertJsonPath('latest.version_name', '1.1.0')
            ->assertJsonPath('latest.version_code', 10100);

        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10100')
            ->assertOk()->assertJsonPath('update_available', false)->assertJsonPath('latest', null);

        $this->getJson('/api/v1/app/version-check?app=driver&version_code=1')->assertStatus(422);
        $this->getJson('/api/v1/app/version-check?app=rider')->assertStatus(422);
    }

    public function test_a_skipped_forced_release_still_forces_the_update(): void
    {
        $this->release('customer', '1.0.1', force: true);
        $this->release('customer', '1.0.2');

        $this->getJson('/api/v1/app/version-check?app=customer&version_code=10000')
            ->assertJsonPath('force_update', true)->assertJsonPath('latest.version_name', '1.0.2');
        // Already on the forced version: the newer one is optional.
        $this->getJson('/api/v1/app/version-check?app=customer&version_code=10001')
            ->assertJsonPath('force_update', false)->assertJsonPath('update_available', true);
    }

    public function test_webhook_rejects_a_bad_or_missing_signature(): void
    {
        $event = $this->releaseEvent('v1.3.0', ['itrike-rider-v1.3.0.apk']);
        $this->github($event, secret: 'wrong')->assertStatus(401);
        $this->github($event, secret: null)->assertStatus(401);
        $this->assertSame(0, AppRelease::count());

        config(['services.github.release_webhook_secret' => '']);
        $this->github($event)->assertStatus(503);
    }

    public function test_webhook_records_one_release_per_app_apk(): void
    {
        $this->github([], 'ping')->assertOk()->assertJsonPath('message', 'pong');

        $this->github($this->releaseEvent('v1.3.0', ['itrike-customer-v1.3.0.apk', 'itrike-rider-v1.3.0.apk', 'checksums.txt'], "Faster maps\n".AppReleaseService::FORCE_MARKER))
            ->assertCreated()->assertJsonCount(2, 'releases');

        $rider = AppRelease::where('app', 'rider')->sole();
        $this->assertSame(10300, $rider->version_code);
        $this->assertSame('1.3.0', $rider->version_name);
        $this->assertTrue($rider->is_force_update);
        $this->assertSame('Faster maps', $rider->release_notes);
        $this->assertStringEndsWith('itrike-rider-v1.3.0.apk', $rider->apk_download_url);
        $this->assertSame(1, SystemActivityLog::where('action', 'app_release_created')->where('model_id', $rider->id)->count());

        // A resend (GitHub's own webhook and the workflow both post) does not duplicate, and keeps the admin's choice.
        $rider->update(['is_force_update' => false]);
        $this->github($this->releaseEvent('v1.3.0', ['itrike-rider-v1.3.0.apk'], 'Faster maps, fixed'))->assertCreated();
        $this->assertSame(2, AppRelease::count());
        $this->assertFalse($rider->fresh()->is_force_update);
        $this->assertSame('Faster maps, fixed', $rider->fresh()->release_notes);
    }

    public function test_webhook_ignores_drafts_prereleases_and_releases_without_apks(): void
    {
        $this->github($this->releaseEvent('v1.4.0', ['itrike-rider-v1.4.0.apk'], extra: ['draft' => true]))->assertStatus(202);
        $this->github($this->releaseEvent('v1.4.0', ['itrike-rider-v1.4.0.apk'], extra: ['prerelease' => true]))->assertStatus(202);
        $this->github(['action' => 'deleted'] + $this->releaseEvent('v1.4.0', ['itrike-rider-v1.4.0.apk']))->assertStatus(202);
        $this->github($this->releaseEvent('v1.4.0', []))->assertStatus(202);
        $this->github($this->releaseEvent('v1.4.0', ['itrike-rider-v1.4.0.apk']), 'push')->assertStatus(202);
        $this->github($this->releaseEvent('nightly', ['itrike-rider.apk']))->assertStatus(422);
        $this->assertSame(0, AppRelease::count());
    }

    public function test_admins_manage_releases_and_others_cannot(): void
    {
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $admin = User::create(['full_name' => 'Release Admin', 'phone_number' => '+639002999001', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);
        $president = User::where('role', UserRole::TODA_PRESIDENT)->firstOrFail();

        $this->actingAs($president)->get('/admin/releases')->assertForbidden();

        $this->actingAs($admin)->get('/admin/releases')->assertOk()->assertSee('iTrike Rider (drivers)')->assertSee('No releases yet');

        $this->actingAs($admin)->post('/admin/releases', [
            'app' => 'rider', 'tag' => '1.5.0', 'apk_download_url' => 'https://github.com/example/itrike/releases/download/v1.5.0/itrike-rider-v1.5.0.apk', 'release_notes' => 'New trip screen',
        ])->assertRedirect()->assertSessionHas('status');
        $release = AppRelease::sole();
        $this->assertSame(10500, $release->version_code);
        $this->assertFalse($release->is_force_update);

        $this->actingAs($admin)->post('/admin/releases', ['app' => 'rider', 'tag' => '1.5.0', 'apk_download_url' => 'https://example.com/a.apk'])->assertSessionHasErrors('tag');
        $this->actingAs($admin)->post('/admin/releases', ['app' => 'rider', 'tag' => '1.6.0', 'apk_download_url' => 'http://example.com/a.apk'])->assertSessionHasErrors('apk_download_url');

        $this->actingAs($admin)->patch("/admin/releases/{$release->id}", ['is_force_update' => '1'])->assertRedirect();
        $this->assertTrue($release->fresh()->is_force_update);
        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000')->assertJsonPath('force_update', true);

        $this->actingAs($admin)->patch("/admin/releases/{$release->id}", ['is_active' => '0'])->assertRedirect();
        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000')->assertJsonPath('update_available', false);
        $this->assertSame(2, SystemActivityLog::where('action', 'app_release_changed')->count());

        $this->actingAs($president)->patch("/admin/releases/{$release->id}", ['is_active' => '1'])->assertForbidden();
    }

    /** Phase 41.5: store builds are offered only store releases, and never an APK link. */
    public function test_store_builds_get_only_store_releases_and_the_store_page(): void
    {
        $this->release('rider', '1.1.0');
        AppRelease::create(['app' => 'rider', 'channel' => 'play', 'version_name' => '1.0.5', 'version_code' => 10005, 'is_active' => true]);

        // An APK build that predates channels sends no channel and sees exactly what it did before.
        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000')->assertOk()
            ->assertJsonPath('channel', 'apk')
            ->assertJsonPath('latest.version_name', '1.1.0')
            ->assertJsonPath('latest.apk_download_url', 'https://github.com/example/itrike/releases/download/v1.1.0/itrike-rider-v1.1.0.apk')
            ->assertJsonPath('latest.download_url', 'https://github.com/example/itrike/releases/download/v1.1.0/itrike-rider-v1.1.0.apk');

        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000&channel=play')->assertOk()
            ->assertJsonPath('latest.version_name', '1.0.5')
            ->assertJsonPath('latest.apk_download_url', null)
            ->assertJsonPath('latest.download_url', 'https://play.google.com/store/apps/details?id=ph.itrike.rider');

        // The APK 1.1.0 is newer, but a Play install is not offered it.
        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10005&channel=play')->assertJsonPath('update_available', false);

        // No App Store release yet; no link set either.
        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000&channel=app_store')->assertJsonPath('update_available', false);
        $this->getJson('/api/v1/app/version-check?app=rider&version_code=10000&channel=testflight')->assertStatus(422);
    }

    public function test_admins_add_store_releases_only_once_the_store_link_is_set(): void
    {
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $admin = User::create(['full_name' => 'Release Admin', 'phone_number' => '+639002999001', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);
        config(['services.app_stores.customer.app_store' => null]);

        $this->actingAs($admin)->get('/admin/releases')->assertOk()->assertSee('Google Play')->assertSee('no store link set on the server yet');

        $this->actingAs($admin)->post('/admin/releases', ['app' => 'customer', 'channel' => 'app_store', 'tag' => '1.2.0'])->assertSessionHasErrors('channel');
        $this->actingAs($admin)->post('/admin/releases', ['app' => 'customer', 'channel' => 'apk', 'tag' => '1.2.0'])->assertSessionHasErrors('apk_download_url');

        // Google Play needs no APK link; the same version can also be listed as an APK.
        $this->actingAs($admin)->post('/admin/releases', ['app' => 'customer', 'channel' => 'play', 'tag' => '1.2.0', 'apk_download_url' => 'https://example.com/ignored.apk'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->actingAs($admin)->post('/admin/releases', ['app' => 'customer', 'tag' => '1.2.0', 'apk_download_url' => 'https://example.com/a.apk'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/admin/releases', ['app' => 'customer', 'channel' => 'play', 'tag' => '1.2.0'])->assertSessionHasErrors('tag');

        $play = AppRelease::where('channel', 'play')->sole();
        $this->assertNull($play->apk_download_url);
        $this->actingAs($admin)->patch("/admin/releases/{$play->id}", ['is_force_update' => '1'])->assertRedirect();
        $this->getJson('/api/v1/app/version-check?app=customer&version_code=10100&channel=play')->assertJsonPath('force_update', true);
        $this->getJson('/api/v1/app/version-check?app=customer&version_code=10100')->assertJsonPath('force_update', false);

        config(['services.app_stores.customer.app_store' => 'https://apps.apple.com/ph/app/ipasada/id123']);
        $this->actingAs($admin)->post('/admin/releases', ['app' => 'customer', 'channel' => 'app_store', 'tag' => '1.2.0'])->assertSessionHasNoErrors();
        $this->getJson('/api/v1/app/version-check?app=customer&version_code=10100&channel=app_store')
            ->assertJsonPath('latest.download_url', 'https://apps.apple.com/ph/app/ipasada/id123');
    }

    /** Phase 32.6: the releases page counts phones per version, without linking them to anyone. */
    public function test_the_releases_page_counts_phones_per_version(): void
    {
        $this->release('customer', '1.1.0');
        $this->release('customer', '1.2.0');
        $call = fn (string $device, string $version, string $app = 'customer') => $this->withHeaders([
            'X-ITrike-App' => $app, 'X-App-Version' => $version, 'X-Device-Fingerprint' => $device,
        ])->getJson("/api/v1/app/version-check?app={$app}&version_code=10000")->assertOk();

        $call('phone-a', '1.1.0');
        $call('phone-a', '1.1.0');                 // the same phone again: still one
        $call('phone-b', '1.1.0');
        $call('phone-c', '1.2.0');
        $call('phone-a', '1.2.0');                 // phone A updated: it moves to 1.2.0
        $call('phone-d', 'not-a-version');         // ignored
        $call('phone-e', '1.2.0', 'rider');

        $this->assertSame(4, DB::table('app_installs')->count());
        $this->assertSame(0, DB::table('app_installs')->where('device_hash', 'like', 'phone%')->count(), 'only a hash of the device is kept');

        $inUse = app(AppInstallService::class)->versionsInUse()->get('customer');
        $this->assertSame([['1.2.0', 2, 67.0], ['1.1.0', 1, 33.0]], $inUse->map(fn ($v) => [$v->version, $v->phones, (float) $v->share])->all());

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get('/admin/releases')->assertOk()
            ->assertSee('Phones that used this app in the last 30 days')
            ->assertSeeInOrder(['1.2.0', '2 phones', '67%', '1.1.0', '1 phone', '33%']);

        // Phones not seen for 30 days drop out of the count; after 90 days they are deleted.
        $this->travel(31)->days();
        $this->assertTrue(app(AppInstallService::class)->versionsInUse()->isEmpty());
        $this->travel(60)->days();
        $this->assertSame(4, app(AppInstallService::class)->prune());
    }
}
