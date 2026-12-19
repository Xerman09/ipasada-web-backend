<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * VULN-014: the Reverb socket server only accepts pages from our own hosts, and rate limits
 * each connection unless that is turned off on purpose.
 */
class ReverbConfigTest extends TestCase
{
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
        parent::tearDown();
    }

    /** Load config/reverb.php as the server would with these environment values. */
    private function reverbApp(array $env): array
    {
        foreach ($env as $key => $value) {
            $this->saved[$key] ??= $_ENV[$key] ?? null;
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        return (require config_path('reverb.php'))['apps']['apps'][0];
    }

    /** The same check Reverb's Pusher server runs on the Origin header. */
    private function accepts(array $app, string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        foreach ($app['allowed_origins'] as $allowed) {
            if ($allowed === '*' || Str::is($allowed, $host)) {
                return true;
            }
        }

        return false;
    }

    private function production(array $extra = []): array
    {
        return $this->reverbApp($extra + [
            'APP_ENV' => 'production', 'APP_URL' => 'https://portal.example.ph',
            'REVERB_HOST' => 'ws.example.ph', 'REVERB_ALLOWED_ORIGINS' => '',
        ]);
    }

    public function test_by_default_only_the_portal_and_socket_hosts_are_accepted(): void
    {
        $app = $this->production();

        $this->assertSame(['portal.example.ph', 'ws.example.ph'], $app['allowed_origins']);
        $this->assertTrue($this->accepts($app, 'https://portal.example.ph'));
        $this->assertTrue($this->accepts($app, 'https://ws.example.ph'), 'the mobile apps send the socket host');
        $this->assertFalse($this->accepts($app, 'https://evil.example.com'));
        $this->assertFalse($this->accepts($app, ''), 'no Origin header');
    }

    public function test_an_explicit_list_and_wildcards_are_honoured(): void
    {
        $app = $this->production(['REVERB_ALLOWED_ORIGINS' => ' admin.example.ph , *.toda.example.ph ']);

        $this->assertSame(['admin.example.ph', '*.toda.example.ph'], $app['allowed_origins']);
        $this->assertTrue($this->accepts($app, 'https://north.toda.example.ph'));
        $this->assertFalse($this->accepts($app, 'https://portal.example.ph'));
    }

    public function test_a_bare_star_is_ignored_in_production_but_allowed_locally(): void
    {
        $this->assertSame([], $this->production(['REVERB_ALLOWED_ORIGINS' => '*'])['allowed_origins']);
        $this->assertSame(['*'], $this->reverbApp(['APP_ENV' => 'local', 'REVERB_ALLOWED_ORIGINS' => '*'])['allowed_origins']);
    }

    public function test_rate_limiting_is_on_unless_turned_off(): void
    {
        $this->saved['REVERB_APP_RATE_LIMITING_ENABLED'] ??= $_ENV['REVERB_APP_RATE_LIMITING_ENABLED'] ?? null;
        unset($_ENV['REVERB_APP_RATE_LIMITING_ENABLED'], $_SERVER['REVERB_APP_RATE_LIMITING_ENABLED']);
        $this->assertTrue((bool) $this->reverbApp([])['rate_limiting']['enabled']);

        $this->assertFalse((bool) $this->reverbApp(['REVERB_APP_RATE_LIMITING_ENABLED' => 'false'])['rate_limiting']['enabled']);
    }
}
