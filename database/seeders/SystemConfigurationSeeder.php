<?php

namespace Database\Seeders;

use App\Models\SystemConfiguration;
use Illuminate\Database\Seeder;

class SystemConfigurationSeeder extends Seeder
{
    public function run(): void
    {
        $configs = [
            'STANDARD_PASSENGER_CAPACITY' => ['3', 'Maximum passengers per tricycle (weRide pooling cap).'],
            'DEFAULT_COMMISSION_RATE' => ['0.10', 'Platform commission deducted from driver wallet per trip.'],
            'MOCK_GPS_THRESHOLD_METERS' => ['50', 'GPS accuracy threshold before a location fix is rejected.'],
            'GEONAME_RADIUS_DEFAULT_METERS' => ['50', 'Default terminal geofence radius in meters.'],
            'RETENTION_GPS_TRACK_DAYS' => ['180', 'Days to keep trip GPS points (0 keeps forever).'],
            'RETENTION_HELP_REQUEST_DAYS' => ['730', 'Days to keep resolved help requests and closed lost items (0 keeps forever).'],
            'RETENTION_AUDIT_LOG_DAYS' => ['1825', 'Days to keep audit-log entries (0 keeps forever).'],
            'RETENTION_AD_EVENT_DAYS' => ['90', 'Days to keep each passenger’s ad views, taps and hides; daily totals stay (0 keeps forever).'],
            'RETENTION_NOTIFICATION_DAYS' => ['90', 'Days to keep notifications inbox entries; the apps show 30 (0 keeps forever).'],
            'RETENTION_TRIP_CHAT_DAYS' => ['30', 'Days to keep ride chat messages between passengers and drivers (0 keeps forever).'],
            'RETENTION_BOOKING_CONTACT_DAYS' => ['30', 'Days to keep the name and phone number of riders booked by a dispatcher, the hotline or text (0 keeps forever).'],
            'REWARD_POINTS_PER_RIDE' => ['10', 'Points a passenger earns for each completed ride booked in the app (0 turns points off).'],
            'REWARD_POINTS_PER_BLOCK' => ['100', 'Points needed for one block of fare discount.'],
            'REWARD_BLOCK_PESOS' => ['10', 'Pesos off the fare for each block of points. iPasada pays it to the driver.'],
            'REFERRAL_REWARD_PESOS' => ['10', 'Pesos off one ride for both the passenger who invited and the friend, after the friend’s first ride (0 turns rewards off).'],
            'REFERRAL_MONTHLY_CAP' => ['10', 'Most referral rewards one passenger can earn for inviting friends in a month.'],
            'REWARD_POINTS_EXPIRY_MONTHS' => ['12', 'Months after they are earned before unused reward points expire, oldest first. Passengers get a reminder 30 days before. 0 means points never expire.'],
            // Phase 42
            'ACHIEVEMENTS_ENABLED' => ['0', 'Badges for passengers and drivers: 1 is on, 0 is off. Check the list on the Badges page before turning it on.'],
            'ACHIEVEMENTS_LAUNCHED_ON' => ['', 'Badges reached before this time (Philippine time) are given without a reward. Filled in the first time badges are turned on.'],
            // Phase 44
            'SEASONS_ENABLED' => ['1', 'Seasonal looks in the apps: 1 is on, 0 turns all of them off. Single seasons are on the Seasonal looks page.'],
            // Phase 47
            'GAME_ENABLED' => ['0', 'Pasada Dash, the small game in the passenger app: 1 shows it in Account and while waiting for a driver, 0 hides it. It gives no points or prizes.'],
            // Phase 45
            'PITAKA_ENABLED' => ['0', 'Pitaka, the passenger wallet: 1 shows it in the app and lets passengers pay rides with it, 0 hides it. Its balance can never be cashed out.'],
            'PITAKA_TOPUP_ENABLED' => ['0', 'Topping up Pitaka by GCash or Maya: 1 is on, 0 is off. Keep it off until a lawyer confirms that a wallet with no cash-out needs no BSP license.'],
            'PITAKA_TOPUP_AMOUNTS' => ['50, 100, 200, 500', 'The amounts a passenger can top up Pitaka with, in pesos, separated by commas.'],
            'PITAKA_MAX_BALANCE' => ['10000', 'The most one passenger’s Pitaka can hold, in pesos. Top-ups that would pass it are refused.'],
            'PITAKA_DAILY_TOPUP_LIMIT' => ['5000', 'The most one passenger can top up Pitaka in a day (Philippine time), in pesos.'],
            'DRIVER_PAYOUT_ENABLED' => ['0', 'Weekly driver payouts: 1 makes a list every Monday of the Pitaka, GCash and Maya fares drivers are owed, to pay in cash through their TODA. 0 makes no new list.'],
            // Phase 38.4: 0 means no limit.
            'REWARD_MONTHLY_BUDGET' => ['0', 'Most iPasada pays for passenger discounts (vouchers and points) in a month, in pesos. When reached, new promos, referral gifts and points stop until the 1st. 0 means no limit.'],
            'BONUS_MONTHLY_BUDGET' => ['0', 'Most iPasada pays for driver bonuses it funds in a month, in pesos. When reached, new iPasada bonuses stop until the 1st. 0 means no limit.'],
            'ERRAND_FEE_PABILI' => ['25', 'Pesos added to the fare for a pabili (the driver buys and brings items).'],
            'ERRAND_FEE_PADALA' => ['15', 'Pesos added to the fare for a padala (the driver carries a parcel).'],
            'ERRAND_MAX_BUDGET' => ['1000', 'Most a passenger can ask a driver to spend on pabili items; the driver pays first.'],
            'SUPPORT_DEADLINE_HOURS' => ['48', 'Hours the TODA or iPasada has to resolve a support request or complaint.'],
            'SUPPORT_SAFETY_DEADLINE_HOURS' => ['12', 'Hours to resolve a safety concern.'],
            'SUPPORT_REMINDER_HOURS' => ['6', 'Hours before the deadline when the team handling a request gets a reminder.'],
            'SUPPORT_SECOND_ALERT_HOURS' => ['4', 'Hours after an iPasada request is first flagged late before a second alert goes out if it is still open.'],
            'TODA_OPEN_HOUR' => ['7', 'Hour (0 to 23, Manila time) TODA complaint deadlines start counting each day. Nights and holidays don’t count against the TODA. 0 here and 24 below counts around the clock.'],
            'TODA_CLOSE_HOUR' => ['20', 'Hour (1 to 24) TODA complaint deadlines stop counting each day.'],
            'SUPPORT_HOLIDAYS' => ['2026-12-24, 2026-12-25, 2026-12-30, 2026-12-31, 2027-01-01, 2027-04-09, 2027-05-01, 2027-06-12, 2027-08-21, 2027-11-01, 2027-11-30, 2027-12-08, 2027-12-24, 2027-12-25, 2027-12-30, 2027-12-31', 'Days TODA complaint deadlines pause (dates like 2027-01-01, separated by commas). Add Holy Week, National Heroes Day and other holidays when they are proclaimed. A town can add its own on the Towns page.'],
            'COMPLAINT_REVIEW_COUNT' => ['3', 'Complaints about one driver that open a conduct review for the TODA and admins.'],
            'COMPLAINT_REVIEW_DAYS' => ['30', 'Days counted for the conduct review above.'],
            'DISPATCH_ALERT_NO_DRIVER_PERCENT' => ['25', 'Email an alert when this share (%) of rides in a town found no driver in the last hour. 0 turns it off.'],
            'DISPATCH_ALERT_TIMEOUT_PERCENT' => ['50', 'Email an alert when this share (%) of ride offers in a town timed out in the last hour. 0 turns it off.'],
            'DISPATCH_ALERT_MIN_RIDES' => ['5', 'Rides a town needs in the last hour before the two dispatch alerts above can go out.'],
            'DISPATCH_WHEELCHAIR_WAIT_SECONDS' => ['180', 'A wheelchair ride waits this many seconds for a driver tagged for wheelchairs before it goes to the first driver in line. 0 sends it to the first in line at once.'],
            'DISPATCH_SMS_OFFER_AFTER_SECONDS' => ['60', 'When the driver app has sent no location for this many seconds, ride offers are also sent to the driver by SMS (reply OO or HINDI and the code). 0 turns it off.'],
            'ADS_RATE_PER_1000_VIEWS' => ['50', 'Pesos an advertiser pays per 1,000 views of their ads, unless their own rate is set on the Advertisers page.'],
            'ADS_RATE_PER_TAP' => ['2', 'Pesos an advertiser pays per tap on their ads (taps the fraud guard blocked are free), unless their own rate is set.'],
            'MONEY_APPROVAL_THRESHOLD' => ['500', 'Wallet adjustments and refunds of this many pesos or more need a second admin to approve.'],
        ];

        // Runs on every deploy (deploy.sh): adds missing settings and refreshes descriptions, but
        // never overwrites a value an admin changed in Configuration.
        foreach ($configs as $key => [$value, $description]) {
            SystemConfiguration::firstOrCreate(['key' => $key], ['value' => $value, 'description' => $description])
                ->fill(['description' => $description])->save();
        }
    }
}
