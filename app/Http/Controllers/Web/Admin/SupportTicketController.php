<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\ActivityLoggerService;
use App\Services\PushNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Support inbox: passengers' "Contact support" and "Report a problem" requests from the app. */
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

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), SupportTicket::STATUSES, true) ? $request->query('status') : null;

        return view('admin.support.index', [
            'tickets' => SupportTicket::with('user:id,full_name,phone_number,role')
                ->when($status, fn ($q) => $q->where('status', $status), fn ($q) => $q->where('status', '!=', 'RESOLVED'))
                ->orderByRaw("FIELD(category, 'SAFETY') DESC")->oldest()
                ->paginate(25)->withQueryString(),
            'status' => $status,
            'labels' => self::CATEGORY_LABELS,
        ]);
    }

    public function show(SupportTicket $ticket): View
    {
        return view('admin.support.show', [
            'ticket' => $ticket->load(['user:id,full_name,phone_number,role', 'user.driverProfile:id,user_id', 'booking', 'repliedBy:id,full_name']),
            'labels' => self::CATEGORY_LABELS,
        ]);
    }

    /** Reply to the passenger (shown in their app, with a push notification) and set the status. */
    public function reply(Request $request, SupportTicket $ticket, ActivityLoggerService $logger, PushNotificationService $push): RedirectResponse
    {
        $data = $request->validate([
            'reply' => ['required', 'string', 'min:5', 'max:2000'],
            'status' => ['required', Rule::in(['IN_PROGRESS', 'RESOLVED'])],
        ]);

        $old = $ticket->status;
        $ticket->update([
            'reply' => trim($data['reply']),
            'status' => $data['status'],
            'replied_by' => $request->user()->id,
            'replied_at' => now(),
            'resolved_at' => $data['status'] === 'RESOLVED' ? now() : null,
        ]);
        $logger->log('support_ticket_replied', $ticket, ['status' => $old], ['status' => $data['status']]);

        if ($ticket->user) {
            $push->send($ticket->user, 'iPasada support replied', 'Open Help center → My requests to read it.', ['type' => 'SUPPORT_REPLY', 'ticket_id' => $ticket->id]);
        }

        return redirect()->route('admin.support.index')->with('status', 'Reply sent to the passenger.');
    }
}
