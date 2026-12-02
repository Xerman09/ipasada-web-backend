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

    /** @return bool true when FCM accepted the message */
    public function send(User $user, string $title, string $body, array $data = [], bool $saveToInbox = true): bool
    {
        // Chat messages are not copied to the inbox; they live in the ride's chat.
        if ($saveToInbox) {
            $this->saveToInbox($user, $title, $body, $data);
        }

        if (! $user->fcm_token) {
            return false;
        }

        $projectId = config('services.fcm.project_id');
        $credentials = $this->credentials();

        if (! $projectId || ! $credentials) {
            Log::info('Push (not sent, FCM not configured)', ['user_id' => $user->id, 'title' => $title, 'body' => $body, 'data' => $data]);

            return false;
        }

        try {
            $response = Http::withToken($this->accessToken($credentials))->timeout(10)
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => [
                        'token' => $user->fcm_token,
                        'notification' => ['title' => $title, 'body' => $body],
                        // FCM data values must be strings.
                        'data' => array_map('strval', $data),
                        'android' => ['priority' => 'high'],
                    ],
                ]);
        } catch (Throwable $e) {
            Log::warning('FCM send failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }

        if ($response->status() === 404 || $response->json('error.details.0.errorCode') === 'UNREGISTERED') {
            // The app was uninstalled or the token rotated; stop sending to it.
            $user->forceFill(['fcm_token' => null])->saveQuietly();
        }

        if ($response->failed()) {
            Log::warning('FCM rejected message', ['user_id' => $user->id, 'status' => $response->status(), 'body' => $response->json()]);
        }

        return $response->successful();
    }

    private function saveToInbox(User $user, string $title, string $body, array $data): void
    {
        rescue(fn () => DB::table('user_notifications')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'type' => isset($data['type']) ? (string) $data['type'] : null,
            'title' => mb_substr($title, 0, 150), 'body' => mb_substr($body, 0, 1000),
            'data' => $data ? json_encode($data) : null, 'created_at' => now(),
        ]), report: true);
    }

    private function credentials(): ?array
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
        return Cache::remember('fcm:access_token', 3000, function () use ($credentials) {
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
