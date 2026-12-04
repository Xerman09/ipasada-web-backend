<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Errand;
use App\Models\SosIncident;
use App\Models\SupportTicket;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Rides log: every booking with its trip, for support and SOS follow-up. Filter by date, TODA,
 * status and ride type, or search a passenger, driver, plate or drop-off; open one for its timeline.
 * Admins see every TODA. A TODA president sees only rides their TODA's drivers took, without
 * passenger mobile numbers, risk scores or support requests.
 */
class RideLogController extends Controller
{
    public const STATUSES = ['PENDING', 'ACCEPTED', 'BOARDED', 'COMPLETED', 'CANCELLED', 'NO_SHOW'];

    public const TYPES = ['IRIDE', 'WERIDE', 'WERIDE_SHARED', 'PABILI', 'PADALA'];

    public function index(Request $request): View
    {
        $isAdmin = $request->user()->isAdmin();
        $f = $this->filters($request, $isAdmin ? null : $request->user()->toda_id);
        $query = $this->query($f);
        if ($isAdmin && ($todaIds = TownScope::todaIds($request->user())) !== null) {
            $query->whereHas('trip', fn ($t) => $t->whereIn('toda_id', $todaIds));
        }

        $summary = (clone $query)->toBase()
            ->select(DB::raw("COUNT(*) AS total, SUM(bookings.status = 'COMPLETED') AS completed, SUM(bookings.status = 'NO_SHOW') AS no_show, SUM(bookings.status = 'CANCELLED') AS cancelled, SUM(CASE WHEN bookings.status = 'COMPLETED' THEN bookings.calculated_fare ELSE 0 END) AS fares"))
            ->first();

        return view('admin.rides.index', [
            'rides' => $query->with(['passenger:id,full_name,phone_number', 'trip.driver:id,full_name', 'trip.vehicle:id,plate_number', 'trip.toda:id,code', 'errand:id,booking_id,kind'])
                ->latest('bookings.created_at')->paginate(30)->withQueryString(),
            'summary' => $summary,
            'filters' => $f,
            'todas' => $isAdmin ? TownScope::whereTown(Toda::query(), $request->user())->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'isAdmin' => $isAdmin,
            'routes' => $isAdmin ? 'admin.rides' : 'toda.rides',
        ]);
    }

    public function show(Request $request, Booking $ride, ActivityLoggerService $logger): View
    {
        $isAdmin = $request->user()->isAdmin();
        // EnsureTodaScope already refuses another TODA's ride; this keeps the rule if the route moves.
        abort_unless($isAdmin || ($ride->trip?->toda_id && $ride->trip->toda_id === $request->user()->toda_id), 403, 'This ride belongs to another TODA.');
        $ride->load([
            'passenger:id,full_name,phone_number',
            'trip.driver:id,full_name,phone_number', 'trip.vehicle:id,plate_number,make_model', 'trip.toda:id,name,code', 'trip.terminal:id,name',
            'trip.commissionRecord', 'trip.bookings.passenger:id,full_name',
            'dispatchLogs.driver:id,full_name', 'payments', 'rating', 'errand',
        ]);
        $logger->log('ride_viewed', $ride);

        $timeline = collect([
            ['Booked', $ride->created_at],
            ['Driver accepted', $ride->dispatchLogs->firstWhere('outcome', 'ACCEPTED')?->responded_at],
            ['Driver arrived at pickup', $ride->driver_arrived_at],
            [$ride->errand ? 'Errand picked up (photo)' : 'Passenger boarded (PIN checked)', $ride->boarded_at],
            ['Dropped off', $ride->dropped_off_at],
            ['Trip completed', $ride->trip?->completed_at],
        ])->filter(fn ($step) => $step[1] !== null)->sortBy(fn ($step) => $step[1])->values();

        return view('admin.rides.show', [
            'ride' => $ride,
            'timeline' => $timeline,
            'sos' => $ride->trip_id ? SosIncident::where('trip_id', $ride->trip_id)->with('reporter:id,full_name')->latest()->get() : collect(),
            'tickets' => $isAdmin ? SupportTicket::where('booking_id', $ride->id)->latest()->get() : collect(),
            'topics' => SupportTicketController::CATEGORY_LABELS,
            'isAdmin' => $isAdmin,
            'routes' => $isAdmin ? 'admin.rides' : 'toda.rides',
        ]);
    }

    /** @return array{from: string, to: string, toda: ?string, status: ?string, type: ?string, q: string} */
    private function filters(Request $request, ?string $presidentToda = null): array
    {
        $date = function (?string $value, CarbonImmutable $default): CarbonImmutable {
            try {
                return $value ? CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay() : $default;
            } catch (\Throwable) {
                return $default;
            }
        };
        $to = $date($request->query('to'), CarbonImmutable::today());
        $from = $date($request->query('from'), $to->subDays(6));
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            // A president is always held to their own TODA, whatever the URL says.
            'toda' => $presidentToda ?? Toda::whereKey((string) $request->query('toda'))->value('id'),
            'status' => in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : null,
            'type' => in_array($request->query('type'), self::TYPES, true) ? $request->query('type') : null,
            'q' => trim((string) $request->query('q')),
        ];
    }

    private function query(array $f): Builder
    {
        return Booking::query()
            ->select('bookings.*')
            ->whereBetween('bookings.created_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['toda'], fn ($q, $toda) => $q->whereHas('trip', fn ($t) => $t->where('toda_id', $toda)))
            ->when($f['status'], fn ($q, $status) => $q->where('bookings.status', $status))
            // Phase 24: pabili and padala are filtered by their errand, not the trip type.
            ->when($f['type'], fn ($q, $type) => in_array($type, Errand::KINDS, true)
                ? $q->whereHas('errand', fn ($e) => $e->where('kind', $type))
                : $q->where('bookings.trip_type', $type))
            ->when($f['q'] !== '', function ($q) use ($f) {
                $term = '%'.$f['q'].'%';
                $digits = preg_replace('/\D/', '', $f['q']);
                $q->where(function ($q) use ($term, $digits) {
                    $q->where('bookings.dropoff_address', 'like', $term)
                        ->orWhere('bookings.pickup_address', 'like', $term)
                        ->orWhereHas('passenger', function ($p) use ($term, $digits) {
                            $p->where('full_name', 'like', $term);
                            if (strlen($digits) >= 4) {
                                $p->orWhere('phone_number', 'like', '%'.substr($digits, -10).'%');
                            }
                        })
                        ->orWhereHas('trip.driver', fn ($d) => $d->where('full_name', 'like', $term))
                        ->orWhereHas('trip.vehicle', fn ($v) => $v->where('plate_number', 'like', $term));
                });
            });
    }
}
