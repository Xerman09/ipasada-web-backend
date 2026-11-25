<?php

namespace App\Http\Controllers\Web\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** Only these roles may sign in to the web portal. Drivers and passengers use the app. */
    private const PORTAL_ROLES = [UserRole::SUPER_ADMIN, UserRole::ADMIN, UserRole::TODA_PRESIDENT];

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $data = $request->validate([
            'phone_number' => ['required', 'string', 'regex:/^\+639\d{9}$/'],
            'password' => ['required', 'string'],
        ], [
            'phone_number.regex' => 'Use the +639XXXXXXXXX format, for example +639171234567.',
        ]);

        $throttleKey = Str::lower($data['phone_number']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'phone_number' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        if (! Auth::attempt([...$data, 'is_active' => true], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 300);

            throw ValidationException::withMessages([
                'phone_number' => 'That phone number and password do not match an active account.',
            ]);
        }

        if (! $request->user()->hasRole(...self::PORTAL_ROLES)) {
            Auth::logout();

            throw ValidationException::withMessages([
                'phone_number' => 'Drivers and passengers sign in through the iTrike mobile app.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        $logger->log('portal_login', $request->user());

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
