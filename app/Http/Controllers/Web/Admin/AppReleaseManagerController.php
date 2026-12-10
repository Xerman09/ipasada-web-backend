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
 * or compliance patch as a forced update, or withdraw a bad release.
 */
class AppReleaseManagerController extends Controller
{
    public function index(AppInstallService $installs): View
    {
        $releases = AppRelease::orderByDesc('version_code')->orderByDesc('created_at')->get()->groupBy('app');

        return view('admin.releases.index', ['releases' => $releases, 'apps' => AppRelease::APPS,
            'inUse' => $installs->versionsInUse(), 'activeDays' => AppInstallService::ACTIVE_DAYS]);
    }

    public function store(Request $request, AppReleaseService $service): RedirectResponse
    {
        $data = $request->validate([
            'app' => ['required', 'in:'.implode(',', array_keys(AppRelease::APPS))],
            'tag' => ['required', 'string', 'regex:'.AppReleaseService::TAG_PATTERN],
            'apk_download_url' => ['required', 'url:https', 'max:2000'],
            'release_notes' => ['nullable', 'string', 'max:5000'],
            'is_force_update' => ['nullable', 'boolean'],
        ], ['tag.regex' => 'Use a version like 1.2.3 (each part 0 to 99, the first up to 999).']);

        [$name, $code] = AppReleaseService::parseTag($data['tag']);
        if (AppRelease::where('app', $data['app'])->where('version_code', $code)->exists()) {
            return back()->withInput()->withErrors(['tag' => "Version {$name} of this app is already listed."]);
        }

        $service->record($data['app'], $name, $code, $data['apk_download_url'], $data['release_notes'] ?? null, $request->boolean('is_force_update'), 'admin');

        return back()->with('status', "Version {$name} added. Apps older than it will now be offered the update.");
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
