<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\PassengerVoucher;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\RewardPointEntry;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Services\RewardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Phase 23, portal → Promos and rewards: promo codes, and what points, vouchers and referrals
 * cost this month (iPasada pays every passenger discount to the driver's wallet).
 */
class PromoCodeController extends Controller
{
    public function index(): View
    {
        $month = now()->startOfMonth();

        return view('admin.promos.index', [
            'promos' => PromoCode::with('toda:id,code')->withCount(['vouchersUsed as used_count'])->orderByDesc('is_active')->latest()->paginate(20),
            'todas' => Toda::orderBy('name')->get(['id', 'name', 'code']),
            'stats' => [
                'discounts' => (float) Booking::where('status', 'COMPLETED')->where('reward_discount', '>', 0)->where('dropped_off_at', '>=', $month)->sum('reward_discount'),
                'rides' => Booking::where('status', 'COMPLETED')->where('reward_discount', '>', 0)->where('dropped_off_at', '>=', $month)->count(),
                'points' => (int) RewardPointEntry::where('reason', 'EARN')->where('created_at', '>=', $month)->sum('points'),
                'referrals' => Referral::where('status', 'REWARDED')->where('rewarded_at', '>=', $month)->count(),
                'open_vouchers' => (float) PassengerVoucher::where('status', 'AVAILABLE')->where('expires_at', '>', now())->whereNotNull('amount_off')->sum('amount_off'),
            ],
            'settings' => collect(RewardService::SETTINGS)->map(fn ($d, $k) => RewardService::setting($k)),
        ]);
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $request->merge(['code' => Str::upper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'min:4', 'max:20', 'alpha_num:ascii', Rule::unique('promo_codes', 'code')],
            'description' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['AMOUNT', 'PERCENT'])],
            'amount_off' => ['required_if:type,AMOUNT', 'nullable', 'numeric', 'min:1', 'max:200'],
            'percent_off' => ['required_if:type,PERCENT', 'nullable', 'integer', 'min:1', 'max:100'],
            'max_off' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'min_fare' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'toda_id' => ['nullable', 'uuid', Rule::exists('todas', 'id')],
            'new_riders_only' => ['nullable', 'boolean'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'valid_days' => ['required', 'integer', 'min:1', 'max:365'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:now'],
        ], ['code.alpha_num' => 'Use letters and numbers only, for example FIESTA20.', 'max_off.max' => 'A promo can take at most ₱200 off a ride.']);

        $percent = $data['type'] === 'PERCENT';
        if ($percent && empty($data['max_off'])) {
            return back()->withInput()->withErrors(['max_off' => 'Set the most a percent promo can take off a ride.']);
        }
        $promo = PromoCode::create([
            'code' => $data['code'], 'description' => trim($data['description']),
            'amount_off' => $percent ? null : $data['amount_off'], 'percent_off' => $percent ? $data['percent_off'] : null,
            'max_off' => $percent ? $data['max_off'] : null, 'min_fare' => $data['min_fare'] ?? null,
            'toda_id' => $data['toda_id'] ?? null, 'new_riders_only' => $request->boolean('new_riders_only'),
            'max_uses' => $data['max_uses'] ?? null, 'valid_days' => $data['valid_days'],
            'starts_at' => filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at'], 'Asia/Manila') : now(),
            'ends_at' => filled($data['ends_at'] ?? null) ? Carbon::parse($data['ends_at'], 'Asia/Manila') : null,
            'created_by' => $request->user()->id,
        ]);
        $logger->log('promo_code_created', $promo, null, $promo->only(['code', 'amount_off', 'percent_off', 'max_off', 'max_uses']));

        return redirect()->route('admin.promos.index')->with('status', "{$promo->code} is live: {$promo->describeOff()}.");
    }

    public function toggle(string $promoId, ActivityLoggerService $logger): RedirectResponse
    {
        $promo = PromoCode::findOrFail($promoId);
        $promo->update(['is_active' => ! $promo->is_active]);
        $logger->log($promo->is_active ? 'promo_code_resumed' : 'promo_code_stopped', $promo);

        return back()->with('status', "{$promo->code} is ".($promo->is_active ? 'on again' : 'stopped').'. Vouchers already added still work until they expire.');
    }
}
