<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** VULN-011: which servers may tell the app the visitor's real IP (TRUSTED_PROXIES). */
class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_test/client', fn (Request $r) => ['ip' => $r->ip(), 'host' => $r->getHost(), 'secure' => $r->secure()]);
    }

    private function clientAs(string $remote, array $headers = []): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remote])
            ->withHeaders($headers + ['X-Forwarded-For' => '198.51.100.7'])
            ->getJson('/_test/client')->assertOk()->json();
    }

    public function test_forwarded_ip_is_ignored_when_no_proxy_is_trusted(): void
    {
        config(['operations.trusted_proxies' => null]);

        $this->assertSame('203.0.113.9', $this->clientAs('203.0.113.9')['ip']);
    }

    public function test_listed_proxy_passes_on_the_visitor_ip_and_others_cannot(): void
    {
        // Set through config, as .env and config:cache do; the old env() read never saw it.
        config(['operations.trusted_proxies' => '10.0.0.5, 10.0.1.0/24']);

        $this->assertSame('198.51.100.7', $this->clientAs('10.0.0.5')['ip']);
        $this->assertSame('198.51.100.7', $this->clientAs('10.0.1.20', ['X-Forwarded-Proto' => 'https'])['ip']);
        $this->assertTrue($this->clientAs('10.0.1.20', ['X-Forwarded-Proto' => 'https'])['secure']);
        $this->assertSame('203.0.113.9', $this->clientAs('203.0.113.9')['ip'], 'a direct visitor cannot fake an IP');
    }

    public function test_cloudflare_keyword_trusts_only_cloudflare_ranges(): void
    {
        config(['operations.trusted_proxies' => 'cloudflare']);

        $this->assertSame('198.51.100.7', $this->clientAs('162.158.10.1')['ip']);
        $this->assertSame('198.51.100.7', $this->clientAs('2606:4700::1')['ip']);
        $this->assertSame('203.0.113.9', $this->clientAs('203.0.113.9')['ip']);
    }

    public function test_star_is_refused_in_production_but_allowed_locally(): void
    {
        config(['operations.trusted_proxies' => '*']);
        $this->assertSame('198.51.100.7', $this->clientAs('203.0.113.9')['ip']);

        $this->app['env'] = 'production';
        $this->assertSame('203.0.113.9', $this->clientAs('203.0.113.9')['ip']);
    }

    public function test_forwarded_host_is_never_trusted(): void
    {
        config(['operations.trusted_proxies' => '10.0.0.5']);

        $this->assertNotSame('evil.example', $this->clientAs('10.0.0.5', ['X-Forwarded-Host' => 'evil.example'])['host']);
    }
}
