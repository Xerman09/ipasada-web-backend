<?php

namespace App\Models;

use App\Support\Text;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A badge a passenger or driver can earn, and its reward (Phase 42). */
class Achievement extends Model
{
    use HasUuids;

    /** What can be counted: criterion => [label in the portal, who it is for]. */
    public const CRITERIA = [
        'RIDES' => ['Completed rides (drivers: passengers dropped off)', ['PASSENGER', 'DRIVER']],
        'ERRANDS' => ['Completed Pabili or Padala', ['PASSENGER', 'DRIVER']],
        'WEEKS_IN_A_ROW' => ['Weeks in a row with a ride', ['PASSENGER']],
        'FRIENDS' => ['Invited friends who finished a first ride', ['PASSENGER']],
        'RATING' => ['Average over the latest ratings (goal: how many ratings)', ['DRIVER']],
        'CLEAN_MONTHS' => ['Months driving with no warning or suspension', ['DRIVER']],
    ];

    /** Who can get which reward: reward => [label, who, most that can be set]. */
    public const REWARDS = [
        'NONE' => ['Badge only', ['PASSENGER', 'DRIVER'], 0],
        'POINTS' => ['Points', ['PASSENGER'], 1000],
        'VOUCHER' => ['Voucher (₱)', ['PASSENGER'], 200],
        'WALLET' => ['Wallet credit (₱)', ['DRIVER'], 1000],
    ];

    /** Icon key => portal icon. The apps have their own picture for each key. */
    public const ICONS = [
        'star' => 'ph-star', 'flag' => 'ph-flag', 'heart' => 'ph-heart', 'medal' => 'ph-medal', 'calendar' => 'ph-calendar-check',
        'bag' => 'ph-bag', 'people' => 'ph-users-three', 'road' => 'ph-path', 'trophy' => 'ph-trophy', 'shield' => 'ph-shield-check',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['target' => 'integer', 'reward_amount' => 'integer', 'min_rating' => 'float', 'is_active' => 'boolean', 'rewards_from' => 'datetime'];
    }

    /** What to do to earn it, in the reader's language. */
    public function describe(User|string|null $who = null): string
    {
        $n = ['n' => number_format($this->target)];
        $driver = $this->audience === 'DRIVER';

        return match ($this->criterion) {
            'RIDES' => $driver
                ? Text::for($who, 'Drop off {n} passengers.', $n)
                : ($this->target === 1 ? Text::for($who, 'Finish your first ride.') : Text::for($who, 'Finish {n} rides.', $n)),
            'ERRANDS' => $driver
                ? Text::for($who, 'Finish {n} Pabili or Padala errands.', $n)
                : Text::for($who, 'Get {n} Pabili or Padala delivered.', $n),
            'WEEKS_IN_A_ROW' => Text::for($who, 'Take a ride {n} weeks in a row.', $n),
            'FRIENDS' => Text::for($who, 'Invite {n} friends who finish their first ride.', $n),
            'RATING' => Text::for($who, 'Keep an average of {rating} stars or more over your last {n} ratings.', $n + ['rating' => rtrim(rtrim(number_format((float) $this->min_rating, 2), '0'), '.')]),
            default => Text::for($who, 'Drive for {n} months with no warning or suspension.', $n),
        };
    }

    /** The reward in the reader's language, or null for a badge only. */
    public static function rewardText(string $type, int $amount, User|string|null $who = null): ?string
    {
        $n = ['n' => number_format($amount)];

        return match ($type) {
            'POINTS' => Text::for($who, '{n} points', $n),
            'VOUCHER' => Text::for($who, '₱{n} voucher', $n),
            'WALLET' => Text::for($who, '₱{n} wallet credit', $n),
            default => null,
        };
    }
}
