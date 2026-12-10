<?php

namespace App\Jobs;

use App\Models\Town;
use App\Models\TownWaitlist;
use App\Services\PushNotificationService;
use App\Services\SmsService;
use App\Support\Text;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 35.2: tells every passenger waiting for a town that it is open, by push and SMS, in their
 * own language. Each one is marked as told, so a town paused and reopened does not text them again.
 */
class NotifyTownOpenedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public function __construct(public Town $town) {}

    public function handle(PushNotificationService $push, SmsService $sms): void
    {
        if (! $this->town->isActive()) {
            return;
        }

        TownWaitlist::with('user')->where('town_id', $this->town->id)->whereNull('notified_at')
            ->chunkById(200, function ($waiting) use ($push, $sms) {
                foreach ($waiting as $entry) {
                    $user = $entry->user;
                    if ($user) {
                        $vars = ['town' => $this->town->name];
                        rescue(fn () => $push->send($user, Text::for($user, 'iPasada is open in {town}', $vars), Text::for($user, 'You can now book a tricycle in {town}. Open the app to ride.', $vars), ['type' => 'TOWN_OPENED', 'town' => $this->town->name]), report: true);
                        if ($user->phone_number) {
                            $sms->send($user->phone_number, Text::for($user, 'iPasada is now open in {town}. Open the app to book a tricycle.', $vars));
                        }
                    }
                    $entry->update(['notified_at' => now()]);
                }
            });
    }
}
