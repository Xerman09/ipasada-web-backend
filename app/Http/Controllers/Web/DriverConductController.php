<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\ConductReview;
use App\Models\DriverConductAction;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\SupportTicket;
use App\Services\ActivityLoggerService;
use App\Services\ComplaintService;
use App\Services\DriverConductService;
use App\Support\Assistance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * A driver's discipline record in the portal. Admins see any driver, give warnings and
 * suspensions, and end suspensions early. A TODA president sees only their own TODA's drivers and
 * can give warnings; suspensions stay with admins.
 */
class DriverConductController extends Controller
{
    public function __construct(private DriverConductService $conduct) {}

    public function show(Request $request, DriverProfile $driver): View
    {
        $isAdmin = $this->authorizeDriver($request, $driver);
        $driver->load('user:id,full_name,phone_number');
        $membership = DriverTodaMembership::where('driver_id', $driver->user_id)->where('is_active', true)->with('toda:id,code,name')->first();

        return view('conduct.show', [
            'driver' => $driver,
            'membership' => $membership,
            'timeline' => $this->conduct->timeline($driver->user_id),
            'activeSuspension' => DriverConductAction::where('driver_id', $driver->user_id)->where('action', 'SUSPENSION')->whereNull('lifted_at')
                ->where(fn ($q) => $q->whereNull('suspended_until')->orWhere('suspended_until', '>', now()))->latest()->first(),
            'counts' => [
                'warnings' => DriverConductAction::where('driver_id', $driver->user_id)->where('action', 'WARNING')->whereNull('lifted_at')->count(),
                'suspensions' => DriverConductAction::where('driver_id', $driver->user_id)->where('action', 'SUSPENSION')->count(),
            ],
            'isAdmin' => $isAdmin,
            'routes' => $isAdmin ? 'admin.conduct' : 'toda.conduct',
            'categories' => DriverConductAction::CATEGORIES,
            'prefill' => ['booking' => $request->query('booking'), 'ticket' => $request->query('ticket')],
            // Phase 26: repeated complaints waiting for a decision.
            'reviews' => ConductReview::where('driver_id', $driver->user_id)->where('status', 'OPEN')->get(),
            'complaints' => SupportTicket::where('driver_id', $driver->user_id)->when(! $isAdmin, fn ($q) => $q->visibleToToda($request->user()->toda_id))->latest()->limit(20)->get(),
        ]);
    }

    /** Give a warning, or (admins only) a suspension of 1 to 90 days. */
    public function store(Request $request, DriverProfile $driver): RedirectResponse
    {
        $isAdmin = $this->authorizeDriver($request, $driver);
        $data = $request->validate([
            'action' => ['required', Rule::in($isAdmin ? ['WARNING', 'SUSPENSION'] : ['WARNING'])],
            'category' => ['required', Rule::in(array_keys(DriverConductAction::CATEGORIES))],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'days' => ['required_if:action,SUSPENSION', 'nullable', 'integer', 'between:1,'.DriverConductService::MAX_SUSPENSION_DAYS],
            'booking_id' => ['nullable', 'uuid'],
            'support_ticket_id' => ['nullable', 'uuid'],
        ], ['action.in' => 'Only an admin can suspend a driver.']);

        // Links must point at this driver's own trips and requests.
        $bookingId = filled($data['booking_id'] ?? null) && Booking::whereKey($data['booking_id'])->whereHas('trip', fn ($t) => $t->where('driver_id', $driver->user_id))->exists()
            ? $data['booking_id'] : null;
        $ticketId = filled($data['support_ticket_id'] ?? null) && SupportTicket::whereKey($data['support_ticket_id'])->exists() ? $data['support_ticket_id'] : null;

        if ($data['action'] === 'SUSPENSION') {
            $this->conduct->suspend($driver->user, $request->user(), $data['category'], $data['reason'], (int) $data['days'], $bookingId, $ticketId);
            $message = 'Driver suspended for '.$data['days'].' day(s). They were removed from any queue.';
            app(ComplaintService::class)->closeReviews($driver->user_id, $request->user(), 'Suspended for '.$data['days'].' day(s).');
        } else {
            $this->conduct->warn($driver->user, $request->user(), $data['category'], $data['reason'], $bookingId, $ticketId);
            $message = 'Warning given. The driver sees it in the app.';
            app(ComplaintService::class)->closeReviews($driver->user_id, $request->user(), 'Warning given.');
        }

        return redirect()->route(($isAdmin ? 'admin' : 'toda').'.conduct.show', $driver)->with('status', $message);
    }

    /** Phase 26: close a conduct review without a warning or suspension, with the reason. */
    public function closeReview(Request $request, DriverProfile $driver, ComplaintService $complaints): RedirectResponse
    {
        $isAdmin = $this->authorizeDriver($request, $driver);
        $data = $request->validate(['outcome' => ['required', 'string', 'min:10', 'max:500']], [], ['outcome' => 'reason']);
        abort_unless($complaints->closeReviews($driver->user_id, $request->user(), 'No action: '.$data['outcome']), 422, 'There is no open review for this driver.');

        return redirect()->route(($isAdmin ? 'admin' : 'toda').'.conduct.show', $driver)->with('status', 'Review closed with no action.');
    }

    /**
     * Phase 27: the help this driver's tricycle can give (room for a wheelchair, help for seniors,
     * a rack for big loads). Riders who need it are offered to tagged drivers first.
     */
    public function assistance(Request $request, DriverProfile $driver): RedirectResponse
    {
        $isAdmin = $this->authorizeDriver($request, $driver);
        $data = $request->validate(['tags' => ['nullable', 'array'], 'tags.*' => [Rule::in(array_keys(Assistance::TAGS))]]);
        $old = $driver->assistance_tags;
        $driver->update(['assistance_tags' => Assistance::normalize($data['tags'] ?? [])]);
        app(ActivityLoggerService::class)->log('driver_assistance_tags_updated', $driver, ['tags' => $old], ['tags' => $driver->assistance_tags]);

        return redirect()->route(($isAdmin ? 'admin' : 'toda').'.conduct.show', $driver)->with('status', 'Saved the help this driver can give.');
    }

    /** Admins only: end a suspension early, or withdraw a warning. */
    public function lift(Request $request, DriverConductAction $action): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_if($action->lifted_at, 422, 'This was already ended.');
        $data = $request->validate(['lift_reason' => ['required', 'string', 'min:10', 'max:500']]);

        $released = $this->conduct->lift($action, $request->user(), $data['lift_reason']);
        $profile = DriverProfile::where('user_id', $action->driver_id)->firstOrFail();

        return redirect()->route('admin.conduct.show', $profile)->with('status', $action->action === 'SUSPENSION'
            ? ($released ? 'Suspension ended. The driver can work again.' : 'Suspension ended. Another hold (such as an expired paper) still applies.')
            : 'Warning withdrawn.');
    }

    /** True for admins. A president may only open drivers of their own TODA. */
    private function authorizeDriver(Request $request, DriverProfile $driver): bool
    {
        $user = $request->user();
        if ($user->isAdmin()) {
            return true;
        }
        $ownToda = DriverTodaMembership::where('driver_id', $driver->user_id)->where('toda_id', $user->toda_id)->exists();
        abort_unless($user->hasRole('TODA_PRESIDENT') && $ownToda, 403, 'This driver belongs to another TODA.');

        return false;
    }
}
