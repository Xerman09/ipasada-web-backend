<?php

namespace App\Services;

use App\Models\AppSeason;
use App\Models\SystemConfiguration;

/** Phase 44: which seasonal look the apps show, and when. */
class SeasonService
{
    public const SWITCH = 'SEASONS_ENABLED';

    /** How far ahead the apps are told, so a season also starts and ends on a phone without signal. */
    public const DAYS_AHEAD = 90;

    public static function enabled(): bool
    {
        return SystemConfiguration::where('key', self::SWITCH)->value('value') !== '0';
    }

    public static function today(): string
    {
        return now()->timezone('Asia/Manila')->toDateString();
    }

    /**
     * Seasons running now or in the next DAYS_AHEAD days, first the one that wins when two overlap:
     * a town fiesta, then the shorter season. The app shows the first one that includes today.
     *
     * @return list<array<string, mixed>>
     */
    public function schedule(?string $town): array
    {
        if (! self::enabled()) {
            return [];
        }
        $from = self::today();
        $to = now()->timezone('Asia/Manila')->addDays(self::DAYS_AHEAD)->toDateString();
        $name = fn (?string $text) => $text === null ? null : str_replace('{town}', trim((string) $town), $text);

        return AppSeason::where('is_active', true)->get()
            ->filter(fn (AppSeason $s) => $s->runsIn($town))
            ->sortBy([fn (AppSeason $a, AppSeason $b) => [$a->look !== 'FIESTA', $a->days(), $a->id] <=> [$b->look !== 'FIESTA', $b->days(), $b->id]])
            ->flatMap(fn (AppSeason $s) => array_map(fn (array $d) => [
                'id' => $s->id, 'look' => $s->look, 'starts_on' => $d[0], 'ends_on' => $d[1],
                'greeting' => $name($s->greeting), 'greeting_fil' => $name($s->greeting_fil),
                'message' => $name($s->message), 'message_fil' => $name($s->message_fil),
                'banner_color' => $s->banner_color, 'text_color' => $s->text_color,
                'accent_light' => $s->accent_light, 'accent_dark' => $s->accent_dark,
            ], $s->datesBetween($from, $to)))
            ->values()->all();
    }
}
