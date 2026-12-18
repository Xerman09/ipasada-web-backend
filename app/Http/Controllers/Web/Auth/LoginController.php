<?php

namespace App\Http\Controllers\Web\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLoggerService;
use App\Services\OtpService;
use App\Support\PasswordAttemptLimit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    /**
     * Only these roles may sign in to the web portal. Drivers and passengers use the app.
     * Sign-in has two steps: the password, then a 6-digit code texted to the account's phone.
     */
    private const PORTAL_ROLES = [UserRole::SUPER_ADMIN, UserRole::ADMIN, UserRole::TODA_PRESIDENT, UserRole::LGU, UserRole::TODA_DISPATCHER];

    /** Session key for an account that passed the password and still needs the texted code. */
    private const PENDING = 'login.pending';

    private const PENDING_SECONDS = 600;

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

        PasswordAttemptLimit::check($data['phone_number'], hint: 'Ask a super admin to check your account, or try again tomorrow.');

        // Step 1: the password. Nobody is signed in until the texted code is right.
        if (! Auth::validate([...$data, 'is_active' => true])) {
            RateLimiter::hit($throttleKey, 300);
            PasswordAttemptLimit::failed($data['phone_number']);

            throw ValidationException::withMessages([
                'phone_number' => 'That phone number and password do not match an active account.',
            ]);
        }

        $user = User::where('phone_number', $data['phone_number'])->firstOrFail();
        if (! $user->hasRole(...self::PORTAL_ROLES)) {
            throw ValidationException::withMessages([
                'phone_number' => 'Drivers and passengers sign in through the iTrike mobile app.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->put(self::PENDING, ['id' => $user->id, 'remember' => $request->boolean('remember'), 'at' => now()->timestamp]);

        return $this->sendCode($request, $user, $logger);
    }

    /** Step 2: the code texted to the account's phone. */
    public function verify(Request $request): View|RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login');
        }

        return view('auth.verify', ['maskedPhone' => substr($user->phone_number, 0, 4).' ••• '.substr($user->phone_number, -4)]);
    }

    public function confirm(Request $request, OtpService $otp, ActivityLoggerService $logger): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login')->withErrors(['phone_number' => 'That sign-in took too long. Start again.']);
        }

        $data = $request->validate(['code' => ['required', 'digits:6']], ['code.digits' => 'Enter the 6-digit code.']);
        if (! $otp->verifyOtp($user->phone_number, $data['code'])) {
            $logger->log('portal_login_code_failed', $user);

            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Send a new one if you need to.']);
        }

        $remember = (bool) $request->session()->pull(self::PENDING)['remember'];
        Auth::login($user, $remember);
        $request->session()->regenerate();
        $logger->log('portal_login', $user, null, ['two_step' => true]);

        // Phase 39.3: a dispatcher's portal is Book a ride.
        if ($user->hasRole('TODA_DISPATCHER')) {
            $request->session()->forget('url.intended');

            return redirect()->route('toda.bookings.index');
        }

        return redirect()->intended(route('dashboard'));
    }

    public function resend(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login');
        }

        return $this->sendCode($request, $user, $logger, 'A new code was sent.');
    }

    private function sendCode(Request $request, User $user, ActivityLoggerService $logger, string $status = 'We texted you a 6-digit code.'): RedirectResponse
    {
        try {
            $sent = app(OtpService::class)->sendOtp($user->phone_number, null);
        } catch (ThrottleRequestsException $e) {
            return redirect()->route('login.verify')->withErrors(['code' => $e->getMessage().' Use the last code you received.']);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('login')->withErrors(['phone_number' => 'We could not text your sign-in code. Try again in a minute.']);
        }
        $logger->log('portal_login_code_sent', $user);

        return redirect()->route('login.verify')->with('status', $status)->with('test_code', $sent['mock_code'] ?? null);
    }

    /** The account that passed the password step in this browser in the last 10 minutes. */
    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        if (! $pending || now()->timestamp - $pending['at'] > self::PENDING_SECONDS) {
            $request->session()->forget(self::PENDING);

            return null;
        }
        $user = User::whereKey($pending['id'])->where('is_active', true)->first();

        return $user?->hasRole(...self::PORTAL_ROLES) ? $user : null;
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
