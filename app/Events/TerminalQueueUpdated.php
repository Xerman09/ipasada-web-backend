<?php

namespace App\Events;

use App\Services\QueueBoardService;
use App\Support\SafeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Broadcast on private-terminal.{terminalId} whenever the FIFO order changes.
 */
class TerminalQueueUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $terminalId, public string $reason = 'updated') {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('terminal.'.$this->terminalId)];
    }

    public function broadcastAs(): string
    {
        return 'TerminalQueueUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'terminal_id' => $this->terminalId,
            'reason' => $this->reason,
            'queue' => app(QueueBoardService::class)->rows(terminalId: $this->terminalId)->all(),
        ];
    }

    /**
     * Broadcast without breaking the request when the Reverb server is offline.
     */
    public static function safeDispatch(string $terminalId, string $reason = 'updated'): void
    {
        SafeBroadcast::send(new static($terminalId, $reason));
    }
}
