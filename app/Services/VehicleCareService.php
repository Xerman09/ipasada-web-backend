<?php

namespace App\Services;

use App\Models\FuelLog;
use App\Models\User;
use App\Models\VehicleCareItem;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Phase 22, the driver's own maintenance reminders and fuel log. An item is due by date (every N
 * days since it was last done, or a fixed date such as the LTO registration) and/or by distance
 * (every N km, measured with the odometer readings in the fuel log). A push reminder goes out
 * once per due date or distance, three days or 100 km before.
 */
class VehicleCareService
{
    /** Starting reminders for a new driver; they only need to say when each was last done. */
    public const DEFAULTS = [
        'OIL_CHANGE' => ['every_days' => 60, 'every_km' => 1500],
        'BRAKES' => ['every_days' => 180, 'every_km' => null],
        'TIRES' => ['every_days' => 365, 'every_km' => null],
        'REGISTRATION' => ['every_days' => null, 'every_km' => null],
    ];

    public const SOON_DAYS = 7;

    public const SOON_KM = 300;

    public function __construct(private readonly PushNotificationService $push) {}

    /** @return Collection<int, VehicleCareItem> */
    public function itemsFor(User $driver)
    {
        if (! VehicleCareItem::where('driver_id', $driver->id)->exists()) {
            foreach (self::DEFAULTS as $kind => $every) {
                VehicleCareItem::create(['driver_id' => $driver->id, 'kind' => $kind] + $every);
            }
        }

        return VehicleCareItem::where('driver_id', $driver->id)->orderByRaw("FIELD(kind, 'OIL_CHANGE', 'BRAKES', 'TIRES', 'REGISTRATION', 'OTHER')")->orderBy('created_at')->get();
    }

    public function latestKm(string $driverId): ?int
    {
        $km = FuelLog::where('driver_id', $driverId)->max('odometer_km');

        return $km === null ? null : (int) $km;
    }

    /**
     * @return array{due_on: ?string, days_left: ?int, due_km: ?int, km_left: ?int, state: string}
     *                                                                                             state: UNSET (not enough to tell), OK, SOON or OVERDUE
     */
    public function status(VehicleCareItem $item, ?int $latestKm, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $dueOn = $item->due_on ? CarbonImmutable::instance($item->due_on)
            : ($item->last_done_on && $item->every_days ? CarbonImmutable::instance($item->last_done_on)->addDays($item->every_days) : null);
        $dueKm = $item->last_done_km !== null && $item->every_km ? $item->last_done_km + $item->every_km : null;
        $daysLeft = $dueOn ? (int) $today->diffInDays($dueOn, false) : null;
        $kmLeft = $dueKm !== null && $latestKm !== null ? $dueKm - $latestKm : null;

        $state = match (true) {
            $daysLeft === null && $kmLeft === null => 'UNSET',
            ($daysLeft !== null && $daysLeft < 0) || ($kmLeft !== null && $kmLeft < 0) => 'OVERDUE',
            ($daysLeft !== null && $daysLeft <= self::SOON_DAYS) || ($kmLeft !== null && $kmLeft <= self::SOON_KM) => 'SOON',
            default => 'OK',
        };

        return ['due_on' => $dueOn?->toDateString(), 'days_left' => $daysLeft, 'due_km' => $dueKm, 'km_left' => $kmLeft, 'state' => $state];
    }

    /** @return array<string, mixed> */
    public function present(VehicleCareItem $item, ?int $latestKm): array
    {
        return [
            'id' => $item->id, 'kind' => $item->kind, 'label' => $item->label ?: VehicleCareItem::KINDS[$item->kind],
            'every_days' => $item->every_days, 'every_km' => $item->every_km,
            'last_done_on' => $item->last_done_on?->toDateString(), 'last_done_km' => $item->last_done_km,
            'fixed_due_on' => $item->due_on?->toDateString(),
        ] + $this->status($item, $latestKm);
    }

    /** The fuel log summary: this month's spend and litres, and km per litre from odometer readings. */
    public function fuelSummary(string $driverId): array
    {
        $month = FuelLog::where('driver_id', $driverId)->where('filled_on', '>=', now()->startOfMonth()->toDateString());
        $withKm = FuelLog::where('driver_id', $driverId)->whereNotNull('odometer_km')->orderByDesc('filled_on')->orderByDesc('odometer_km')->limit(10)->get()->sortBy('odometer_km')->values();
        $kmPerLiter = null;
        if ($withKm->count() >= 2) {
            $km = $withKm->last()->odometer_km - $withKm->first()->odometer_km;
            $liters = (float) $withKm->slice(1)->sum('liters');   // fuel burned since the first reading
            $kmPerLiter = $km > 0 && $liters > 0 ? round($km / $liters, 1) : null;
        }

        return [
            'month_spent' => round((float) (clone $month)->sum('amount'), 2),
            'month_liters' => round((float) (clone $month)->sum('liters'), 2),
            'km_per_liter' => $kmPerLiter,
            'latest_km' => $this->latestKm($driverId),
        ];
    }

    /** Daily: a push for each item due within three days (or 100 km), once per due date. */
    public function sendReminders(): int
    {
        $sent = 0;
        VehicleCareItem::query()->where(fn ($q) => $q->whereNotNull('due_on')->orWhereNotNull('last_done_on')->orWhereNotNull('last_done_km'))
            ->orderBy('driver_id')->chunkById(200, function ($items) use (&$sent) {
                $km = [];
                foreach ($items as $item) {
                    $km[$item->driver_id] ??= $this->latestKm($item->driver_id);
                    $s = $this->status($item, $km[$item->driver_id]);
                    $byDate = $s['days_left'] !== null && $s['days_left'] <= 3;
                    $byKm = $s['km_left'] !== null && $s['km_left'] <= 100;
                    if (! $byDate && ! $byKm) {
                        continue;
                    }
                    $key = $byDate ? $s['due_on'] : 'km:'.$s['due_km'];
                    if ($item->reminded_for === $key) {
                        continue;
                    }
                    $label = $item->label ?: VehicleCareItem::KINDS[$item->kind];
                    $line = $byDate
                        ? ($s['days_left'] < 0 ? Text::msg('{label} is overdue.') : ($s['days_left'] === 0 ? Text::msg('{label} is due today.') : Text::msg('{label} is due on {date}.')))
                        : ($s['km_left'] < 0 ? Text::msg('{label} is overdue by distance.') : Text::msg('{label} is due in {km} km.'));
                    $vars = ['label' => $label, 'date' => $byDate ? CarbonImmutable::parse($s['due_on'])->format('M j') : '', 'km' => $s['km_left']];
                    $driver = User::find($item->driver_id);
                    if ($driver && rescue(fn () => $this->push->send($driver, Text::for($driver, 'Tricycle care'), Text::for($driver, $line, $vars), ['type' => 'VEHICLE_CARE']), false, false)) {
                        $sent++;
                    }
                    $item->update(['reminded_for' => $key]);
                }
            });

        return $sent;
    }
}
