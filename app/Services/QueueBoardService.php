<?php

namespace App\Services;

use App\Models\DriverTodaMembership;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use Illuminate\Support\Collection;

/**
 * Builds the live FIFO terminal queue rows shown on the web portals.
 */
class QueueBoardService
{
    /** Heartbeats older than this are flagged stale (the watchdog removes them after 2 minutes). */
    public const STALE_AFTER_SECONDS = 90;

    /**
     * @param  string|list<string>|null  $todaId  one TODA, a list (an admin's towns), or null = all TODAs
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(string|array|null $todaId = null, ?string $terminalId = null): Collection
    {
        $entries = TerminalQueue::query()
            ->with(['driver:id,full_name,phone_number', 'terminal:id,name,toda_id', 'terminal.toda:id,code,name'])
            ->whereIn('status', ['WAITING', 'OFFERED'])
            ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
            ->when($todaId, fn ($q) => $q->whereHas('terminal', fn ($t) => $t->whereIn('toda_id', (array) $todaId)))
            ->orderBy('terminal_id')
            ->orderBy('queue_position')
            ->get();

        $bodyNumbers = DriverTodaMembership::query()
            ->whereIn('driver_id', $entries->pluck('driver_id'))
            ->where('is_active', true)
            ->get(['driver_id', 'toda_id', 'body_number'])
            ->keyBy(fn ($m) => $m->driver_id.'|'.$m->toda_id);

        return $entries->map(function (TerminalQueue $entry) use ($bodyNumbers) {
            $heartbeat = $entry->last_heartbeat_at;
            $age = $heartbeat ? (int) $heartbeat->diffInSeconds(now(), true) : null;

            return [
                'id' => $entry->id,
                'terminal_id' => $entry->terminal_id,
                'terminal_name' => $entry->terminal?->name,
                'toda_code' => $entry->terminal?->toda?->code,
                'position' => $entry->queue_position,
                'status' => $entry->status,
                'driver_id' => $entry->driver_id,
                'driver_name' => $entry->driver?->full_name ?? 'Unnamed driver',
                'body_number' => $bodyNumbers[$entry->driver_id.'|'.$entry->terminal?->toda_id]->body_number ?? '—',
                'heartbeat_age' => $age,
                'heartbeat_label' => $age === null ? 'No signal' : ($age < 60 ? $age.'s ago' : intdiv($age, 60).'m ago'),
                'is_stale' => $age === null || $age > self::STALE_AFTER_SECONDS,
                'joined_at' => $entry->joined_at?->format('g:i A'),
            ];
        })->values();
    }

    /**
     * Terminals for map rendering.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function terminalsForMap(string|array|null $todaId = null): Collection
    {
        return Terminal::query()
            ->with('toda:id,code')
            ->when($todaId, fn ($q) => $q->whereIn('toda_id', (array) $todaId))
            ->get()
            ->map(fn (Terminal $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'toda_code' => $t->toda?->code,
                'lat' => $t->location?->latitude,
                'lng' => $t->location?->longitude,
                'radius' => $t->geofence_radius_meters,
                'is_active' => $t->is_active,
            ]);
    }
}
