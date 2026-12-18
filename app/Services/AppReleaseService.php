<?php

namespace App\Services;

use App\Models\AppRelease;
use Illuminate\Support\Str;

/**
 * Task 9.7: in-app update checks and release records.
 *
 * Version codes come from the git tag: vMAJOR.MINOR.PATCH => MAJOR*10000 + MINOR*100 + PATCH,
 * so v1.2.3 is 10203. The APK build workflow writes the same number into the APK, which is
 * what the app reads back as Application.nativeBuildVersion.
 */
class AppReleaseService
{
    public const TAG_PATTERN = '/^v?(\d{1,3})\.(\d{1,2})\.(\d{1,2})$/';

    /** Put this in the GitHub release notes to make a release a forced update. */
    public const FORCE_MARKER = '[force-update]';

    public function __construct(private readonly ActivityLoggerService $logger) {}

    /** @return array{0: string, 1: int}|null [version name, version code] */
    public static function parseTag(string $tag): ?array
    {
        if (! preg_match(self::TAG_PATTERN, trim($tag), $m)) {
            return null;
        }

        return ["{$m[1]}.{$m[2]}.{$m[3]}", (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) $m[3]];
    }

    /**
     * What the app should do. A newer active release is offered; the update is forced when any
     * newer active release is marked forced, so skipping a critical patch is not possible by
     * waiting for the next ordinary release.
     */
    public function check(string $app, int $installedCode, string $channel = 'apk'): array
    {
        $newer = AppRelease::liveFor($app, $channel)->where('version_code', '>', $installedCode);
        $latest = (clone $newer)->orderByDesc('version_code')->first();
        $forced = $latest !== null && (clone $newer)->where('is_force_update', true)->exists();

        return [
            'app' => $app,
            'installed_version_code' => $installedCode,
            'update_available' => $latest !== null,
            'force_update' => $forced,
            'channel' => $channel,
            'latest' => $latest ? [
                'version_name' => $latest->version_name,
                'version_code' => $latest->version_code,
                // Old apps read apk_download_url; it stays null for store releases so a store
                // build is never sent to an APK (Google Play does not allow self-updating).
                'apk_download_url' => $channel === 'apk' ? $latest->apk_download_url : null,
                'download_url' => $channel === 'apk' ? $latest->apk_download_url : self::storeUrl($app, $channel),
                'release_notes' => $latest->release_notes,
                'published_at' => $latest->created_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** The store page an update opens (Phase 41.5), or null when it is not set up yet. */
    public static function storeUrl(string $app, string $channel): ?string
    {
        $url = config("services.app_stores.{$app}.{$channel}");

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Records (or refreshes) a release. Re-sending the same app and version updates the link
     * and notes but never changes the admin's force-update or active choices.
     */
    public function record(string $app, string $versionName, int $versionCode, ?string $url, ?string $notes, bool $force, string $source, string $channel = 'apk'): AppRelease
    {
        $notes = $notes === null ? null : Str::limit(trim(str_replace(self::FORCE_MARKER, '', $notes)), 5000, '…');

        $release = AppRelease::where('app', $app)->where('channel', $channel)->where('version_code', $versionCode)->first();
        if ($release) {
            $release->update(['version_name' => $versionName, 'apk_download_url' => $url, 'release_notes' => $notes]);
            $this->logger->log('app_release_updated', $release, null, ['source' => $source, 'version_name' => $versionName]);

            return $release;
        }

        $release = AppRelease::create([
            'app' => $app,
            'channel' => $channel,
            'version_name' => $versionName,
            'version_code' => $versionCode,
            'apk_download_url' => $url,
            'release_notes' => $notes,
            'is_force_update' => $force,
            'is_active' => true,
        ]);
        $this->logger->log('app_release_created', $release, null, [
            'source' => $source, 'app' => $app, 'channel' => $channel, 'version_name' => $versionName, 'version_code' => $versionCode, 'is_force_update' => $force,
        ]);

        return $release;
    }

    /** Which app an APK file belongs to, from its name (itrike-rider-v1.2.3.apk, itrike-customer-v1.2.3.apk). */
    public static function appFromAssetName(string $name): ?string
    {
        $name = strtolower($name);
        if (! str_ends_with($name, '.apk')) {
            return null;
        }

        return match (true) {
            str_contains($name, 'rider') => 'rider',
            str_contains($name, 'customer') || str_contains($name, 'passenger') => 'customer',
            default => null,
        };
    }
}
