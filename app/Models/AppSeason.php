<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A seasonal look for the apps (Phase 44).
 *
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property list<string>|null $towns
 */
class AppSeason extends Model
{
    use HasUuids;

    /** Pictures built into the apps: look => [label, banner color, banner text, accent in light mode, accent in dark mode]. */
    public const LOOKS = [
        'NEW_YEAR' => ['New Year: fireworks', '#1E1B4B', '#FDE68A', '#92400E', '#FCD34D'],
        'VALENTINES' => ['Valentine’s: hearts', '#FFE4E6', '#881337', '#BE123C', '#FDA4AF'],
        'HOLY_WEEK' => ['Holy Week: plain, no pictures', '#E7E5E4', '#44403C', '#57534E', '#D6D3D1'],
        'SUMMER' => ['Summer: sun', '#FEF08A', '#713F12', '#A16207', '#FDE047'],
        'INDEPENDENCE' => ['Independence Day: blue, red and yellow', '#1E3A8A', '#FFFFFF', '#1D4ED8', '#93C5FD'],
        'RAINY' => ['Rainy season: rain and umbrella', '#DBEAFE', '#1E3A5F', '#0369A1', '#7DD3FC'],
        'UNDAS' => ['Undas: candles', '#292524', '#FDE8C8', '#9A3412', '#FDBA74'],
        'CHRISTMAS' => ['Christmas: parol', '#14532D', '#FFFFFF', '#B91C1C', '#FCA5A5'],
        'FIESTA' => ['Town fiesta: banderitas', '#FCE7F3', '#831843', '#A21CAF', '#F0ABFC'],
    ];

    /** The apps' plain background in light and dark mode (roles.js: surface). */
    public const LIGHT_SURFACE = '#FFFFFF';

    public const DARK_SURFACE = '#101B2D';

    /** The least contrast for text that is easy to read (WCAG AA). */
    public const MIN_CONTRAST = 4.5;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'repeats_yearly' => 'boolean', 'is_active' => 'boolean', 'towns' => 'array'];
    }

    /** How many days it runs, both ends counted. */
    public function days(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    /**
     * Its dates that touch $from to $to (Y-m-d), as [first day, last day].
     *
     * @return list<array{string, string}>
     */
    public function datesBetween(string $from, string $to): array
    {
        $dates = [];
        $year = (int) substr($from, 0, 4);
        // A year back too: New Year starts in December of the year before.
        $shifts = $this->repeats_yearly ? range($year - 1 - $this->starts_on->year, $year + 1 - $this->starts_on->year) : [0];
        foreach ($shifts as $shift) {
            $start = $this->starts_on->copy()->addYearsNoOverflow($shift)->toDateString();
            $end = $this->ends_on->copy()->addYearsNoOverflow($shift)->toDateString();
            if ($end >= $from && $start <= $to) {
                $dates[] = [$start, $end];
            }
        }

        return $dates;
    }

    public function runsIn(?string $town): bool
    {
        return ! $this->towns || ($town !== null && in_array(mb_strtolower(trim($town)), array_map(mb_strtolower(...), $this->towns), true));
    }

    /** Contrast between two #RRGGBB colors, 1 (the same) to 21 (black on white). */
    public static function contrast(string $a, string $b): float
    {
        $light = function (string $hex): float {
            $part = function (int $at) use ($hex): float {
                $c = hexdec(substr($hex, $at, 2)) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            };

            return 0.2126 * $part(1) + 0.7152 * $part(3) + 0.0722 * $part(5);
        };
        [$x, $y] = [$light($a), $light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
