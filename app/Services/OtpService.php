<?php

namespace App\Services;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * SMS one-time passwords with a fraud guard (Task 2.1).
 *
 * Kept in Redis when it is the cache store (as in production), otherwise in the cache.
 * Keys (in Redis all get the REDIS_PREFIX):
 *   otp:{phone}                 HMAC of the 6-digit code, 5-minute TTL
 *   otp:attempts:{phone}        wrong guesses against the current code
 *   otp:throttle:phone:{phone}  sends in the current hour for this number
 *   otp:throttle:ip:{ip}        sends in the current hour from this IP
 */
class OtpService
{
    public const PHONE_REGEX = '/^(\+639)\d{9}$/';

    public const TTL_SECONDS = 300;

    public const MAX_SENDS_PER_HOUR = 3;

    /** Wrong guesses allowed before the code is burned and a new one is needed. */
    public const MAX_VERIFY_ATTEMPTS = 5;

    public const MOCK_CODE = '123456';

    /**
     * Generates, stores and texts a new code.
     *
     * @return array{expires_in: int, mock_code?: string} mock_code only in local/testing
     *
     * @throws ValidationException for a non-mobile number
     * @throws ThrottleRequestsException after 3 sends per hour per number or per IP (no IP limit when
     *                                   $ipAddress is null: portal staff often share one office connection)
     */
    public function sendOtp(string $phoneNumber, ?string $ipAddress): array
    {
        $this->assertMobileNumber($phoneNumber);
        $this->throttle($phoneNumber, $ipAddress);

        $code = $this->usesMockCode() ? self::MOCK_CODE : str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        if ($this->useRedis()) {
            Redis::setex($this->codeKey($phoneNumber), self::TTL_SECONDS, $this->hash($code));
        } else {
            Cache::put($this->codeKey($phoneNumber), $this->hash($code), self::TTL_SECONDS);
        }
        $this->forget($this->attemptsKey($phoneNumber));

        if ($this->usesMockCode()) {
            return ['expires_in' => self::TTL_SECONDS, 'mock_code' => $code];
        }

        $this->sendSms($phoneNumber, "Your iTrike code is {$code}. It expires in 5 minutes. Never share this code.");

        return ['expires_in' => self::TTL_SECONDS];
    }

    /** True when the code matches; the code is deleted on success so it cannot be reused. */
    public function verifyOtp(string $phoneNumber, string $code): bool
    {
        $stored = $this->useRedis()
            ? Redis::get($this->codeKey($phoneNumber))
            : Cache::get($this->codeKey($phoneNumber));
        if (! $stored) {
            return false;
        }

        // Count before comparing, so guesses sent at the same moment cannot share one count.
        $attempts = $this->countUp($this->attemptsKey($phoneNumber), self::TTL_SECONDS);
        $matches = $attempts <= self::MAX_VERIFY_ATTEMPTS && hash_equals($stored, $this->hash($code));

        if ($matches || $attempts >= self::MAX_VERIFY_ATTEMPTS) {
            // Used, or too many guesses: burn the code so a 6-digit space cannot be brute-forced.
            // The count stays until it expires or a new code is sent; a guess already in flight still hits it.
            $this->forget($this->codeKey($phoneNumber));
        }

        return $matches;
    }

    private function assertMobileNumber(string $phoneNumber): void
    {
        if (preg_match(self::PHONE_REGEX, $phoneNumber)) {
            return;
        }

        // +632 (Metro Manila landline), +6345 (provincial landline) and similar VoIP/landline ranges.
        $message = str_starts_with($phoneNumber, '+63')
            ? 'Landline and VoIP numbers cannot receive a code. Use a Philippine mobile number (+639XXXXXXXXX).'
            : 'Use the +639XXXXXXXXX format, for example +639171234567.';

        throw ValidationException::withMessages(['phone_number' => $message]);
    }

    private function throttle(string $phoneNumber, ?string $ipAddress): void
    {
        $keys = array_filter(["otp:throttle:phone:{$phoneNumber}", $ipAddress !== null ? "otp:throttle:ip:{$ipAddress}" : null]);

        // Refuse early, so a blocked request does not use up the other key's sends.
        foreach ($keys as $key) {
            if ($this->countOf($key) >= self::MAX_SENDS_PER_HOUR) {
                $this->refuseSend($key);
            }
        }

        // The count itself decides, so requests sent at the same moment cannot all slip through.
        foreach ($keys as $key) {
            if ($this->countUp($key, 3600) > self::MAX_SENDS_PER_HOUR) {
                $this->refuseSend($key);
            }
        }
    }

    private function refuseSend(string $key): never
    {
        $retryAfter = max(1, $this->useRedis()
            ? (int) Redis::ttl($key)
            : (int) Cache::get("{$key}:until", 0) - now()->timestamp);

        throw new ThrottleRequestsException(
            'Too many code requests. Try again in '.ceil($retryAfter / 60).' minutes.',
            null,
            ['Retry-After' => $retryAfter],
        );
    }

    /** Adds one in a single atomic step and returns the new count; the time limit starts at the first count. */
    private function countUp(string $key, int $seconds): int
    {
        if ($this->useRedis()) {
            $count = (int) Redis::incr($key);
            if ($count === 1) {
                Redis::expire($key, $seconds);
            }

            return $count;
        }

        Cache::add("{$key}:until", now()->timestamp + $seconds, $seconds);
        Cache::add($key, 0, $seconds);

        return (int) Cache::increment($key);
    }

    private function countOf(string $key): int
    {
        return (int) ($this->useRedis() ? Redis::get($key) : Cache::get($key, 0));
    }

    private function forget(string $key): void
    {
        $this->useRedis() ? Redis::del($key) : Cache::forget($key);
    }

    private function sendSms(string $phoneNumber, string $message): void
    {
        $apiKey = config('services.semaphore.key');
        if (! $apiKey) {
            throw new RuntimeException('SEMAPHORE_API_KEY is not set; cannot send OTP SMS.');
        }
        if (! SmsService::mayText($phoneNumber)) {
            throw new RuntimeException('This server only texts the numbers in SMS_ALLOWED_NUMBERS.');
        }

        // Semaphore expects 09XXXXXXXXX.
        $response = Http::asForm()->timeout(10)->post('https://api.semaphore.co/api/v4/messages', [
            'apikey' => $apiKey,
            'number' => '0'.substr($phoneNumber, 3),
            'message' => $message,
            'sendername' => config('services.semaphore.sender'),
        ]);

        if ($response->failed()) {
            Log::error('OTP SMS failed', ['status' => $response->status()]);
            SmsService::recordFailure('code', $phoneNumber, $response->status(), mb_substr((string) $response->body(), 0, 200));

            throw new RuntimeException('Could not send the SMS code. Try again in a moment.');
        }
    }

    private function useRedis(): bool
    {
        return config('cache.default') === 'redis';
    }

    private function usesMockCode(): bool
    {
        return app()->environment('local', 'testing');
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function codeKey(string $phoneNumber): string
    {
        return "otp:{$phoneNumber}";
    }

    private function attemptsKey(string $phoneNumber): string
    {
        return "otp:attempts:{$phoneNumber}";
    }
}
