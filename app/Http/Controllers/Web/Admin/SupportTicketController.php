<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\ComplaintService;
use App\Services\OnCallService;
use App\Support\TownScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Support inbox: passengers' "Contact support" and "Report a problem" requests from the app.
 * Phase 26: each has an owner (a TODA or iPasada) and a deadline; admins see them all, can
 * answer any of them, and can pass one to the other team.
 */
class SupportTicketController extends Controller
{
    public const CATEGORY_LABELS = [
        'RIDE_ISSUE' => 'Problem with a ride',
        'LOST_ITEM' => 'Lost item',
        'PAYMENT' => 'Fare or payment',
        'SAFETY' => 'Safety concern',
        'ACCOUNT' => 'Account',
        'OTHER' => 'Something else',
    ];

    public const FILTERS = ['LATE', 'IPASADA', 'TODA', 'IN_PROGRESS', 'RESOLVED'];

    public function index(Request $request, ComplaintService $complaints, OnCallService $onCall): View
    {
        $filter = in_array($request->query('status'), self::FILTERS, true) ? $request->query('status') : null;

        return view('admin.support.index', [
            'tickets' => $this->inTowns(SupportTicket::query(), $request)->with(['user:id,full_name,phone_number,role', 'toda:id,code,name'])
                ->when($filter === 'RESOLVED', fn ($q) => $q->where('status', 'RESOLVED'), fn ($q) => $q->where('status', '!=', 'RESOLVED'))
                ->when($filter === 'IN_PROGRESS', fn ($q) => $q->where('status', 'IN_PROGRESS'))
                ->when($filter === 'LATE', fn ($q) => $q->where('due_at', '<', now()))
                ->when(in_array($filter, ['IPASADA', 'TODA'], true), fn ($q) => $q->where('owner', $filter))
                ->when($filter === 'RESOLVED', fn ($q) => $q->latest('resolved_at'), fn ($q) => $q->orderByRaw("FIELD(category, 'SAFETY') DESC")->orderByRaw('due_at IS NULL')->orderBy('due_at')->oldest())
                ->paginate(25)->withQueryString(),
            'status' => $filter,
            'labels' => self::CATEGORY_LABELS,
            'lateCount' => $this->inTowns(SupportTicket::query(), $request)->where('status', '!=', 'RESOLVED')->where('due_at', '<', now())->count(),
            'reviews' => $complaints->openReviews(),
            'handled' => $this->handled(),
            'onCallNow' => $onCall->current(),
        ]);
    }

    /** An admin with towns assigned sees their towns' tickets, and those not tied to a TODA. */
    private function inTowns(Builder $query, Request $request): Builder
    {
        $ids = TownScope::todaIds($request->user());

        return $ids === null ? $query : $query->where(fn ($q) => $q->whereNull('toda_id')->orWhereIn('toda_id', $ids));
    }

    public function show(SupportTicket $ticket): View
    {
        return view('admin.support.show', [
            'ticket' => $ticket->load(['user:id,full_name,phone_number,role', 'user.driverProfile:id,user_id', 'booking', 'repliedBy:id,full_name', 'toda:id,code,name', 'driver:id,full_name', 'driver.driverProfile:id,user_id', 'events.actor:id,full_name']),
            'labels' => self::CATEGORY_LABELS,
        ]);
    }

    /** Reply to the passenger (shown in their app, with a push notification) and set the status. */
    public function reply(Request $request, SupportTicket $ticket, ComplaintService $complaints): RedirectResponse
    {
        $data = $request->validate([
            'reply' => ['required', 'string', 'min:5', 'max:2000'],
            'status' => ['required', Rule::in(['IN_PROGRESS', 'RESOLVED'])],
        ]);
        $complaints->reply($ticket, $request->user(), $data['reply'], $data['status']);

        return redirect()->route('admin.support.index')->with('status', 'Reply sent to the passenger.');
    }

    /** Pass the request to the driver's TODA, or take it back for iPasada. */
    public function handOver(Request $request, SupportTicket $ticket, ComplaintService $complaints): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', Rule::in(['IPASADA', 'TODA'])], 'note' => ['nullable', 'string', 'max:400']]);
        $complaints->handOver($ticket, $request->user(), $data['to'], $data['note'] ?? null);

        return redirect()->route('admin.support.show', $ticket)->with('status', $data['to'] === 'TODA' ? 'Sent to the TODA with a new deadline.' : 'iPasada support has it now.');
    }

    /** Last 30 days: resolved on time, average time to resolve, and the passengers' average rating. */
    private function handled(): array
    {
        $done = SupportTicket::where('status', 'RESOLVED')->where('resolved_at', '>=', now()->subDays(30))
            ->get(['due_at', 'resolved_at', 'created_at', 'rating']);
        $rated = $done->whereNotNull('rating');

        return [
            'resolved' => $done->count(),
            'on_time' => $done->count() ? (int) round(100 * $done->filter(fn ($t) => ! $t->due_at || $t->resolved_at->lte($t->due_at))->count() / $done->count()) : null,
            'hours' => $done->count() ? round($done->avg(fn ($t) => $t->created_at->diffInMinutes($t->resolved_at) / 60), 1) : null,
            'rating' => $rated->count() ? round($rated->avg('rating'), 1) : null,
            'ratings' => $rated->count(),
        ];
    }
}
