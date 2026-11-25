<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\IdentityBlacklist;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Identity blacklist. Only SHA-256 hashes are stored, never the raw ID numbers.
 */
class BlacklistController extends Controller
{
    public static function hash(string $value): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value)));
    }

    public function index(): View
    {
        return view('admin.blacklist.index', [
            'entries' => IdentityBlacklist::with('blacklistedBy:id,full_name')->latest()->paginate(25),
        ]);
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $data = $request->validate([
            'license_number' => ['nullable', 'string', 'max:50', 'required_without:national_id'],
            'national_id' => ['nullable', 'string', 'max:50'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ], ['license_number.required_without' => 'Enter a license number, a national ID, or both.']);

        $entry = IdentityBlacklist::create([
            'license_number_hash' => filled($data['license_number']) ? self::hash($data['license_number']) : null,
            'national_id_hash' => filled($data['national_id']) ? self::hash($data['national_id']) : null,
            'reason' => $data['reason'],
            'blacklisted_by' => $request->user()->id,
        ]);

        $logger->log('identity_blacklisted', $entry, null, ['reason' => $data['reason']]);

        return back()->with('status', 'The identity was added to the blacklist. Only its hash is stored.');
    }
}
