<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Outgoing SMS through Semaphore (SEMAPHORE_API_KEY). Without a key, or in local and
 * testing, messages are written to the log instead. With SMS_ALLOWED_NUMBERS set (staging),
 * only those numbers are texted. Never throws: an SOS must go ahead even if a text cannot be
 * delivered.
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

        if (! self::mayText($phoneNumber)) {
            Log::info('SMS (not sent: number not in SMS_ALLOWED_NUMBERS)', ['to' => $this->mask($phoneNumber)]);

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

    /** False when SMS_ALLOWED_NUMBERS is set and this number is not in it (matched on the last 10 digits). */
    public static function mayText(string $phoneNumber): bool
    {
        $allowed = array_filter(array_map(
            fn ($n) => substr(preg_replace('/\D/', '', $n), -10),
            explode(',', (string) config('services.semaphore.allowed_numbers')),
        ));

        return ! $allowed || in_array(substr(preg_replace('/\D/', '', $phoneNumber), -10), $allowed, true);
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
