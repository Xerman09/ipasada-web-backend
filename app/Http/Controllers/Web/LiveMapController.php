<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\SosIncident;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Services\DriverLocationService;
use App\Support\TownScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\View\View;

/**
 * Live operations map: on-duty drivers (from their GPS pings), active trips with pickups and
 * drop-offs, terminal queues and open SOS alerts on one map, refreshed every 10 seconds. Admins
 * see every TODA and can filter; a TODA president sees only their own TODA.
 */
class LiveMapController extends Controller
{
    public function index(Request $request): View
    {
        $isAdmin = $request->user()->isAdmin();

        return view('live-map.index', [
            'isAdmin' => $isAdmin,
            'todas' => $isAdmin ? TownScope::whereTown(Toda::query(), $request->user())->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'feedUrl' => route($isAdmin ? 'admin.live-map.feed' : 'toda.live-map.feed'),
            'routes' => $isAdmin ? 'admin' : 'toda',
            'initial' => $this->feed($request)->getData(true),
        ]);
    }

    /** GET …/live-map/feed?toda=: everything on the map, as JSON. */
    public function feed(Request $request): JsonResponse
    {
        $user = $request->user();
        // One TODA, an admin's towns' TODAs (a list), or null for everything.
        $todaId = $user->isAdmin() ? (TownScope::pickToda($user, $request->query('toda')) ?? TownScope::todaFilter($user)) : $user->toda_id;

        $driverTodas = DriverTodaMembership::where('is_active', true)->when($todaId, fn ($q) => $q->whereIn('toda_id', (array) $todaId))
            ->with('toda:id,code')->get()->keyBy('driver_id');

        $terminals = Terminal::when($todaId, fn ($q) => $q->whereIn('toda_id', (array) $todaId))->with('toda:id,code')->get();
        $queueCounts = TerminalQueue::whereIn('terminal_id', $terminals->pluck('id'))->whereIn('status', ['WAITING', 'OFFERED'])
            ->selectRaw('terminal_id, COUNT(*) AS total')->groupBy('terminal_id')->pluck('total', 'terminal_id');
        $inQueue = TerminalQueue::whereIn('terminal_id', $terminals->pluck('id'))->whereIn('status', ['WAITING', 'OFFERED'])
            ->pluck('terminal_id', 'driver_id');

        $trips = Trip::whereIn('status', DriverLocationService::ACTIVE_TRIP_STATUSES)
            ->when($todaId, fn ($q) => $q->whereIn('toda_id', (array) $todaId))
            ->with(['driver:id,full_name', 'toda:id,code', 'vehicle:id,plate_number', 'bookings' => fn ($q) => $q->whereIn('status', ['ACCEPTED', 'BOARDED'])])
            ->get();
        $onTrip = $trips->pluck('id', 'driver_id');

        $positions = $this->onlinePositions();
        $names = User::whereIn('id', array_keys($positions))->pluck('full_name', 'id');
        $profiles = DriverProfile::whereIn('user_id', array_keys($positions))->pluck('id', 'user_id');

        $drivers = collect($positions)
            ->filter(fn ($pos, $id) => ! $todaId || $driverTodas->has($id))
            ->map(fn ($pos, $id) => [
                'id' => $id,
                'name' => $names[$id] ?? 'Driver',
                'toda' => $driverTodas[$id]?->toda?->code,
                'body_number' => $driverTodas[$id]?->body_number,
                'lat' => $pos['lat'], 'lng' => $pos['lng'],
                'seen_seconds_ago' => $pos['seen'],
                'state' => isset($onTrip[$id]) ? 'ON_TRIP' : (isset($inQueue[$id]) ? 'IN_QUEUE' : 'ONLINE'),
                'trip_id' => $onTrip[$id] ?? null,
                'profile_id' => $profiles[$id] ?? null,
            ])->values();

        $sos = SosIncident::whereIn('status', ['TRIGGERED', 'RESPONDED'])
            ->when($todaId, fn ($q) => $q->whereHas('trip', fn ($t) => $t->whereIn('toda_id', (array) $todaId)))
            ->with('reporter:id,full_name')->latest()->get()
            ->filter(fn ($s) => $s->location)
            ->map(fn ($s) => [
                'id' => $s->id, 'status' => $s->status, 'reporter' => $s->reporter?->full_name,
                'lat' => $s->location->latitude, 'lng' => $s->location->longitude,
                'minutes_ago' => (int) $s->created_at->diffInMinutes(now()),
            ])->values();

        return response()->json([
            'updated_at' => now()->toIso8601String(),
            'counts' => [
                'online' => $drivers->count(),
                'on_trip' => $drivers->where('state', 'ON_TRIP')->count(),
                // Everyone waiting at a terminal, whether or not their app is sending GPS right now.
                'in_queue' => (int) $queueCounts->sum(),
                'active_trips' => $trips->count(),
                'open_sos' => $sos->count(),
            ],
            'drivers' => $drivers,
            'trips' => $trips->map(fn (Trip $t) => [
                'id' => $t->id,
                'status' => $t->status,
                'driver' => $t->driver?->full_name,
                'driver_id' => $t->driver_id,
                'plate' => $t->vehicle?->plate_number,
                'toda' => $t->toda?->code,
                'stops' => $t->bookings->map(fn ($b) => [
                    'booking_id' => $b->id,
                    'boarded' => $b->status === 'BOARDED',
                    'pickup' => ['lat' => $b->pickup_location->latitude, 'lng' => $b->pickup_location->longitude],
                    'dropoff' => ['lat' => $b->dropoff_location->latitude, 'lng' => $b->dropoff_location->longitude, 'address' => $b->dropoff_address],
                ])->values(),
            ])->values(),
            'terminals' => $terminals->filter(fn ($t) => $t->location)->map(fn (Terminal $t) => [
                'id' => $t->id, 'name' => $t->name, 'toda_code' => $t->toda?->code,
                'lat' => $t->location->latitude, 'lng' => $t->location->longitude,
                'radius' => $t->geofence_radius_meters, 'is_active' => (bool) ($t->is_active ?? true),
                'queue' => (int) ($queueCounts[$t->id] ?? 0),
            ])->values(),
            'sos' => $sos,
        ]);
    }

    /**
     * Drivers who sent a GPS fix recently, from the Redis index DriverLocationService keeps.
     *
     * @return array<string, array{lat: float, lng: float, seen: int}>
     */
    private function onlinePositions(): array
    {
        try {
            $seen = Redis::zrangebyscore(DriverLocationService::SEEN_KEY, (string) (now()->timestamp - DriverLocationService::OFFLINE_AFTER_SECONDS), '+inf', ['withscores' => true]);
            if (! $seen) {
                return [];
            }
            $ids = array_keys($seen);
            $coords = Redis::geopos(DriverLocationService::GEO_KEY, ...$ids);
        } catch (\Throwable) {
            return []; // Redis down: the map still shows trips, terminals and SOS from the database.
        }

        $out = [];
        foreach ($ids as $i => $id) {
            $c = $coords[$i] ?? null;
            if (is_array($c) && isset($c[0], $c[1])) {
                $out[$id] = ['lat' => (float) $c[1], 'lng' => (float) $c[0], 'seen' => max(0, now()->timestamp - (int) $seen[$id])];
            }
        }

        return $out;
    }
}
