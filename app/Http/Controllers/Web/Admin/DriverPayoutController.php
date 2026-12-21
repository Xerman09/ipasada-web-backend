<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\DriverPayout;
use App\Models\DriverPayoutLine;
use App\Models\DriverPayoutSend;
use App\Models\Toda;
use App\Services\DriverPayoutService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Phase 45.8: approve the weekly driver payout, send each TODA its cash, and settle holds and disputes. */
class DriverPayoutController extends Controller
{
    public function __construct(private readonly DriverPayoutService $payouts) {}

    public function index(Request $request): View
    {
        $this->assertAllTowns($request);

        return view('admin.payouts.index', [
            'payouts' => DriverPayout::withCount(['lines as unpaid_count' => fn ($q) => $q->whereIn('status', ['READY', 'HELD'])])
                ->withSum(['lines as paid_total' => fn ($q) => $q->whereIn('status', ['PAID', 'CONFIRMED', 'DISPUTED'])], 'amount')
                ->withSum(['lines as unpaid_total' => fn ($q) => $q->whereIn('status', ['READY', 'HELD'])], 'amount')
                ->orderByDesc('period_to')->paginate(12),
            'disputed' => DriverPayoutLine::with(['driver:id,full_name,phone_number', 'toda:id,name', 'payer:id,full_name', 'payout'])->where('status', 'DISPUTED')->oldest('paid_at')->get(),
            'enabled' => DriverPayoutService::enabled(),
        ]);
    }

    public function show(Request $request, DriverPayout $payout): View
    {
        $this->assertAllTowns($request);
        $lines = $payout->lines()->with(['driver:id,full_name,phone_number', 'toda:id,name'])->get();

        return view('admin.payouts.show', [
            'payout' => $payout->load('approver:id,full_name'),
            'groups' => $lines->groupBy('toda_id')->map(fn ($g) => [
                'toda' => $g->first()->toda,
                'lines' => $g->sortBy(fn ($l) => $l->driver?->full_name)->values(),
                'due' => $g->first()->toda_id ? $this->payouts->stillToSend($g->first()->toda_id) : 0.0,
                'cash' => $g->first()->toda_id ? $this->payouts->cashAt($g->first()->toda_id) : 0.0,
            ])->sortBy(fn ($g) => $g['toda']?->name)->values(),
            'sends' => DriverPayoutSend::with(['toda:id,name', 'sender:id,full_name'])->where('payout_id', $payout->id)->latest()->get(),
            'latest' => ! DriverPayout::where('period_to', '>', $payout->period_to)->exists(),
        ]);
    }

    public function approve(Request $request, DriverPayout $payout): RedirectResponse
    {
        return $this->act($request, fn () => $this->payouts->approve($payout, $request->user()), 'List approved. Send each TODA its cash, then record it here.');
    }

    public function send(Request $request, DriverPayout $payout, Toda $toda): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'reference' => ['required', 'string', 'max:120']], ['reference.required' => 'Write the receipt or transfer number.']);

        return $this->act($request, fn () => $this->payouts->send($payout, $toda, $request->user(), (float) $data['amount'], $data['reference']),
            '₱'.number_format((float) $data['amount'], 2)." recorded as sent to {$toda->name}. Its drivers were told.");
    }

    public function release(Request $request, DriverPayoutLine $line): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:10', 'max:500']]);

        return $this->act($request, fn () => $this->payouts->release($line, $data['note']), 'Hold removed. The driver can be paid.');
    }

    public function resolve(Request $request, DriverPayoutLine $line): RedirectResponse
    {
        $data = $request->validate(['outcome' => ['required', 'in:PAID,NOT_PAID'], 'note' => ['required', 'string', 'min:10', 'max:500']]);

        return $this->act($request, fn () => $this->payouts->resolve($line, $data['outcome'] === 'PAID', $data['note']),
            $data['outcome'] === 'PAID' ? 'Marked as paid.' : 'Put back in the driver’s wallet. The TODA has to pay it again.');
    }

    private function act(Request $request, callable $do, string $done): RedirectResponse
    {
        $this->assertAllTowns($request);
        try {
            $do();
        } catch (\DomainException $e) {
            return back()->withErrors(['payout' => $e->getMessage()]);
        }

        return back()->with('status', $done);
    }

    /** The list covers every TODA, so an admin limited to some towns cannot open or approve it. */
    private function assertAllTowns(Request $request): void
    {
        abort_if(TownScope::limited($request->user()), 403, 'Driver payouts cover every town, so only admins with all towns can open them.');
    }
}
