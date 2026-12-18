<?php

namespace App\Http\Controllers\Web\Toda;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\User;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Phase 39.3, TODA portal → Dispatchers: the president signs up terminal staff who book rides for
 * walk-ins and callers. A dispatcher signs in with their phone, a password and a texted code, and
 * sees only Book a ride for this TODA. Switching one off signs them out.
 */
class DispatcherController extends Controller
{
    /** Most dispatchers one TODA can have. */
    public const MAX_PER_TODA = 10;

    public function index(Request $request): View
    {
        $todaId = $request->user()->toda_id;
        $dispatchers = User::where('role', UserRole::TODA_DISPATCHER)->where('toda_id', $todaId)->where('is_delete', false)
            ->orderByDesc('is_active')->orderBy('full_name')->get();
        $today = Booking::whereIn('booked_by', $dispatchers->pluck('id'))->where('created_at', '>=', today())
            ->selectRaw('booked_by, COUNT(*) AS n')->groupBy('booked_by')->pluck('n', 'booked_by');

        return view('toda.dispatchers.index', ['dispatchers' => $dispatchers, 'today' => $today, 'max' => self::MAX_PER_TODA]);
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $todaId = $request->user()->toda_id;
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'phone_number' => ['required', 'regex:/^\+639\d{9}$/', Rule::unique('users', 'phone_number')],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
        ], [
            'phone_number.regex' => 'Use the +639XXXXXXXXX format, for example +639171234567.',
            'phone_number.unique' => 'This number already has an iPasada account. Use another number.',
        ]);
        if (User::where('role', UserRole::TODA_DISPATCHER)->where('toda_id', $todaId)->where('is_delete', false)->count() >= self::MAX_PER_TODA) {
            return back()->withInput()->withErrors(['full_name' => 'Your TODA already has '.self::MAX_PER_TODA.' dispatchers. Switch one off or ask iPasada.']);
        }

        $user = User::create([
            'full_name' => trim($data['full_name']), 'phone_number' => $data['phone_number'], 'password' => $data['password'],
            'role' => UserRole::TODA_DISPATCHER, 'toda_id' => $todaId, 'is_active' => true,
        ]);
        $logger->log('toda_dispatcher_created', $user, null, ['toda_id' => $todaId]);

        return back()->with('status', "{$user->full_name} can now sign in at this portal with {$user->phone_number} and the password you set. They will get a code by text each time.");
    }

    public function toggle(Request $request, string $dispatcherId, ActivityLoggerService $logger): RedirectResponse
    {
        $user = User::where('role', UserRole::TODA_DISPATCHER)->where('toda_id', $request->user()->toda_id)->where('is_delete', false)->findOrFail($dispatcherId);
        $user->forceFill(['is_active' => ! $user->is_active, 'remember_token' => null])->save();
        $logger->log($user->is_active ? 'toda_dispatcher_enabled' : 'toda_dispatcher_disabled', $user);

        return back()->with('status', $user->is_active ? "{$user->full_name} can book rides again." : "{$user->full_name} is switched off and signed out.");
    }
}
