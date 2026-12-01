<?php

namespace App\Services;

use App\Models\Toda;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One TODA's month, for the TODA meeting and the LGU: rides, money, driver activity and service
 * quality (ratings, complaints, lost items, SOS, conduct actions). Rides belong to a TODA through
 * the trip a driver accepted; requests no driver took are not counted here. Drivers are named
 * (it is their own TODA); passengers never are.
 */
class TodaMonthlyReportService
{
    public function build(Toda $toda, CarbonImmutable $month): array
    {
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        $range = [$from, $to];

        $bookings = DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->where('trips.toda_id', $toda->id)->where('bookings.is_delete', false)
            ->whereBetween('bookings.created_at', $range);

        $byStatus = (clone $bookings)->selectRaw('bookings.status, COUNT(*) AS n')->groupBy('bookings.status')->pluck('n', 'status');
        $money = (clone $bookings)->where('bookings.status', 'COMPLETED')
            ->selectRaw('COALESCE(SUM(bookings.calculated_fare), 0) AS fares, COALESCE(SUM(bookings.discount_amount_applied), 0) AS discounts, SUM(bookings.discount_amount_applied > 0) AS discounted')
            ->first();
        $commission = (float) DB::table('commission_records')->join('trips', 'trips.id', '=', 'commission_records.trip_id')
            ->where('trips.toda_id', $toda->id)->where('commission_records.is_delete', false)
            ->whereBetween('commission_records.created_at', $range)->sum('commission_records.commission_amount');

        // Busiest day of the week and hour, from completed rides.
        $completed = (clone $bookings)->where('bookings.status', 'COMPLETED');
        $weekday = (clone $completed)->selectRaw('DAYOFWEEK(bookings.created_at) AS d, COUNT(*) AS n')->groupBy('d')->orderByDesc('n')->first();
        $hour = (clone $completed)->selectRaw('HOUR(bookings.created_at) AS h, COUNT(*) AS n')->groupBy('h')->orderByDesc('n')->first();

        $members = DB::table('driver_toda_memberships as m')->join('users as u', 'u.id', '=', 'm.driver_id')
            ->where('m.toda_id', $toda->id)->where('m.is_active', true)->where('m.is_delete', false)
            ->get(['u.id', 'u.full_name', 'm.body_number']);
        $memberIds = $members->pluck('id');

        $perDriver = (clone $completed)->selectRaw('trips.driver_id, COUNT(*) AS passengers, SUM(bookings.calculated_fare) AS fares')
            ->groupBy('trips.driver_id')->get()->keyBy('driver_id');
        $minutes = DB::table('driver_activity_days')->whereIn('driver_id', $memberIds)->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('driver_id, SUM(online_minutes) AS minutes, COUNT(*) AS days')->groupBy('driver_id')->get()->keyBy('driver_id');
        $ratings = DB::table('ratings_feedback')->where('is_delete', false)->whereIn('driver_id', $memberIds)->whereBetween('created_at', $range)
            ->selectRaw('driver_id, AVG(rating) AS avg, COUNT(*) AS n, SUM(rating <= 2) AS low')->groupBy('driver_id')->get()->keyBy('driver_id');

        $drivers = $members->map(fn ($m) => [
            'name' => $m->full_name,
            'body_number' => $m->body_number,
            'passengers' => (int) ($perDriver[$m->id]->passengers ?? 0),
            'fares' => round((float) ($perDriver[$m->id]->fares ?? 0), 2),
            'hours' => round(((int) ($minutes[$m->id]->minutes ?? 0)) / 60, 1),
            'days' => (int) ($minutes[$m->id]->days ?? 0),
            'rating' => isset($ratings[$m->id]) ? round((float) $ratings[$m->id]->avg, 2) : null,
            'low_ratings' => (int) ($ratings[$m->id]->low ?? 0),
        ])->sortByDesc('passengers')->values();

        $allRatings = $ratings->values();
        $ratingCount = (int) $allRatings->sum('n');

        $complaints = DB::table('support_tickets as s')->join('bookings as b', 'b.id', '=', 's.booking_id')->join('trips as t', 't.id', '=', 'b.trip_id')
            ->where('t.toda_id', $toda->id)->whereIn('s.category', ['RIDE_ISSUE', 'SAFETY', 'PAYMENT'])->whereBetween('s.created_at', $range)
            ->selectRaw('s.category, COUNT(*) AS n')->groupBy('s.category')->pluck('n', 'category');
        $lost = DB::table('lost_items')->where('toda_id', $toda->id)->whereBetween('created_at', $range)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $sos = DB::table('sos_incidents as s')->join('trips as t', 't.id', '=', 's.trip_id')->where('t.toda_id', $toda->id)
            ->where('s.is_delete', false)->whereBetween('s.created_at', $range)
            ->selectRaw('s.status, COUNT(*) AS n')->groupBy('s.status')->pluck('n', 'status');
        $conduct = DB::table('driver_conduct_actions')->whereIn('driver_id', $memberIds)->where('is_delete', false)->whereBetween('created_at', $range)
            ->selectRaw('action, COUNT(*) AS n')->groupBy('action')->pluck('n', 'action');

        $days = ['', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        return [
            'toda' => $toda,
            'month' => $from,
            'rides' => [
                'completed' => (int) ($byStatus['COMPLETED'] ?? 0),
                'no_show' => (int) ($byStatus['NO_SHOW'] ?? 0),
                'cancelled' => (int) ($byStatus['CANCELLED'] ?? 0),
                'busiest_day' => $weekday ? $days[$weekday->d] : null,
                'busiest_hour' => $hour ? CarbonImmutable::createFromTime((int) $hour->h)->format('g A').' to '.CarbonImmutable::createFromTime(((int) $hour->h + 1) % 24)->format('g A') : null,
            ],
            'money' => [
                'fares' => round((float) ($money->fares ?? 0), 2),
                'discounts' => round((float) ($money->discounts ?? 0), 2),
                'discounted_rides' => (int) ($money->discounted ?? 0),
                'commission' => round($commission, 2),
            ],
            'drivers' => [
                'members' => $members->count(),
                'drove' => $drivers->where('passengers', '>', 0)->count(),
                'hours' => round($drivers->sum('hours'), 1),
                'list' => $drivers,
            ],
            'quality' => [
                'rating' => $ratingCount ? round($allRatings->sum(fn ($r) => $r->avg * $r->n) / $ratingCount, 2) : null,
                'ratings' => $ratingCount,
                'low_ratings' => (int) $allRatings->sum('low'),
                'complaints' => (int) $complaints->sum(),
                'complaints_by' => $complaints->map(fn ($n) => (int) $n)->all(),
                'lost' => (int) $lost->sum(),
                'lost_returned' => (int) ($lost['RETURNED'] ?? 0),
                'sos' => (int) $sos->sum(),
                'sos_false_alarms' => (int) ($sos['FALSE_ALARM'] ?? 0),
                'warnings' => (int) ($conduct['WARNING'] ?? 0),
                'suspensions' => (int) ($conduct['SUSPENSION'] ?? 0),
            ],
        ];
    }

    /** Drivers of this TODA working right now: in a terminal queue or on a trip. */
    public function onDuty(Toda $toda): Collection
    {
        $fresh = now()->subMinutes(5);
        $queued = DB::table('terminal_queues as q')->join('terminals as t', 't.id', '=', 'q.terminal_id')->join('users as u', 'u.id', '=', 'q.driver_id')
            ->leftJoin('driver_toda_memberships as m', fn ($j) => $j->on('m.driver_id', '=', 'q.driver_id')->where('m.is_active', true))
            ->where('t.toda_id', $toda->id)->where('q.is_delete', false)->whereIn('q.status', ['WAITING', 'OFFERED', 'ON_TRIP'])
            ->get(['u.id', 'u.full_name', 'u.phone_number', 'm.body_number', 't.name as terminal', 'q.status', 'q.queue_position', 'q.joined_at', 'q.last_heartbeat_at']);

        $onTrip = DB::table('trips as tr')->join('users as u', 'u.id', '=', 'tr.driver_id')
            ->leftJoin('driver_toda_memberships as m', fn ($j) => $j->on('m.driver_id', '=', 'tr.driver_id')->where('m.is_active', true))
            ->where('tr.toda_id', $toda->id)->where('tr.is_delete', false)->whereIn('tr.status', ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'])
            ->get(['u.id', 'u.full_name', 'u.phone_number', 'm.body_number', 'tr.status as trip_status', 'tr.started_at', 'tr.created_at'])->keyBy('id');

        $rows = $queued->map(fn ($q) => [
            'driver_id' => $q->id, 'name' => $q->full_name, 'phone' => $q->phone_number, 'body_number' => $q->body_number,
            'where' => $q->terminal,
            'status' => isset($onTrip[$q->id]) || $q->status === 'ON_TRIP' ? 'ON_TRIP' : $q->status,
            'position' => $q->status === 'WAITING' ? (int) $q->queue_position : null,
            'since' => $q->joined_at,
            'signal_lost' => $q->status !== 'ON_TRIP' && (! $q->last_heartbeat_at || $q->last_heartbeat_at < $fresh),
        ]);
        foreach ($onTrip as $id => $t) {
            if (! $rows->contains('driver_id', $id)) {
                $rows->push(['driver_id' => $id, 'name' => $t->full_name, 'phone' => $t->phone_number, 'body_number' => $t->body_number,
                    'where' => 'On a trip', 'status' => 'ON_TRIP', 'position' => null, 'since' => $t->started_at ?? $t->created_at, 'signal_lost' => false]);
            }
        }

        $order = ['ON_TRIP' => 0, 'OFFERED' => 1, 'WAITING' => 2];

        return $rows->sortBy([fn ($a, $b) => $order[$a['status']] <=> $order[$b['status']], fn ($a, $b) => ($a['position'] ?? 0) <=> ($b['position'] ?? 0)])->values();
    }
}
