<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\DriverPayoutLine;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Services\DriverPayoutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Phase 45.8: the president hands out the weekly payout in cash and marks each driver paid. */
class TodaPayoutController extends Controller
{
    public function index(Request $request, DriverPayoutService $payouts): View
    {
        $toda = $request->user()->toda_id;
        $lines = fn () => DriverPayoutLine::with(['driver:id,full_name', 'payout'])->where('toda_id', $toda)->whereHas('payout', fn ($q) => $q->where('status', 'APPROVED'));
        $open = $lines()->whereIn('status', ['READY', 'HELD'])->get()->sortBy(fn ($l) => $l->driver?->full_name)->values();
        $wallets = DriverWallet::whereIn('driver_id', $open->pluck('driver_id'))->get()->keyBy('driver_id');

        return view('toda.payouts.index', [
            'open' => $open,
            'payable' => $open->mapWithKeys(fn ($l) => [$l->id => $payouts->payable($l, $wallets[$l->driver_id] ?? null)]),
            'cash' => $payouts->cashAt($toda),
            'history' => $lines()->whereIn('status', ['PAID', 'CONFIRMED', 'DISPUTED'])->latest('paid_at')->paginate(20),
            'bodyNumbers' => DriverTodaMembership::where('toda_id', $toda)->where('is_active', true)->pluck('body_number', 'driver_id'),
        ]);
    }

    public function paid(Request $request, DriverPayoutLine $line, DriverPayoutService $payouts): RedirectResponse
    {
        abort_unless($line->toda_id === $request->user()->toda_id, 404);
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0.01']]);
        try {
            $done = $payouts->markPaid($line, $request->user(), (float) $data['amount']);
        } catch (\DomainException $e) {
            return back()->withErrors(['payout' => $e->getMessage()]);
        }

        return back()->with('status', '₱'.number_format((float) $done->amount, 2).' marked as paid to '.($done->driver->full_name ?? 'the driver').'. They were asked to confirm it in the app.');
    }
}
