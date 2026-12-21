<?php

namespace App\Jobs;

use App\Models\DispatchLog;
use App\Models\User;
use App\Services\PushNotificationService;
use App\Services\SmsOfferService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers one RidePushService message. Tried once: a second try could buzz the phone twice.
 * An offer is only sent while the driver can still answer it, and the phone gets the time left, so
 * one held up by poor signal never shows after the ride went to someone else.
 */
class SendRidePushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public string $userId,
        public string $title,
        public string $body,
        public array $data,
        public array $options = [],
        public ?string $offerId = null,
    ) {}

    public function handle(PushNotificationService $push): void
    {
        $options = $this->options;
        if ($this->offerId) {
            $offer = DispatchLog::find($this->offerId);
            $left = $offer && $offer->outcome === null
                ? SmsOfferService::secondsToAnswer($offer) - (now()->timestamp - $offer->offered_at->timestamp)
                : 0;
            if ($left <= 0) {
                return;
            }
            $options['ttl'] = $left;
        }

        $user = User::find($this->userId);
        if ($user) {
            $push->send($user, $this->title, $this->body, $this->data, saveToInbox: false, options: $options);
        }
    }
}
