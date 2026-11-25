<?php

namespace App\Http\Controllers\Web\Toda;

use App\Events\TerminalQueueUpdated;
use App\Http\Controllers\Controller;
use App\Models\QueueLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Services\ActivityLoggerService;
use App\Services\QueueBoardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Live FIFO board for the president's terminals, with manual re-ordering and removal (audited).
 */
class TodaQueueMonitorController extends Controller
{
    public function __construct(private QueueBoardService $board, private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        return $this->render($request, Terminal::where('toda_id', $request->user()->toda_id)->orderBy('name')->get());
    }

    /** Single-terminal board. EnsureTodaScope already rejected terminals of other TODAs with 403. */
    public function terminal(Request $request, Terminal $terminal): View
    {
        return $this->render($request, collect([$terminal]));
    }

    private function render(Request $request, $terminals): View
    {
        $todaId = $request->user()->toda_id;

        return view('toda.queue.index', [
            'terminals' => $terminals,
            'rows' => $this->board->rows($todaId)->whereIn('terminal_id', $terminals->pluck('id'))->values(),
            'mapTerminals' => $this->board->terminalsForMap($todaId)->whereIn('id', $terminals->pluck('id'))->values(),
        ]);
    }

    public function move(Request $request, TerminalQueue $entry): RedirectResponse
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(['up', 'down'])],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ], ['reason.required' => 'Add a short reason. Every manual queue change is audited.']);

        $moved = DB::transaction(function () use ($entry, $data) {
            $rows = TerminalQueue::where('terminal_id', $entry->terminal_id)
                ->whereIn('status', ['WAITING', 'OFFERED'])
                ->orderBy('queue_position')
                ->lockForUpdate()
                ->get();

            $index = $rows->search(fn ($r) => $r->id === $entry->id);
            $swapWith = $rows->get($data['direction'] === 'up' ? $index - 1 : $index + 1);
            if ($index === false || ! $swapWith) {
                return false;
            }

            $current = $rows[$index];
            [$a, $b] = [$current->queue_position, $swapWith->queue_position];
            $current->update(['queue_position' => $b]);
            $swapWith->update(['queue_position' => $a]);

            QueueLog::create([
                'terminal_id' => $entry->terminal_id,
                'driver_id' => $current->driver_id,
                'event' => 'MANUAL_REORDER',
                'notes' => "Moved {$data['direction']} from #{$a} to #{$b}: {$data['reason']}",
            ]);

            return [$a, $b];
        });

        if (! $moved) {
            return back()->withErrors(['queue' => 'That driver is already at the '.($data['direction'] === 'up' ? 'front' : 'end').' of the queue.']);
        }

        $this->logger->log('queue_reordered', $entry, ['queue_position' => $moved[0]], ['queue_position' => $moved[1], 'reason' => $data['reason']]);
        TerminalQueueUpdated::safeDispatch($entry->terminal_id, 'manual_reorder');

        return back()->with('status', "Driver moved to position #{$moved[1]}.");
    }

    public function remove(Request $request, TerminalQueue $entry): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], [
            'reason.required' => 'Add a short reason. Every manual queue change is audited.',
        ]);

        DB::transaction(function () use ($entry, $data) {
            $entry = TerminalQueue::whereKey($entry->id)->lockForUpdate()->first();
            $position = $entry->queue_position;

            $entry->update(['status' => 'OFFLINE']);

            TerminalQueue::where('terminal_id', $entry->terminal_id)
                ->whereIn('status', ['WAITING', 'OFFERED'])
                ->where('queue_position', '>', $position)
                ->decrement('queue_position');

            QueueLog::create([
                'terminal_id' => $entry->terminal_id,
                'driver_id' => $entry->driver_id,
                'event' => 'REMOVED_BY_PRESIDENT',
                'notes' => $data['reason'],
            ]);
        });

        $this->logger->log('queue_driver_removed', $entry, ['status' => 'WAITING'], ['status' => 'OFFLINE', 'reason' => $data['reason']]);
        TerminalQueueUpdated::safeDispatch($entry->terminal_id, 'driver_removed');

        return back()->with('status', 'Driver removed from the queue. Everyone behind moved up one place.');
    }
}
