<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Firebase Cloud Messaging (HTTP v1) push sender. Without FCM_PROJECT_ID and a
 * service-account file (FCM_CREDENTIALS) it only writes the message to the log,
 * which is how local and testing run. Every message is also saved to the person's notifications
 * inbox in the app (user_notifications), whether or not the push could be delivered.
 */
class PushNotificationService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** Android notification channels. The apps create the same ones (packages/shared/src/push). */
    public const CHANNEL_OFFERS = 'offers';

    public const CHANNEL_RIDES = 'rides';

    public const CHANNEL_UPDATES = 'updates';

    /** Existing messages that are about a ride happening now; everything else is a plain update. */
    private const RIDE_TYPES = ['TRIP_MESSAGE', 'RIDE_CHECK', 'SCHEDULED_RIDE', 'ERRAND', 'SELFIE_CHECK'];

    /** FCM project and a readable service-account file are both there. */
    public static function isConfigured(): bool
    {
        return config('services.fcm.project_id') && self::credentials();
    }

    /**
     * @param  array{channel?: string, ttl?: int, tag?: string}  $options  Android channel, seconds the
     *                                                                     message stays worth delivering, and a tag: a newer message with the same tag replaces it
     * @return bool true when FCM accepted the message
     */
    public function send(User $user, string $title, string $body, array $data = [], bool $saveToInbox = true, array $options = []): bool
    {
        // Chat messages are not copied to the inbox; they live in the ride's chat.
        if ($saveToInbox) {
            $this->saveToInbox($user, $title, $body, $data);
        }

        if (! $user->fcm_token) {
            return false;
        }

        $projectId = config('services.fcm.project_id');
        $credentials = self::credentials();

        if (! $projectId || ! $credentials) {
            Log::info('Push (not sent, FCM not configured)', ['user_id' => $user->id, 'title' => $title, 'body' => $body, 'data' => $data]);

            return false;
        }

        try {
            $response = Http::withToken($this->accessToken($credentials))->connectTimeout(3)->timeout(8)
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => [
                        'token' => $user->fcm_token,
                        'notification' => ['title' => $title, 'body' => $body],
                        // FCM data values must be strings, and an empty list is refused.
                        ...($data ? ['data' => array_map('strval', $data)] : []),
                        'android' => $this->android($data['type'] ?? null, $options),
                    ],
                ]);
        } catch (Throwable $e) {
            Log::warning('FCM send failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }

        $codes = array_column((array) $response->json('error.details'), 'errorCode');
        if ($response->status() === 404 || array_intersect($codes, ['UNREGISTERED', 'SENDER_ID_MISMATCH'])) {
            // The app was uninstalled, the token rotated or it is another Firebase project's; stop
            // sending to it, unless the phone has sent a new one in the meantime.
            User::whereKey($user->id)->where('fcm_token', $user->fcm_token)->update(['fcm_token' => null]);
        }

        if ($response->failed()) {
            Log::warning('FCM rejected message', ['user_id' => $user->id, 'status' => $response->status(), 'body' => $response->json()]);
        }

        return $response->successful();
    }

    /** @return array<string, mixed> how Android shows it, and how hard FCM tries to deliver it */
    private function android(?string $type, array $options): array
    {
        $channel = $options['channel'] ?? (in_array($type, self::RIDE_TYPES, true) ? self::CHANNEL_RIDES : self::CHANNEL_UPDATES);

        return [
            // Wakes a sleeping phone for a ride; an announcement can wait until it is awake.
            'priority' => $type === 'ANNOUNCEMENT' ? 'normal' : 'high',
            'notification' => ['channel_id' => $channel] + (isset($options['tag']) ? ['tag' => $options['tag']] : []),
        ] + (isset($options['ttl']) ? ['ttl' => $options['ttl'].'s'] : []);
    }

    private function saveToInbox(User $user, string $title, string $body, array $data): void
    {
        rescue(fn () => DB::table('user_notifications')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'type' => isset($data['type']) ? (string) $data['type'] : null,
            'title' => mb_substr($title, 0, 150), 'body' => mb_substr($body, 0, 1000),
            'data' => $data ? json_encode($data) : null, 'created_at' => now(),
        ]), report: true);
    }

    private static function credentials(): ?array
    {
        $path = config('services.fcm.credentials');
        if (! $path || ! is_file($path)) {
            return null;
        }

        $json = json_decode((string) file_get_contents($path), true);

        return isset($json['client_email'], $json['private_key']) ? $json : null;
    }

    /** OAuth access token from a signed service-account JWT, cached for 50 minutes. */
    private function accessToken(array $credentials): string
    {
        return Cache::remember('fcm:access_token:'.md5($credentials['client_email']), 3000, function () use ($credentials) {
            $now = time();
            $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
            $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]);
            openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256);
            $jwt = $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

            return Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw()->json('access_token');
        });
    }
}
