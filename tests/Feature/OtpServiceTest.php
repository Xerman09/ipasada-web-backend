<?php

namespace Tests\Feature;

use App\Services\OtpService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OtpServiceTest extends TestCase
{
    private const PHONE = '+639171230001';

    private const OTHER_PHONE = '+639171230002';

    private const IP = '203.0.113.10';

    private OtpService $otp;

    protected function setUp(): void
    {
        parent::setUp();
        // Codes live in Redis when it is the cache store, as in production; phpunit.xml uses "array".
        config(['cache.default' => 'redis']);
        $this->otp = app(OtpService::class);
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->forget();
        parent::tearDown();
    }

    /** Delete only this test's keys (REDIS_PREFIX keeps them apart from dev data). */
    private function forget(): void
    {
        foreach ([self::PHONE, self::OTHER_PHONE] as $p) {
            Redis::del("otp:{$p}", "otp:attempts:{$p}", "otp:throttle:phone:{$p}");
        }
        Redis::del('otp:throttle:ip:'.self::IP, 'otp:throttle:ip:198.51.100.1', 'otp:throttle:ip:198.51.100.2');
    }

    public function test_send_stores_a_hashed_code_with_a_five_minute_ttl_and_returns_the_mock_code(): void
    {
        $result = $this->otp->sendOtp(self::PHONE, self::IP);

        $this->assertSame(['expires_in' => 300, 'mock_code' => '123456'], $result);
        $this->assertNotSame('123456', Redis::get('otp:'.self::PHONE), 'the code must not be stored in plain text');
        $this->assertGreaterThan(290, Redis::ttl('otp:'.self::PHONE));
    }

    public function test_landline_voip_and_malformed_numbers_are_rejected(): void
    {
        foreach (['+6321234567', '+63451234567', '09171234567', '+63917123456', '+6391712345678', '+14155550100'] as $bad) {
            try {
                $this->otp->sendOtp($bad, self::IP);
                $this->fail("{$bad} should have been rejected");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('phone_number', $e->errors());
            }
        }
    }

    public function test_verify_accepts_the_right_code_once(): void
    {
        $this->otp->sendOtp(self::PHONE, self::IP);

        $this->assertFalse($this->otp->verifyOtp(self::PHONE, '000000'));
        $this->assertTrue($this->otp->verifyOtp(self::PHONE, '123456'));
        $this->assertFalse($this->otp->verifyOtp(self::PHONE, '123456'), 'a used code cannot be replayed');
    }

    public function test_code_is_burned_after_five_wrong_guesses(): void
    {
        $this->otp->sendOtp(self::PHONE, self::IP);

        foreach (range(1, OtpService::MAX_VERIFY_ATTEMPTS) as $_) {
            $this->assertFalse($this->otp->verifyOtp(self::PHONE, '999999'));
        }

        $this->assertFalse($this->otp->verifyOtp(self::PHONE, '123456'));
    }

    /** A guess that read the code just before it was burned must not get an extra try. */
    #[DataProvider('stores')]
    public function test_a_guess_in_flight_when_the_code_is_burned_is_still_refused(string $store): void
    {
        config(['cache.default' => $store]);
        $this->otp->sendOtp(self::PHONE, self::IP);
        $key = 'otp:'.self::PHONE;
        $stored = $store === 'redis' ? Redis::get($key) : Cache::get($key);

        foreach (range(1, OtpService::MAX_VERIFY_ATTEMPTS) as $_) {
            $this->otp->verifyOtp(self::PHONE, '999999');
        }
        $store === 'redis' ? Redis::setex($key, 300, $stored) : Cache::put($key, $stored, 300);

        $this->assertFalse($this->otp->verifyOtp(self::PHONE, '123456'));
    }

    #[DataProvider('stores')]
    public function test_limits_work_and_reset_on_each_store(string $store): void
    {
        config(['cache.default' => $store]);

        foreach (range(1, OtpService::MAX_SENDS_PER_HOUR) as $_) {
            $this->otp->sendOtp(self::PHONE, null);
            foreach (range(2, OtpService::MAX_VERIFY_ATTEMPTS) as $_) {
                $this->assertFalse($this->otp->verifyOtp(self::PHONE, '999999'));
            }
            $this->assertTrue($this->otp->verifyOtp(self::PHONE, '123456'), 'the fifth guess still counts, and a new code starts a new count');
        }

        try {
            $this->otp->sendOtp(self::PHONE, null);
            $this->fail('the fourth send should be throttled');
        } catch (ThrottleRequestsException $e) {
            $this->assertEqualsWithDelta(3600, $e->getHeaders()['Retry-After'], 10);
        }
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['redis' => ['redis'], 'another cache store' => ['array']];
    }

    public function test_three_sends_per_hour_per_phone_number(): void
    {
        foreach (['198.51.100.1', '198.51.100.2', self::IP] as $ip) {
            $this->otp->sendOtp(self::PHONE, $ip);
        }

        try {
            $this->otp->sendOtp(self::PHONE, '198.51.100.1');
            $this->fail('the fourth send for one number should be throttled');
        } catch (ThrottleRequestsException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertGreaterThan(0, $e->getHeaders()['Retry-After']);
        }
    }

    public function test_three_sends_per_hour_per_ip(): void
    {
        $this->otp->sendOtp(self::PHONE, self::IP);
        $this->otp->sendOtp(self::PHONE, self::IP);
        $this->otp->sendOtp(self::OTHER_PHONE, self::IP);

        $this->expectException(ThrottleRequestsException::class);
        $this->otp->sendOtp(self::OTHER_PHONE, self::IP);
    }

    public function test_production_texts_a_random_code_through_semaphore_and_never_returns_it(): void
    {
        $this->app['env'] = 'production';
        config(['services.semaphore.key' => 'test-key', 'services.semaphore.sender' => 'iTrike']);
        Http::fake(['api.semaphore.co/*' => Http::response([['message_id' => 1]])]);

        $result = $this->otp->sendOtp(self::PHONE, self::IP);

        $this->assertSame(['expires_in' => 300], $result);
        $sentCode = null;
        Http::assertSent(function (Request $request) use (&$sentCode) {
            preg_match('/code is (\d{6})\./', $request['message'], $m);
            $sentCode = $m[1] ?? null;

            return $request['number'] === '09171230001' && $request['sendername'] === 'iTrike';
        });
        $this->assertNotNull($sentCode);
        $this->assertTrue($this->otp->verifyOtp(self::PHONE, $sentCode));
    }
}
