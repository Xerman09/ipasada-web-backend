<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\ErrandRefund;
use App\Models\MoneyAdjustment;
use App\Models\Payment;
use App\Models\User;
use App\Services\ErrandRefundService;
use App\Services\MoneyAdjustmentService;
use App\Support\TownScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Driver-wallet adjustments and passenger refunds, with a second admin for large amounts. */
class MoneyAdjustmentController extends Controller
{
    public function __construct(private MoneyAdjustmentService $money) {}

    public function index(Request $request): View
    {
        $with = ['driver:id,full_name', 'passenger:id,full_name', 'payment.passenger:id,full_name', 'errandRefund.passenger:id,full_name', 'requester:id,full_name', 'approver:id,full_name'];
        $todaIds = TownScope::todaIds($request->user());

        return view('admin.adjustments.index', [
            'pending' => $this->inTowns(MoneyAdjustment::query(), $request)->with($with)->where('status', 'PENDING')->oldest()->get(),
            'history' => $this->inTowns(MoneyAdjustment::query(), $request)->with($with)->where('status', '!=', 'PENDING')->latest('decided_at')->paginate(20),
            'drivers' => TownScope::whereDriver(User::query(), $request->user(), 'id')->where('role', UserRole::DRIVER)->whereHas('wallet')->with('wallet:id,driver_id,balance')->orderBy('full_name')->get(['id', 'full_name', 'phone_number']),
            // Phase 38.2: pabili item refunds passengers asked for.
            'itemRefunds' => ErrandRefund::with(['errand', 'passenger:id,full_name', 'booking.trip.driver:id,full_name'])->where('status', 'PENDING')
                ->when($todaIds !== null, fn ($q) => $q->whereHas('booking', fn ($b) => $b->whereIn('toda_id', $todaIds)))->oldest()->get(),
            'threshold' => MoneyAdjustmentService::threshold(),
            'me' => $request->user()->id,
        ]);
    }

    /** An admin with towns assigned sees adjustments for their towns' drivers, and refunds not tied to a driver. */
    private function inTowns(Builder $query, Request $request): Builder
    {
        $ids = TownScope::todaIds($request->user());

        return $ids === null ? $query : $query->where(fn ($q) => $q->whereNull('driver_id')
            ->orWhereIn('driver_id', fn ($m) => $m->select('driver_id')->from('driver_toda_memberships')->whereIn('toda_id', $ids)));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'driver_id' => ['required', Rule::exists('users', 'id')->where('role', UserRole::DRIVER->value), ...(TownScope::limited($request->user()) ? [Rule::in(TownScope::whereDriver(User::query(), $request->user(), 'id')->pluck('id')->all())] : [])],
            'kind' => ['required', Rule::in(['WALLET_CREDIT', 'WALLET_DEBIT'])],
            'amount' => ['required', 'numeric', 'between:1,50000'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'reference' => ['nullable', 'string', 'max:120'],
        ], ['reason.min' => 'Say why in at least 10 characters, so the next admin understands it.'], ['driver_id' => 'driver']);

        $a = $this->money->walletAdjustment($request->user(), $data['driver_id'], $data['kind'], (float) $data['amount'], $data['reason'], $data['reference'] ?? null);

        return back()->with('status', $this->outcome($a));
    }

    /** Refund the paid fare of one ride (from the ride's page). */
    public function refund(Request $request, Booking $ride): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'reference' => ['nullable', 'string', 'max:120'],
            'refund_to' => ['nullable', 'in:SOURCE,PITAKA'],   // Phase 45.6
        ], ['reason.min' => 'Say why in at least 10 characters, so the next admin understands it.']);

        $payment = Payment::where('booking_id', $ride->id)->where('status', 'PAID')->latest()->first();
        if (! $payment) {
            return back()->withErrors(['refund' => 'This ride has no paid fare to refund.']);
        }

        try {
            $a = $this->money->refund($request->user(), $payment, $data['reason'], $data['reference'] ?? null, $data['refund_to'] ?? null);
        } catch (\DomainException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }

        return back()->with('status', $this->outcome($a));
    }

    /** Phase 38.2: approve a pabili item refund, paid by the driver (wallet) or by iPasada. */
    public function approveItemRefund(Request $request, ErrandRefund $refund, ErrandRefundService $refunds): RedirectResponse
    {
        $this->assertInTowns($request, $refund);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:100000'],
            'paid_by' => ['required', Rule::in(['DRIVER', 'IPASADA'])],
            'note' => ['required', 'string', 'min:10', 'max:400'],
            'reference' => ['nullable', 'string', 'max:120'],
        ], ['note.min' => 'Say why in at least 10 characters, so the next admin understands it.'], ['paid_by' => 'who pays']);
        try {
            $a = $refunds->approve($request->user(), $refund, (float) $data['amount'], $data['paid_by'] === 'DRIVER', $data['reference'] ?? null, $data['note']);
        } catch (\DomainException $e) {
            return back()->withErrors(['item_refund' => $e->getMessage()]);
        }

        return back()->with('status', $this->outcome($a));
    }

    public function declineItemRefund(Request $request, ErrandRefund $refund, ErrandRefundService $refunds): RedirectResponse
    {
        $this->assertInTowns($request, $refund);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']], [], ['note' => 'reason']);
        try {
            $refunds->decline($request->user(), $refund, $data['note']);
        } catch (\DomainException $e) {
            return back()->withErrors(['item_refund' => $e->getMessage()]);
        }

        return back()->with('status', 'Item refund declined. The passenger was told why.');
    }

    private function assertInTowns(Request $request, ErrandRefund $refund): void
    {
        $ids = TownScope::todaIds($request->user());
        abort_if($ids !== null && ! in_array($refund->booking->toda_id, $ids, true), 404);
    }

    public function approve(Request $request, MoneyAdjustment $adjustment): RedirectResponse
    {
        try {
            $a = $this->money->approve($adjustment, $request->user());
        } catch (\DomainException $e) {
            return back()->withErrors(['adjustment' => $e->getMessage()]);
        }

        return back()->with('status', $a->label().' of ₱'.number_format((float) $a->amount, 2).' approved and applied.');
    }

    public function reject(Request $request, MoneyAdjustment $adjustment): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']], [], ['note' => 'reason']);
        try {
            $this->money->reject($adjustment, $request->user(), $data['note']);
        } catch (\DomainException $e) {
            return back()->withErrors(['adjustment' => $e->getMessage()]);
        }

        return back()->with('status', 'Rejected. Nothing was changed.');
    }

    private function outcome(MoneyAdjustment $a): string
    {
        $peso = '₱'.number_format((float) $a->amount, 2);

        return $a->status === 'APPLIED'
            ? "{$a->label()} of {$peso} applied."
            : "{$a->label()} of {$peso} is waiting for a second admin to approve it (₱".number_format(MoneyAdjustmentService::threshold(), 0).' or more).';
    }
}
