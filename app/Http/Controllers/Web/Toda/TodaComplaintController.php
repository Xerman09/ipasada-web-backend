<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Admin\SupportTicketController;
use App\Models\SupportTicket;
use App\Services\ComplaintService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Phase 26: complaints about this TODA's rides. The president answers the ones the TODA owns
 * before the deadline (or iPasada takes them over), can pass one to iPasada, and sees drivers
 * with repeated complaints waiting for a review. Passengers' phone numbers are not shown.
 */
class TodaComplaintController extends Controller
{
    public function index(Request $request, ComplaintService $complaints): View
    {
        $todaId = $request->user()->toda_id;
        $resolved = $request->query('status') === 'RESOLVED';

        return view('toda.complaints.index', [
            'tickets' => SupportTicket::visibleToToda($todaId)->with(['driver:id,full_name'])
                ->when($resolved, fn ($q) => $q->where('status', 'RESOLVED')->latest('resolved_at'), fn ($q) => $q->where('status', '!=', 'RESOLVED')->orderBy('due_at'))
                ->paginate(25)->withQueryString(),
            'resolved' => $resolved,
            'labels' => SupportTicketController::CATEGORY_LABELS,
            'reviews' => $complaints->openReviews($todaId),
        ]);
    }

    public function show(Request $request, SupportTicket $ticket): View
    {
        $this->authorizeTicket($request, $ticket);

        return view('toda.complaints.show', [
            'ticket' => $ticket->load(['user:id,full_name', 'booking', 'driver:id,full_name', 'driver.driverProfile:id,user_id', 'events']),
            'labels' => SupportTicketController::CATEGORY_LABELS,
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket, ComplaintService $complaints): RedirectResponse
    {
        $this->authorizeTicket($request, $ticket, owned: true);
        $data = $request->validate([
            'reply' => ['required', 'string', 'min:5', 'max:2000'],
            'status' => ['required', Rule::in(['IN_PROGRESS', 'RESOLVED'])],
        ]);
        $complaints->reply($ticket, $request->user(), $data['reply'], $data['status']);

        return redirect()->route('toda.complaints.index')->with('status', 'Reply sent to the passenger.');
    }

    public function handOver(Request $request, SupportTicket $ticket, ComplaintService $complaints): RedirectResponse
    {
        $this->authorizeTicket($request, $ticket, owned: true);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:400']], [], ['note' => 'reason']);
        $complaints->handOver($ticket, $request->user(), 'IPASADA', $data['note']);

        return redirect()->route('toda.complaints.index')->with('status', 'Passed to iPasada support.');
    }

    /** Only this TODA's complaints; answering needs the TODA to own it still. */
    private function authorizeTicket(Request $request, SupportTicket $ticket, bool $owned = false): void
    {
        abort_unless($ticket->isVisibleToToda($request->user()->toda_id), 403, 'This complaint belongs to another TODA.');
        abort_if($owned && $ticket->owner !== 'TODA', 403, 'iPasada support is handling this one now.');
        abort_if($owned && $ticket->status === 'RESOLVED', 422, 'This complaint is already resolved.');
    }
}
