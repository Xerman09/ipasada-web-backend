<?php

namespace App\Services;

use App\Models\Toda;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25: what a town sees across all its TODAs. Passengers are never named; drivers appear
 * only with their franchise details (name, body number, plate, MTOP), which the town already
 * holds. Rides count for a TODA when one of its drivers accepted them.
 */
class LguReportService
{
    public const COMPLAINT_CATEGORIES = ['RIDE_ISSUE', 'SAFETY', 'PAYMENT'];

    /** Days ahead that count as "expiring soon" on the registry and overview. */
    public const EXPIRING_DAYS = 30;

    public function __construct(private TodaMonthlyReportService $monthly, private FareOrdinanceService $ordinances) {}

    /** @return Collection<int, Toda> */
    public function todas(string $town): Collection
    {
        return Toda::where('lgu_municipality', $town)->orderBy('code')->get();
    }

    public function overview(string $town): array
    {
        $todas = $this->todas($town);
        $ids = $todas->pluck('id');
        $from = now()->startOfMonth();

        $rides = DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->whereIn('trips.toda_id', $ids)->where('bookings.is_delete', false)->where('bookings.status', 'COMPLETED')
            ->where('bookings.created_at', '>=', $from)
            ->selectRaw('trips.toda_id, COUNT(*) AS n')->groupBy('trips.toda_id')->pluck('n', 'toda_id');
        $members = DB::table('driver_toda_memberships')->whereIn('toda_id', $ids)->where('is_active', true)->where('is_delete', false)
            ->selectRaw('toda_id, COUNT(*) AS n')->groupBy('toda_id')->pluck('n', 'toda_id');
        $ratings = DB::table('ratings_feedback as r')->join('driver_toda_memberships as m', fn ($j) => $j->on('m.driver_id', '=', 'r.driver_id')->where('m.is_active', true)->where('m.is_delete', false))
            ->whereIn('m.toda_id', $ids)->where('r.is_delete', false)->where('r.created_at', '>=', $from)
            ->selectRaw('m.toda_id, AVG(r.rating) AS avg')->groupBy('m.toda_id')->pluck('avg', 'toda_id');
        $openComplaints = $this->complaintsQuery($ids)->whereIn('s.status', ['OPEN', 'IN_PROGRESS'])
            ->selectRaw('t.toda_id, COUNT(*) AS n')->groupBy('t.toda_id')->pluck('n', 'toda_id');
        $sos = $this->sosQuery($ids)->where('s.created_at', '>=', $from)
            ->selectRaw('t.toda_id, COUNT(*) AS n')->groupBy('t.toda_id')->pluck('n', 'toda_id');

        $registry = $this->registry($town);
        $papers = $registry->countBy('status');
        $fares = $this->ordinances->matrix($town)->keyBy(fn ($row) => $row['toda']->id);

        $rows = $todas->map(fn (Toda $t) => [
            'toda' => $t,
            'members' => (int) ($members[$t->id] ?? 0),
            'rides' => (int) ($rides[$t->id] ?? 0),
            'rating' => isset($ratings[$t->id]) ? round((float) $ratings[$t->id], 2) : null,
            'open_complaints' => (int) ($openComplaints[$t->id] ?? 0),
            'sos' => (int) ($sos[$t->id] ?? 0),
            'papers_expired' => $registry->where('toda_id', $t->id)->where('status', 'EXPIRED')->count(),
            'accreditation_ok' => ! $t->accreditation_valid_until || $t->accreditation_valid_until->gte(today()),
            'fares_ok' => $fares[$t->id]['compliant'] ?? true,
        ]);

        return [
            'kpis' => [
                'todas' => $todas->count(),
                'drivers' => (int) $members->sum(),
                'rides' => (int) $rides->sum(),
                'open_complaints' => (int) $openComplaints->sum(),
                'sos' => (int) $sos->sum(),
                'papers_expired' => (int) ($papers['EXPIRED'] ?? 0),
                'papers_expiring' => (int) ($papers['EXPIRING'] ?? 0),
                'fares_above' => $fares->where('compliant', false)->count(),
            ],
            'rows' => $rows,
            'has_ordinance' => collect($this->ordinances->currentForTown($town))->filter()->isNotEmpty(),
        ];
    }

    /**
     * The franchise registry: every active TODA member in the town with their tricycle, MTOP and
     * the papers that expire (license, NBI clearance, MTOP), and the earliest of those.
     *
     * @return Collection<int, array>
     */
    public function registry(string $town, array $filters = []): Collection
    {
        $today = Carbon::today();
        $soon = $today->copy()->addDays(self::EXPIRING_DAYS);

        $rows = DB::table('driver_toda_memberships as m')
            ->join('todas as t', 't.id', '=', 'm.toda_id')
            ->join('users as u', 'u.id', '=', 'm.driver_id')
            ->leftJoin('driver_profiles as p', 'p.user_id', '=', 'm.driver_id')
            ->leftJoin('vehicles as v', fn ($j) => $j->on('v.driver_id', '=', 'm.driver_id')->where('v.is_active', true)->where('v.is_delete', false))
            ->where('t.lgu_municipality', $town)->where('t.is_delete', false)
            ->where('m.is_active', true)->where('m.is_delete', false)
            ->when($filters['toda'] ?? null, fn ($q, $toda) => $q->where('t.id', $toda))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w->where('u.full_name', 'like', "%{$term}%")
                ->orWhere('v.plate_number', 'like', "%{$term}%")->orWhere('v.mtop_number', 'like', "%{$term}%")->orWhere('m.body_number', 'like', "%{$term}%")))
            ->orderBy('t.code')->orderByRaw('CAST(m.body_number AS UNSIGNED), m.body_number')
            ->get(['m.driver_id', 'u.full_name', 'm.body_number', 't.id as toda_id', 't.code as toda_code', 'p.verification_status',
                'p.license_expiration_date', 'v.plate_number', 'v.mtop_number', 'v.make_model', 'v.mtop_expiration_date']);

        // NBI clearance: the newest counted copy (a renewal counts once approved), like DriverComplianceService.
        $nbi = DB::table('driver_documents')->whereIn('driver_id', $rows->pluck('driver_id'))->where('document_type', 'NBI_CLEARANCE')
            ->where('is_delete', false)->whereNotNull('expiration_date')
            ->where(fn ($q) => $q->where('is_renewal', false)->orWhere('is_verified', true))
            ->selectRaw('driver_id, MAX(expiration_date) AS d')->groupBy('driver_id')->pluck('d', 'driver_id');

        $mapped = $rows->map(function ($r) use ($nbi, $today, $soon) {
            $dates = array_filter([
                'MTOP' => $r->mtop_expiration_date,
                'License' => $r->license_expiration_date,
                'NBI clearance' => $nbi[$r->driver_id] ?? null,
            ]);
            $earliest = $dates ? min($dates) : null;
            $earliestOf = $earliest ? array_search($earliest, $dates, true) : null;
            $status = ! $r->mtop_number ? 'NO_TRICYCLE'
                : ($earliest && Carbon::parse($earliest)->lt($today) ? 'EXPIRED'
                    : ($earliest && Carbon::parse($earliest)->lte($soon) ? 'EXPIRING' : 'VALID'));

            return [
                'driver_id' => $r->driver_id,
                'name' => $r->full_name,
                'body_number' => $r->body_number,
                'toda_id' => $r->toda_id,
                'toda_code' => $r->toda_code,
                'driver_status' => $r->verification_status,
                'plate' => $r->plate_number,
                'mtop' => $r->mtop_number,
                'make_model' => $r->make_model,
                'mtop_expires' => $r->mtop_expiration_date,
                'license_expires' => $r->license_expiration_date,
                'nbi_expires' => $nbi[$r->driver_id] ?? null,
                'earliest' => $earliest,
                'earliest_of' => $earliestOf,
                'status' => $status,
            ];
        });

        return ($filters['status'] ?? null) ? $mapped->where('status', $filters['status'])->values() : $mapped;
    }

    /** Recent SOS alerts and complaints in the town, without passenger details or message text. */
    public function safety(string $town, int $days = 90): array
    {
        $ids = $this->todas($town)->pluck('id');
        $since = now()->subDays($days);
        $body = fn ($q) => $q->leftJoin('driver_toda_memberships as m', fn ($j) => $j->on('m.driver_id', '=', 't.driver_id')->on('m.toda_id', '=', 't.toda_id')->where('m.is_delete', false));

        $sos = $body($this->sosQuery($ids))->join('todas as td', 'td.id', '=', 't.toda_id')->where('s.created_at', '>=', $since)
            ->orderByDesc('s.created_at')->limit(200)
            ->get(['s.id', 's.status', 's.created_at', 's.resolved_at', 'td.code as toda_code', 'm.body_number']);
        $complaints = $body($this->complaintsQuery($ids))->join('todas as td', 'td.id', '=', 't.toda_id')->where('s.created_at', '>=', $since)
            ->orderByDesc('s.created_at')->limit(200)
            ->get(['s.id', 's.category', 's.status', 's.created_at', 's.resolved_at', 'td.code as toda_code', 'm.body_number']);

        return ['days' => $days, 'sos' => $sos, 'complaints' => $complaints];
    }

    /** The town's month for the Sangguniang Bayan: every TODA's summary and the town totals. */
    public function monthly(string $town, CarbonImmutable $month): array
    {
        $rows = $this->todas($town)->map(fn (Toda $t) => $this->monthly->build($t, $month));
        $sum = fn (string $path) => $rows->sum(fn ($r) => data_get($r, $path));
        $ratings = $rows->sum(fn ($r) => $r['quality']['ratings']);
        $range = [$month->startOfMonth(), $month->endOfMonth()];
        $ids = $rows->pluck('toda.id');

        $newDrivers = DB::table('driver_toda_memberships')->whereIn('toda_id', $ids)->where('is_delete', false)
            ->whereBetween('approved_at', $range)->count();
        $registry = $this->registry($town)->countBy('status');

        return [
            'town' => $town,
            'month' => $month->startOfMonth(),
            'todas' => $rows,
            'totals' => [
                'completed' => (int) $sum('rides.completed'),
                'no_show' => (int) $sum('rides.no_show'),
                'cancelled' => (int) $sum('rides.cancelled'),
                'fares' => round((float) $sum('money.fares'), 2),
                'discounts' => round((float) $sum('money.discounts'), 2),
                'discounted_rides' => (int) $sum('money.discounted_rides'),
                'members' => (int) $sum('drivers.members'),
                'drove' => (int) $sum('drivers.drove'),
                'hours' => round((float) $sum('drivers.hours'), 1),
                'rating' => $ratings ? round($rows->sum(fn ($r) => ($r['quality']['rating'] ?? 0) * $r['quality']['ratings']) / $ratings, 2) : null,
                'ratings' => (int) $ratings,
                'complaints' => (int) $sum('quality.complaints'),
                'lost' => (int) $sum('quality.lost'),
                'lost_returned' => (int) $sum('quality.lost_returned'),
                'sos' => (int) $sum('quality.sos'),
                'sos_false_alarms' => (int) $sum('quality.sos_false_alarms'),
                'warnings' => (int) $sum('quality.warnings'),
                'suspensions' => (int) $sum('quality.suspensions'),
                'new_drivers' => $newDrivers,
            ],
            'papers' => ['expired' => (int) ($registry['EXPIRED'] ?? 0), 'expiring' => (int) ($registry['EXPIRING'] ?? 0)],
            'fares' => $this->ordinances->matrix($town),
            'has_ordinance' => collect($this->ordinances->currentForTown($town))->filter()->isNotEmpty(),
            'restrictions' => app(RoadRestrictionService::class)->forTown($town, true)->count(),
        ];
    }

    private function complaintsQuery(Collection $todaIds)
    {
        return DB::table('support_tickets as s')->join('bookings as b', 'b.id', '=', 's.booking_id')->join('trips as t', 't.id', '=', 'b.trip_id')
            ->whereIn('t.toda_id', $todaIds)->whereIn('s.category', self::COMPLAINT_CATEGORIES)->where('s.is_delete', false);
    }

    private function sosQuery(Collection $todaIds)
    {
        return DB::table('sos_incidents as s')->join('trips as t', 't.id', '=', 's.trip_id')
            ->whereIn('t.toda_id', $todaIds)->where('s.is_delete', false);
    }
}
