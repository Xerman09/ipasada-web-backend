<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use App\Services\ActivityLoggerService;
use App\Services\AppInstallService;
use App\Services\AppReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Release manager (Task 9.7): the APK releases the apps' update popup offers. Releases normally
 * arrive from the GitHub build workflow; admins can add one by hand, mark a critical security
 * or compliance patch as a forced update, or withdraw a bad release. Google Play and App Store
 * releases (Phase 41.5) are added by hand once the store has published them.
 */
class AppReleaseManagerController extends Controller
{
    public function index(AppInstallService $installs): View
    {
        $releases = AppRelease::orderByDesc('version_code')->orderByDesc('created_at')->get()->groupBy('app');

        $storeLinks = collect(AppRelease::APPS)->map(fn ($label, $app) => collect(['play', 'app_store'])
            ->mapWithKeys(fn ($c) => [$c => AppReleaseService::storeUrl($app, $c)]));

        return view('admin.releases.index', ['releases' => $releases, 'apps' => AppRelease::APPS,
            'channels' => AppRelease::CHANNELS, 'storeLinks' => $storeLinks,
            'inUse' => $installs->versionsInUse(), 'activeDays' => AppInstallService::ACTIVE_DAYS]);
    }

    public function store(Request $request, AppReleaseService $service): RedirectResponse
    {
        $request->mergeIfMissing(['channel' => 'apk']);
        $data = $request->validate([
            'app' => ['required', 'in:'.implode(',', array_keys(AppRelease::APPS))],
            'channel' => ['required', 'in:'.implode(',', array_keys(AppRelease::CHANNELS))],
            'tag' => ['required', 'string', 'regex:'.AppReleaseService::TAG_PATTERN],
            'apk_download_url' => ['exclude_unless:channel,apk', 'required', 'url:https', 'max:2000'],
            'release_notes' => ['nullable', 'string', 'max:5000'],
            'is_force_update' => ['nullable', 'boolean'],
        ], ['tag.regex' => 'Use a version like 1.2.3 (each part 0 to 99, the first up to 999).']);

        $channel = $data['channel'];
        $where = AppRelease::CHANNELS[$channel];
        // Phase 41.5: a store release is only useful once the popup has a store page to open.
        if ($channel !== 'apk' && AppReleaseService::storeUrl($data['app'], $channel) === null) {
            return back()->withInput()->withErrors(['channel' => "The {$where} link for this app is not set on the server yet."]);
        }

        [$name, $code] = AppReleaseService::parseTag($data['tag']);
        if (AppRelease::where('app', $data['app'])->where('channel', $channel)->where('version_code', $code)->exists()) {
            return back()->withInput()->withErrors(['tag' => "Version {$name} of this app is already listed for {$where}."]);
        }

        $service->record($data['app'], $name, $code, $data['apk_download_url'] ?? null, $data['release_notes'] ?? null, $request->boolean('is_force_update'), 'admin', $channel);

        return back()->with('status', $channel === 'apk'
            ? "Version {$name} added. Apps older than it will now be offered the update."
            : "Version {$name} added for {$where}. Apps installed from {$where} will now be offered the update.");
    }

    public function update(Request $request, AppRelease $release, ActivityLoggerService $logger): RedirectResponse
    {
        $data = $request->validate([
            'is_force_update' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        abort_if($data === [], 422, 'Nothing to change.');

        $old = $release->only(array_keys($data));
        $release->update($data);
        $logger->log('app_release_changed', $release, $old, $data);

        $what = array_key_exists('is_force_update', $data)
            ? ($data['is_force_update'] ? 'is now a forced update. Older apps are locked until they install it.' : 'is no longer forced. People can skip it.')
            : ($data['is_active'] ? 'is offered again.' : 'is withdrawn. Apps are no longer offered it.');

        return back()->with('status', "Version {$release->version_name} {$what}");
    }
}
