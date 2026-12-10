<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdInvoice;
use App\Services\AdBillingService;
use App\Services\Payments\GatewayPaymentService;
use App\Support\Payments\GatewayError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Phase 33.8: advertisers' monthly invoices. */
class AdInvoiceController extends Controller
{
    public function __construct(private readonly AdBillingService $billing) {}

    public function index(Request $request): View
    {
        $status = $request->query('status');
        $invoices = AdInvoice::with('advertiser')
            ->when(in_array($status, ['ISSUED', 'PAID', 'VOID'], true), fn ($q) => $q->where('status', $status))
            ->when($status === 'OVERDUE', fn ($q) => $q->where('status', 'ISSUED')->where('due_on', '<', today()))
            ->orderByDesc('period')->orderBy('number')->paginate(30)->withQueryString();
        [$perK, $perTap] = AdBillingService::rates();

        return view('admin.ads.invoices.index', [
            'invoices' => $invoices, 'status' => $status, 'perK' => $perK, 'perTap' => $perTap,
            'lastMonth' => now()->subMonthNoOverflow()->format('Y-m'),
            'unpaid' => (float) AdInvoice::where('status', 'ISSUED')->sum('total'),
        ]);
    }

    public function generate(Request $request): RedirectResponse
    {
        $data = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        try {
            $made = $this->billing->generate($data['period'], $request->user());
        } catch (\DomainException $e) {
            return back()->withErrors(['period' => $e->getMessage()]);
        }

        return redirect()->route('admin.ad-invoices.index')->with('status', count($made)
            ? count($made).' '.str('invoice')->plural(count($made)).' made for '.$data['period'].'.'
            : 'No new invoices: every advertiser with views or taps in '.$data['period'].' already has one.');
    }

    public function show(AdInvoice $invoice): View
    {
        $invoice->load(['advertiser', 'lines.campaign']);

        return view('admin.ads.invoices.show', ['invoice' => $invoice, 'online' => app(GatewayPaymentService::class)->enabled()]);
    }

    public function markPaid(Request $request, AdInvoice $invoice): RedirectResponse
    {
        $data = $request->validate([
            'paid_via' => ['required', Rule::in(array_keys(AdBillingService::PAID_VIA))],
            'payment_reference' => ['nullable', 'string', 'max:120'],
        ]);
        try {
            $this->billing->recordPayment($invoice, $data['paid_via'], $data['payment_reference'] ?? null, $request->user());
        } catch (\DomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('status', "{$invoice->number} marked paid.");
    }

    public function payLink(Request $request, AdInvoice $invoice): RedirectResponse
    {
        $data = $request->validate(['method' => ['required', Rule::in(GatewayPaymentService::METHODS)]]);
        try {
            $url = $this->billing->payLink($invoice, $data['method']);
        } catch (\DomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        } catch (GatewayError) {
            return back()->withErrors(['invoice' => 'GCash and Maya are not answering right now. Try again later.']);
        }

        return back()->with('pay_link', $url)->with('status', 'Pay link ready. Send it to the advertiser.');
    }

    public function void(Request $request, AdInvoice $invoice): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $this->billing->void($invoice, $data['reason'], $request->user());
        } catch (\DomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('status', "{$invoice->number} voided.");
    }
}
