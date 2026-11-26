<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\WalletTransaction;
use App\Services\SettlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * In-person cash-in: the TODA President receives cash and credits the driver's wallet.
 */
class TodaWalletController extends Controller
{
    public function index(Request $request): View
    {
        $driverIds = $this->memberDriverIds($request->user()->toda_id);

        $wallets = DriverWallet::with('driver:id,full_name')
            ->whereIn('driver_id', $driverIds)
            ->orderBy('balance')
            ->get();

        $bodyNumbers = DriverTodaMembership::where('toda_id', $request->user()->toda_id)
            ->where('is_active', true)->pluck('body_number', 'driver_id');

        $recent = WalletTransaction::with('wallet.driver:id,full_name')
            ->whereIn('wallet_id', $wallets->pluck('id'))
            ->latest()->limit(12)->get();

        return view('toda.wallet.index', compact('wallets', 'bodyNumbers', 'recent'));
    }

    public function credit(Request $request, DriverWallet $wallet, SettlementService $settlement): RedirectResponse
    {
        abort_unless($this->memberDriverIds($request->user()->toda_id)->contains($wallet->driver_id), 403, 'This driver is not an active member of your TODA.');

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'between:20,5000'],
            'reference' => ['nullable', 'string', 'max:100'],
        ], ['amount.between' => 'Cash-in must be between ₱20 and ₱5,000.']);

        // Same rules as the API cash-in: credit, unlock at ₱0.00 or more, audit (SettlementService).
        $result = $settlement->topUpWallet($wallet->driver_id, (float) $data['amount'], 'TODA_CASH', null, $request->user()->id);
        if (filled($data['reference'] ?? null)) {
            $result['transaction']->update(['description' => 'TODA cash-in · ref '.$data['reference']]);
        }
        $wallet = $result['wallet'];   // audited by SettlementService as wallet_top_up

        return back()->with('status', '₱'.number_format($data['amount'], 2).' credited to '.($wallet->driver->full_name ?? 'the driver').'. New balance ₱'.number_format($wallet->balance, 2).'.');
    }

    private function memberDriverIds(string $todaId)
    {
        return DriverTodaMembership::where('toda_id', $todaId)->where('is_active', true)->whereNotNull('approved_at')->pluck('driver_id');
    }
}
