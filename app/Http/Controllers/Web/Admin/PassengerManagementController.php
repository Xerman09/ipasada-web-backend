<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\KycVerification;
use App\Models\PassengerProfile;
use App\Models\RatingFeedback;
use App\Models\SosIncident;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Passengers: look one up by name or number, see their account, rides, support requests and
 * SOS alerts, and lift a no-show suspension or settle a penalty (each with a logged reason).
 */
class PassengerManagementController extends Controller
{
    public const FILTERS = ['ALL', 'SUSPENDED', 'PENALTY', 'VERIFIED'];

    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'ALL';
        $search = trim((string) $request->query('q'));

        // Phase 35.6: an admin with towns sees passengers who ride there (and ones with no town yet).
        $mine = fn ($q) => TownScope::whereUser($q, $request->user(), 'user_id');
        $passengers = TownScope::whereUser(User::where('role', UserRole::PASSENGER), $request->user(), 'users.id')
            ->with('passengerProfile')
            ->withCount('passengerBookings')
            ->when($search !== '', function ($q) use ($search) {
                // Match "0917 123 4567", "+639171234567" or a name.
                $digits = preg_replace('/\D/', '', $search);
                $q->where(function ($q) use ($search, $digits) {
                    $q->where('full_name', 'like', '%'.$search.'%');
                    if (strlen($digits) >= 4) {
                        $q->orWhere('phone_number', 'like', '%'.substr($digits, -10).'%');
                    }
                });
            })
            ->when($filter === 'SUSPENDED', fn ($q) => $q->whereHas('passengerProfile', fn ($p) => $p->where('is_suspended', true)))
            ->when($filter === 'PENALTY', fn ($q) => $q->whereHas('passengerProfile', fn ($p) => $p->where('unpaid_penalty_balance', '>', 0)))
            ->when($filter === 'VERIFIED', fn ($q) => $q->whereHas('passengerProfile', fn ($p) => $p->where('kyc_tier', 'TIER_2_VERIFIED')))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $counts = [
            'SUSPENDED' => $mine(PassengerProfile::where('is_suspended', true))->count(),
            'PENALTY' => $mine(PassengerProfile::where('unpaid_penalty_balance', '>', 0))->count(),
            'VERIFIED' => $mine(PassengerProfile::where('kyc_tier', 'TIER_2_VERIFIED'))->count(),
        ];

        return view('admin.passengers.index', compact('passengers', 'filter', 'search', 'counts'));
    }

    public function show(User $passenger): View
    {
        abort_unless($passenger->hasRole(UserRole::PASSENGER), 404);

        $bookings = Booking::where('passenger_id', $passenger->id)
            ->with(['trip.driver:id,full_name', 'trip.vehicle:id,plate_number', 'trip.toda:id,code'])
            ->latest()->limit(20)->get();
        $ratings = RatingFeedback::whereIn('booking_id', $bookings->pluck('id'))->pluck('rating', 'booking_id');

        $this->logger->log('passenger_viewed', $passenger);

        return view('admin.passengers.show', [
            'passenger' => $passenger->load('passengerProfile'),
            'profile' => $passenger->passengerProfile,
            'bookings' => $bookings,
            'ratings' => $ratings,
            'stats' => [
                'total' => Booking::where('passenger_id', $passenger->id)->count(),
                'completed' => Booking::where('passenger_id', $passenger->id)->where('status', 'COMPLETED')->count(),
                'no_show' => Booking::where('passenger_id', $passenger->id)->where('status', 'NO_SHOW')->count(),
                'cancelled' => Booking::where('passenger_id', $passenger->id)->where('status', 'CANCELLED')->count(),
            ],
            'tickets' => SupportTicket::where('user_id', $passenger->id)->latest()->limit(10)->get(),
            'sos' => SosIncident::where('reported_by_user_id', $passenger->id)->latest()->limit(10)->get(),
            'contacts' => UserEmergencyContact::where('user_id', $passenger->id)->oldest()->get(),
            'kyc' => KycVerification::where('user_id', $passenger->id)->latest()->first(),
        ]);
    }

    /** Lift a suspension: booking works again and the no-show strikes start over. */
    public function unsuspend(Request $request, User $passenger): RedirectResponse
    {
        $profile = $this->profileOf($passenger);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        abort_unless($profile->is_suspended, 422, 'This passenger is not suspended.');

        $old = $profile->only(['is_suspended', 'no_show_strike_count']);
        $profile->update(['is_suspended' => false, 'no_show_strike_count' => 0]);
        $this->logger->log('passenger_unsuspended', $profile, $old, ['is_suspended' => false, 'no_show_strike_count' => 0, 'reason' => $data['reason']]);

        return back()->with('status', 'Suspension lifted. The passenger can book again and their strikes were reset.');
    }

    /** Suspend booking by hand (for example after a safety report). */
    public function suspend(Request $request, User $passenger): RedirectResponse
    {
        $profile = $this->profileOf($passenger);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        abort_if($profile->is_suspended, 422, 'This passenger is already suspended.');

        $profile->update(['is_suspended' => true]);
        $this->logger->log('passenger_suspended', $profile, ['is_suspended' => false], ['is_suspended' => true, 'reason' => $data['reason']]);

        return back()->with('status', 'Passenger suspended from booking.');
    }

    /** Record a no-show penalty as paid (for example cash at the TODA office) or waive it. */
    public function settlePenalty(Request $request, User $passenger): RedirectResponse
    {
        $profile = $this->profileOf($passenger);
        $data = $request->validate([
            'how' => ['required', 'in:PAID,WAIVED'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $balance = (float) $profile->unpaid_penalty_balance;
        abort_unless($balance > 0, 422, 'There is no unpaid penalty.');

        $profile->update(['unpaid_penalty_balance' => 0]);
        $this->logger->log('passenger_penalty_settled', $profile, ['unpaid_penalty_balance' => $balance], [
            'unpaid_penalty_balance' => 0, 'how' => $data['how'], 'reason' => $data['reason'],
        ]);

        return back()->with('status', ($data['how'] === 'PAID' ? 'Penalty marked as paid' : 'Penalty waived').' (₱'.number_format($balance, 2).').');
    }

    private function profileOf(User $passenger): PassengerProfile
    {
        abort_unless($passenger->hasRole(UserRole::PASSENGER), 404);

        return $passenger->passengerProfile ?? PassengerProfile::create(['user_id' => $passenger->id]);
    }
}
