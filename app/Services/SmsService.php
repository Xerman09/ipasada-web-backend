<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Outgoing SMS through Semaphore (SEMAPHORE_API_KEY). Without a key, or in local and
 * testing, messages are written to the log instead. Never throws: an SOS must go ahead
 * even if a text cannot be delivered.
 */
class SmsService
{
    /** @return bool true when Semaphore accepted the message */
    public function send(string $phoneNumber, string $message): bool
    {
        $apiKey = config('services.semaphore.key');

        if (! $apiKey || app()->environment('local', 'testing')) {
            Log::info('SMS (not sent)', ['to' => $this->mask($phoneNumber), 'message' => $message]);

            return false;
        }

        try {
            $response = Http::asForm()->timeout(10)->post('https://api.semaphore.co/api/v4/messages', [
                'apikey' => $apiKey,
                'number' => $this->localFormat($phoneNumber),
                'message' => $message,
                'sendername' => config('services.semaphore.sender'),
            ]);
        } catch (Throwable $e) {
            Log::error('SMS failed', ['to' => $this->mask($phoneNumber), 'error' => $e->getMessage()]);
            self::recordFailure('message', $phoneNumber, null, $e->getMessage());

            return false;
        }

        if ($response->failed()) {
            Log::error('SMS rejected', ['to' => $this->mask($phoneNumber), 'status' => $response->status()]);
            self::recordFailure('message', $phoneNumber, $response->status(), mb_substr((string) $response->body(), 0, 200));
        }

        return $response->successful();
    }

    /** For the System health page: a text that did not go out (number masked, no message text). */
    public static function recordFailure(string $purpose, string $phone, ?int $status, ?string $error): void
    {
        rescue(fn () => app(ActivityLoggerService::class)->log('sms_failed', null, null, [
            'purpose' => $purpose, 'to' => substr($phone, 0, 6).'***'.substr($phone, -2), 'status' => $status, 'error' => $error,
        ]), report: false);
    }

    /** Semaphore expects 09XXXXXXXXX. */
    private function localFormat(string $phone): string
    {
        return str_starts_with($phone, '+63') ? '0'.substr($phone, 3) : $phone;
    }

    private function mask(string $phone): string
    {
        return substr($phone, 0, 6).'***'.substr($phone, -2);
    }
}
