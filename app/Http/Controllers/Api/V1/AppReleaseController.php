<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use App\Services\AppReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Task 9.7: in-app updates.
 *
 * GET  /api/v1/app/version-check?app=rider&version_code=10000 (no sign-in needed, so a
 *      signed-out app can still be told to update).
 * POST /api/v1/webhooks/github-release: GitHub's "release" webhook (or the APK build
 *      workflow sending the same body). Signed like GitHub signs it: header
 *      X-Hub-Signature-256 = "sha256=" + hex HMAC-SHA256 of the raw body with
 *      GITHUB_RELEASE_WEBHOOK_SECRET. One record per .apk asset whose name says which app.
 */
class AppReleaseController extends Controller
{
    public function __construct(private readonly AppReleaseService $releases) {}

    public function versionCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'app' => ['required', 'in:'.implode(',', array_keys(AppRelease::APPS))],
            'version_code' => ['required', 'integer', 'min:0', 'max:2100000000'],
            // Phase 41.5: store builds send play or app_store; older APK builds send nothing.
            'channel' => ['sometimes', 'in:'.implode(',', array_keys(AppRelease::CHANNELS))],
        ]);

        return response()->json($this->releases->check($data['app'], (int) $data['version_code'], $data['channel'] ?? 'apk'));
    }

    public function githubWebhook(Request $request): JsonResponse
    {
        $secret = (string) config('services.github.release_webhook_secret');
        if ($secret === '') {
            abort(503, 'Release webhook is not configured.');
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, strtolower((string) $request->header('X-Hub-Signature-256')))) {
            Log::warning('GitHub release webhook with a bad signature', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $event = (string) $request->header('X-GitHub-Event');
        if ($event === 'ping') {
            return response()->json(['message' => 'pong']);
        }
        if ($event !== 'release') {
            return response()->json(['message' => "Ignored {$event} event."], 202);
        }

        $release = (array) $request->input('release', []);
        if (! in_array($request->input('action'), ['published', 'released', 'created'], true)
            || ($release['draft'] ?? false) || ($release['prerelease'] ?? false)) {
            return response()->json(['message' => 'Ignored: not a published release.'], 202);
        }

        $parsed = AppReleaseService::parseTag((string) ($release['tag_name'] ?? ''));
        if ($parsed === null) {
            return response()->json(['message' => 'The tag must look like v1.2.3.'], 422);
        }
        [$versionName, $versionCode] = $parsed;

        $notes = isset($release['body']) ? (string) $release['body'] : null;
        $force = $notes !== null && str_contains($notes, AppReleaseService::FORCE_MARKER);

        $recorded = [];
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            $app = AppReleaseService::appFromAssetName((string) ($asset['name'] ?? ''));
            $url = (string) ($asset['browser_download_url'] ?? '');
            if ($app === null || ! str_starts_with($url, 'https://')) {
                continue;
            }
            $row = $this->releases->record($app, $versionName, $versionCode, $url, $notes, $force, 'github');
            $recorded[] = ['app' => $app, 'id' => $row->id, 'version_code' => $versionCode];
        }

        if ($recorded === []) {
            return response()->json(['message' => 'No iTrike APK in this release. Name them itrike-customer-*.apk or itrike-rider-*.apk.'], 202);
        }

        return response()->json(['message' => 'Release recorded.', 'releases' => $recorded], 201);
    }
}
