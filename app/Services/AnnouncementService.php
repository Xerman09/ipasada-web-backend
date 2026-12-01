<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who an announcement reaches, what each person sees in the app, and the push notifications.
 * Drivers count as "in a TODA" through their active membership. Promos reach only passengers
 * who turned promos on (users.notify_promos), as RA 10173 expects for marketing.
 */
class AnnouncementService
{
    public function __construct(private readonly PushNotificationService $push) {}

    /** The people an announcement is for. */
    public function recipients(Announcement $a): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->where(function ($q) use ($a) {
                $drivers = fn ($q) => $q->where('role', UserRole::DRIVER)
                    ->when($a->toda_id, fn ($q) => $q->whereHas('todaMemberships', fn ($m) => $m->where('toda_id', $a->toda_id)->where('is_active', true)));
                $passengers = fn ($q) => $q->where('role', UserRole::PASSENGER)
                    ->when($a->kind === 'PROMO', fn ($q) => $q->where('notify_promos', true));

                // A promo is for passengers only; a TODA announcement is for that TODA's drivers only.
                $toDrivers = $a->audience !== 'PASSENGERS' && $a->kind !== 'PROMO';
                $toPassengers = $a->audience !== 'DRIVERS' && ! $a->toda_id;
                if ($toDrivers) {
                    $q->orWhere($drivers);
                }
                if ($toPassengers) {
                    $q->orWhere($passengers);
                }
                if (! $toDrivers && ! $toPassengers) {
                    $q->whereRaw('1 = 0'); // a combination that reaches nobody must not reach everybody
                }
            });
    }

    /** Live announcements this person should see and hasn't dismissed, newest first. */
    public function forUser(User $user): Collection
    {
        return Announcement::live()
            ->whereNotIn('id', DB::table('announcement_dismissals')->where('user_id', $user->id)->select('announcement_id'))
            ->latest('starts_at')->limit(20)->get()
            ->filter(fn (Announcement $a) => $this->recipients($a)->whereKey($user->id)->exists())
            ->values();
    }

    /**
     * Scheduled: sends the push for announcements that have started and asked for one. Each is
     * sent once; recipients without a push token are skipped (they still see the banner).
     */
    public function sendDuePushes(): int
    {
        $sent = 0;
        Announcement::live()->where('send_push', true)->whereNull('pushed_at')->get()
            ->each(function (Announcement $a) use (&$sent) {
                // Claim it first so an overlapping run can't send it twice.
                $claimed = Announcement::whereKey($a->id)->whereNull('pushed_at')->update(['pushed_at' => now()]);
                if (! $claimed) {
                    return;
                }
                $count = 0;
                $this->recipients($a)->whereNotNull('fcm_token')->lazyById(200)->each(function (User $u) use ($a, &$count) {
                    if ($this->push->send($u, $a->title, mb_strimwidth($a->body, 0, 180, '…'), ['type' => 'ANNOUNCEMENT', 'announcement_id' => $a->id])) {
                        $count++;
                    }
                });
                $a->update(['push_count' => $count]);
                $sent++;
            });

        return $sent;
    }
}
