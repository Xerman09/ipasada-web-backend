<?php

namespace Database\Seeders;

use App\Models\Achievement;
use Illuminate\Database\Seeder;

/** Phase 42: the starting badges. Runs on every deploy; never overwrites what an admin changed. */
class AchievementSeeder extends Seeder
{
    public function run(): void
    {
        // code => audience, name, icon, criterion, target, least average rating, reward, amount
        $badges = [
            'FIRST_RIDE' => ['PASSENGER', 'First Ride', 'flag', 'RIDES', 1, null, 'POINTS', 20],
            'SUKI' => ['PASSENGER', 'Suki', 'heart', 'RIDES', 10, null, 'POINTS', 50],
            'CERTIFIED_PASAHERO' => ['PASSENGER', 'Certified Pasahero', 'medal', 'RIDES', 50, null, 'VOUCHER', 20],
            'WEEKLY_RIDER' => ['PASSENGER', 'Weekly Rider', 'calendar', 'WEEKS_IN_A_ROW', 4, null, 'POINTS', 50],
            'ERRAND_PRO' => ['PASSENGER', 'Errand Pro', 'bag', 'ERRANDS', 5, null, 'POINTS', 50],
            'FRIEND_BRINGER' => ['PASSENGER', 'Friend Bringer', 'people', 'FRIENDS', 3, null, 'NONE', 0],
            'FIRST_100' => ['DRIVER', 'First 100', 'flag', 'RIDES', 100, null, 'WALLET', 50],
            'ROAD_VETERAN' => ['DRIVER', 'Road Veteran', 'road', 'RIDES', 1000, null, 'WALLET', 200],
            'FIVE_STAR_DRIVER' => ['DRIVER', 'Five-Star Driver', 'star', 'RATING', 50, 4.8, 'WALLET', 100],
            'CLEAN_RECORD' => ['DRIVER', 'Clean Record', 'shield', 'CLEAN_MONTHS', 6, null, 'WALLET', 100],
            'ERRAND_HERO' => ['DRIVER', 'Errand Hero', 'bag', 'ERRANDS', 50, null, 'WALLET', 50],
        ];
        $order = 0;
        foreach ($badges as $code => [$audience, $name, $icon, $criterion, $target, $rating, $reward, $amount]) {
            Achievement::firstOrCreate(['code' => $code], [
                'audience' => $audience, 'name' => $name, 'icon' => $icon, 'criterion' => $criterion, 'target' => $target,
                'min_rating' => $rating, 'reward_type' => $reward, 'reward_amount' => $amount, 'sort_order' => ++$order,
            ]);
        }
    }
}
