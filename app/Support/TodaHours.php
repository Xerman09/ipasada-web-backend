<?php

namespace App\Support;

use App\Models\SystemConfiguration;
use App\Models\Town;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Phase 37.3: when a TODA is open to answer complaints. TODA deadlines count only open hours
 * (TODA_OPEN_HOUR to TODA_CLOSE_HOUR, Manila time) and skip the dates on the holiday list
 * (SUPPORT_HOLIDAYS in Configuration, plus the town's own list). iPasada's deadlines and safety
 * requests do not use this; they run around the clock.
 */
final class TodaHours
{
    public const DEFAULT_OPEN = 7;

    public const DEFAULT_CLOSE = 20;

    private const TZ = 'Asia/Manila';

    /** Days to look ahead before giving up on finding an open hour (a holiday list covering a whole year). */
    private const MAX_DAYS = 400;

    /** @param  array<int, string>  $holidays  Y-m-d dates */
    public function __construct(public readonly int $open, public readonly int $close, public readonly array $holidays) {}

    public static function forTown(?string $town): self
    {
        $hour = function (string $key, int $default) use ($town): int {
            $value = Town::setting($town, $key) ?? SystemConfiguration::where('key', $key)->value('value');

            return is_numeric($value) ? max(0, min(24, (int) $value)) : $default;
        };
        $holidays = array_merge(
            self::dates(SystemConfiguration::where('key', 'SUPPORT_HOLIDAYS')->value('value')),
            self::dates(Town::setting($town, 'SUPPORT_HOLIDAYS')),
        );

        return new self($hour('TODA_OPEN_HOUR', self::DEFAULT_OPEN), $hour('TODA_CLOSE_HOUR', self::DEFAULT_CLOSE), array_values(array_unique($holidays)));
    }

    /** @return array<int, string> the valid Y-m-d dates in a comma-separated list */
    public static function dates(?string $list): array
    {
        return collect(explode(',', (string) $list))->map(fn ($d) => trim($d))
            ->filter(fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)))
            ->values()->all();
    }

    /** Open hours 0 to 24 with no holidays: the clock never stops. */
    public function alwaysOpen(): bool
    {
        return $this->open === 0 && $this->close >= 24 && $this->holidays === [];
    }

    public function isOpen(CarbonInterface $at): bool
    {
        $local = Carbon::instance($at)->timezone(self::TZ);

        return ! $this->isHoliday($local) && ($this->span() === null || ($local->hour >= $this->open && $local->hour < $this->close));
    }

    /** The moment $hours of open time have passed after $from. */
    public function addOpenHours(CarbonInterface $from, int $hours): Carbon
    {
        $start = Carbon::instance($from);
        if ($this->alwaysOpen()) {
            return $start->copy()->addHours($hours);
        }
        $cursor = $start->copy()->timezone(self::TZ);
        $left = $hours * 60;

        for ($day = 0; $day < self::MAX_DAYS && $left > 0; $day++) {
            if ($this->isHoliday($cursor)) {
                $cursor = $cursor->copy()->addDay()->startOfDay();

                continue;
            }
            [$openAt, $closeAt] = $this->span() === null
                ? [$cursor->copy()->startOfDay(), $cursor->copy()->addDay()->startOfDay()]
                : [$cursor->copy()->setTime($this->open, 0), $cursor->copy()->startOfDay()->addHours($this->close)];
            if ($cursor->lt($openAt)) {
                $cursor = $openAt;
            }
            $available = $cursor->lt($closeAt) ? (int) $cursor->diffInMinutes($closeAt) : 0;
            if ($available >= $left) {
                return $cursor->copy()->addMinutes($left)->timezone($start->getTimezone());
            }
            $left -= $available;
            $cursor = $cursor->copy()->addDay()->startOfDay();
        }

        // Every day closed (a broken setting): fall back to the plain clock rather than never.
        return $start->copy()->addHours($hours);
    }

    /** Open and close hours, or null when the TODA is open all day (or the hours make no sense). */
    private function span(): ?array
    {
        return $this->open < $this->close && ! ($this->open === 0 && $this->close >= 24) ? [$this->open, $this->close] : null;
    }

    private function isHoliday(CarbonInterface $local): bool
    {
        return in_array($local->format('Y-m-d'), $this->holidays, true);
    }
}
