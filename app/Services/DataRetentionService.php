<?php

namespace App\Services;

use App\Models\SystemConfiguration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How long personal data is kept (RA 10173: no longer than needed). Each setting is a number of
 * days in system configuration; 0 keeps forever. A floor stops a typo from wiping recent data.
 * The cleanup runs nightly and can be previewed on the Privacy page.
 */
class DataRetentionService
{
    /** key => [label, what is removed, default days, minimum days] */
    public const SETTINGS = [
        'RETENTION_GPS_TRACK_DAYS' => ['Trip GPS tracks', 'GPS points recorded during trips. Ride records themselves stay.', 180, 30],
        'RETENTION_HELP_REQUEST_DAYS' => ['Closed help requests', 'Resolved support requests (the message text is blanked) and closed lost-and-found items.', 730, 90],
        'RETENTION_AD_EVENT_DAYS' => ['Ad views and taps', 'Each passenger’s ad views, taps and hides. The daily totals in ad reports stay.', 90, 30],
        'RETENTION_NOTIFICATION_DAYS' => ['Notifications inbox', 'Updates in the apps’ notifications inbox (the apps show the last 30 days).', 90, 30],
        'RETENTION_TRIP_CHAT_DAYS' => ['Ride chat', 'Messages between passengers and drivers during rides.', 30, 7],
        'RETENTION_BOOKING_CONTACT_DAYS' => ['Walk-in and text riders’ contacts', 'The name and phone number kept for riders booked by a dispatcher, the hotline or a text message. The ride record stays.', 30, 7],
        'RETENTION_AUDIT_LOG_DAYS' => ['Audit trail', 'Audit-log entries, including personal details copied into them.', 1825, 365],
    ];

    public static function days(string $key): int
    {
        [, , $default, $minimum] = self::SETTINGS[$key];
        $value = SystemConfiguration::where('key', $key)->value('value');
        $days = is_numeric($value) ? (int) $value : $default;

        return $days === 0 ? 0 : max($minimum, $days);
    }

    /** @return array<string, int> rows each setting would remove now */
    public function preview(): array
    {
        return collect(self::SETTINGS)->map(fn ($s, $key) => array_sum(array_map(fn ($q) => $q->count(), $this->queries($key))))->all();
    }

    /** @return array<string, int> rows removed per setting */
    public function run(): array
    {
        $removed = [];
        foreach (array_keys(self::SETTINGS) as $key) {
            $removed[$key] = 0;
            foreach ($this->queries($key) as $table => $query) {
                // In batches so a first run on a big table does not lock it for long.
                do {
                    $ids = (clone $query)->limit(1000)->pluck('id');
                    if ($ids->isEmpty()) {
                        break;
                    }
                    $removed[$key] += match ($table) {
                        'support_tickets' => DB::table($table)->whereIn('id', $ids)->update(['message' => '[removed after the retention period]', 'reply' => null, 'is_delete' => true, 'deleted_at' => now()]),
                        'bookings' => DB::table($table)->whereIn('id', $ids)->update(['contact_name' => null, 'contact_phone' => null]),
                        default => DB::table($table)->whereIn('id', $ids)->delete(),
                    };
                } while ($ids->count() === 1000);
            }
        }
        if (array_sum($removed)) {
            app(ActivityLoggerService::class)->log('data_retention_cleanup', null, null, $removed);
        }

        return $removed;
    }

    /** @return array<string, Builder> table => rows past the setting */
    private function queries(string $key): array
    {
        $days = self::days($key);
        if ($days === 0) {
            return [];
        }
        $before = Carbon::now()->subDays($days);

        return match ($key) {
            'RETENTION_GPS_TRACK_DAYS' => ['trip_location_tracks' => DB::table('trip_location_tracks')->where('recorded_at', '<', $before)],
            'RETENTION_HELP_REQUEST_DAYS' => [
                'support_tickets' => DB::table('support_tickets')->where('status', 'RESOLVED')->where('is_delete', false)->where('updated_at', '<', $before),
                'lost_items' => DB::table('lost_items')->whereNotNull('closed_at')->where('closed_at', '<', $before),
            ],
            'RETENTION_AD_EVENT_DAYS' => ['ad_events' => DB::table('ad_events')->where('occurred_at', '<', $before)],
            'RETENTION_NOTIFICATION_DAYS' => ['user_notifications' => DB::table('user_notifications')->where('created_at', '<', $before)],
            'RETENTION_TRIP_CHAT_DAYS' => ['trip_messages' => DB::table('trip_messages')->where('created_at', '<', $before)],
            'RETENTION_BOOKING_CONTACT_DAYS' => ['bookings' => DB::table('bookings')->where('created_at', '<', $before)->where(fn ($q) => $q->whereNotNull('contact_name')->orWhereNotNull('contact_phone'))],
            'RETENTION_AUDIT_LOG_DAYS' => ['system_activity_logs' => DB::table('system_activity_logs')->where('created_at', '<', $before)],
        };
    }
}
