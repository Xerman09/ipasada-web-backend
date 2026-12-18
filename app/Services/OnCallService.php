<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\SupportOnCallShift;
use App\Models\SupportTicket;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Phase 37.5: who is on call for late support requests, from the weekly rota in the portal
 * (Support inbox → On-call rota). The person on call is told directly, by email and in their
 * notifications, each time requests go late and again when they are still late.
 */
class OnCallService
{
    public function __construct(private PushNotificationService $push) {}

    /** Staff who can be put on the rota: super admins, general admins and support agents. */
    public static function staff(): Builder
    {
        return User::query()->whereIn('role', [UserRole::SUPER_ADMIN->value, UserRole::ADMIN->value])
            ->where('is_active', true)->where(fn ($q) => $q->whereNull('staff_role')->orWhere('staff_role', 'SUPPORT'))
            ->orderBy('full_name');
    }

    /** The person on call at a moment (now by default), or null when the rota has a gap. */
    public function current(?CarbonInterface $at = null): ?User
    {
        $local = ($at ?? now())->copy()->timezone('Asia/Manila');

        return User::query()->select('users.*')->join('support_on_call_shifts as s', 's.user_id', '=', 'users.id')
            ->where('s.weekday', $local->dayOfWeekIso)->where('s.start_hour', '<=', $local->hour)->where('s.end_hour', '>', $local->hour)
            ->whereIn('users.role', [UserRole::SUPER_ADMIN->value, UserRole::ADMIN->value])->where('users.is_active', true)
            ->orderBy('s.start_hour')->first();
    }

    /** Hours in the week (out of 168) with no one on call. */
    public function gapHours(): int
    {
        $covered = [];
        foreach (SupportOnCallShift::whereHas('user', fn ($q) => $q->where('is_active', true))->get() as $s) {
            for ($h = $s->start_hour; $h < $s->end_hour; $h++) {
                $covered[$s->weekday * 24 + $h] = true;
            }
        }

        return 168 - count($covered);
    }

    /**
     * Tells the person on call about requests that just went late, and those still late.
     *
     * @param  Collection<int, SupportTicket>  $late
     * @param  Collection<int, SupportTicket>  $stillLate
     */
    public function tell(?User $onCall, Collection $late, Collection $stillLate): bool
    {
        if (! $onCall || ($late->isEmpty() && $stillLate->isEmpty())) {
            return false;
        }
        $lines = $late->map(fn (SupportTicket $t) => '- Late: '.$this->line($t))
            ->merge($stillLate->map(fn (SupportTicket $t) => '- Still late (second alert): '.$this->line($t)));
        $title = $stillLate->isNotEmpty() ? 'Support requests still late' : 'Support requests are late';
        $body = $lines->count().' support '.($lines->count() === 1 ? 'request needs' : 'requests need')." you, as you are on call:\n\n".$lines->implode("\n")
            ."\n\nAnswer them or pass them on: ".route('admin.support.index', ['status' => 'LATE']);

        rescue(fn () => $this->push->send($onCall, $title, $lines->count().' late support '.($lines->count() === 1 ? 'request' : 'requests').'. Open the Support inbox and filter Late.', ['type' => 'SUPPORT_ON_CALL']), report: false);
        if ($onCall->email) {
            rescue(fn () => Mail::raw($body, fn ($m) => $m->to($onCall->email)->subject('[iPasada] '.$title)), report: false);
        }

        return true;
    }

    private function line(SupportTicket $t): string
    {
        return str_replace('_', ' ', strtolower($t->category)).', due '.$this->when($t->due_at)
            .' ('.route('admin.support.show', $t).')';
    }

    private function when($at): string
    {
        return $at ? $at->copy()->timezone('Asia/Manila')->format('M j, g:i A') : 'no deadline';
    }
}
