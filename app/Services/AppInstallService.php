<?php

namespace App\Services;

use App\Models\AppRelease;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 32.6: how many phones run each app version. The apps send X-ITrike-App, X-App-Version
 * and X-Device-Fingerprint; a phone is stored only as a hash of its device ID, with its app,
 * version and when it was last seen. Never throws: counting must not break a request.
 */
class AppInstallService
{
    /** Phones not seen for this long are not counted. */
    public const ACTIVE_DAYS = 30;

    /** Rows for phones not seen for this long are deleted (daily). */
    public const KEEP_DAYS = 90;

    private const VERSION = '/^\d{1,3}\.\d{1,2}\.\d{1,2}$/';

    public function record(Request $request): void
    {
        $app = (string) $request->header('X-ITrike-App');
        $version = (string) $request->header('X-App-Version');
        $device = (string) $request->header('X-Device-Fingerprint');
        if (! isset(AppRelease::APPS[$app]) || ! preg_match(self::VERSION, $version) || $device === '' || strlen($device) > 200) {
            return;
        }
        $hash = hash_hmac('sha256', $device, (string) config('app.key'));

        rescue(function () use ($hash, $app, $version) {
            // At most one write per phone, app and version every 6 hours.
            if (! Cache::add("app-install:{$hash}:{$app}:{$version}", 1, now()->addHours(6))) {
                return;
            }
            DB::table('app_installs')->upsert(
                [['device_hash' => $hash, 'app' => $app, 'version' => $version, 'last_seen_at' => now()]],
                ['device_hash', 'app'], ['version', 'last_seen_at'],
            );
        }, null, false);
    }

    /**
     * Phones seen in the last ACTIVE_DAYS, per app and version, newest version first.
     *
     * @return Collection by app: rows of version, phones and share (%)
     */
    public function versionsInUse(): Collection
    {
        $rows = DB::table('app_installs')
            ->where('last_seen_at', '>=', now()->subDays(self::ACTIVE_DAYS))
            ->groupBy('app', 'version')
            ->select('app', 'version', DB::raw('COUNT(*) as phones'))
            ->get();

        return $rows->groupBy('app')->map(function (Collection $list) {
            $total = max(1, (int) $list->sum('phones'));

            return $list->map(fn ($r) => (object) ['version' => $r->version, 'phones' => (int) $r->phones, 'share' => round($r->phones / $total * 100)])
                ->sort(fn ($a, $b) => version_compare($b->version, $a->version))->values();
        });
    }

    public function prune(): int
    {
        return DB::table('app_installs')->where('last_seen_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }
}
