<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\RatingFeedback;
use App\Models\Toda;
use App\Models\User;
use App\Support\TownScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Ratings and feedback passengers leave after a ride. Admins see every TODA (and can filter);
 * a TODA president sees only rides of their own TODA, without passenger names. Drivers with a
 * low average or a 1-star rating are flagged so they can be talked to.
 */
class RatingsController extends Controller
{
    /** A driver needs attention below this average (with at least MIN_FOR_FLAG ratings) or after any 1-star. */
    public const FLAG_BELOW = 3.5;

    public const MIN_FOR_FLAG = 3;

    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $f = $this->filters($request, $isAdmin ? null : $user->toda_id);

        $base = $this->query($f);

        $summary = (clone $base)->toBase()->select(DB::raw(
            'COUNT(*) AS total, AVG(ratings_feedback.rating) AS average, SUM(ratings_feedback.rating <= 2) AS low, SUM(ratings_feedback.feedback_text IS NOT NULL AND ratings_feedback.feedback_text <> \'\') AS comments'
        ))->first();

        $drivers = (clone $base)->toBase()
            ->select(DB::raw('ratings_feedback.driver_id, COUNT(*) AS total, AVG(ratings_feedback.rating) AS average, SUM(ratings_feedback.rating <= 2) AS low, MIN(ratings_feedback.rating) AS worst'))
            ->groupBy('ratings_feedback.driver_id')
            ->orderBy('average')->orderByDesc('total')
            ->limit(50)->get();
        $names = User::whereIn('id', $drivers->pluck('driver_id'))->pluck('full_name', 'id');
        $bodies = DriverTodaMembership::whereIn('driver_id', $drivers->pluck('driver_id'))->where('is_active', true)
            ->with('toda:id,code')->get()->keyBy('driver_id');

        $feedback = (clone $base)
            ->with(['driver:id,full_name', 'passenger:id,full_name', 'booking:id,trip_id,created_at,dropoff_address', 'booking.trip:id,toda_id', 'booking.trip.toda:id,code'])
            ->latest('ratings_feedback.created_at')
            ->paginate(25)->withQueryString();

        return view('ratings.index', [
            'isAdmin' => $isAdmin,
            'filters' => $f,
            'summary' => $summary,
            'drivers' => $drivers,
            'names' => $names,
            'profiles' => DriverProfile::whereIn('user_id', $drivers->pluck('driver_id'))->pluck('id', 'user_id'),
            'bodies' => $bodies,
            'feedback' => $feedback,
            'todas' => $isAdmin ? TownScope::whereTown(Toda::query(), $user)->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'route' => $isAdmin ? 'admin.ratings.index' : 'toda.ratings.index',
        ]);
    }

    /** @return array{from: string, to: string, toda: ?string, stars: ?string, q: string} */
    private function filters(Request $request, ?string $presidentToda): array
    {
        $date = function (?string $value, CarbonImmutable $default): CarbonImmutable {
            try {
                return $value ? CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay() : $default;
            } catch (\Throwable) {
                return $default;
            }
        };
        $to = $date($request->query('to'), CarbonImmutable::today());
        $from = $date($request->query('from'), $to->subDays(29));
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            // A president is always held to their own TODA, whatever the URL says.
            'toda' => $presidentToda ?? TownScope::pickToda($request->user(), $request->query('toda')),
            // An admin with towns assigned only counts their towns' TODAs.
            'todas' => $presidentToda ? null : TownScope::todaFilter($request->user()),
            'stars' => in_array($request->query('stars'), ['1', '2', '3', '4', '5', 'LOW', 'COMMENTS'], true) ? $request->query('stars') : null,
            'q' => trim((string) $request->query('q')),
        ];
    }

    private function query(array $f): Builder
    {
        return RatingFeedback::query()
            ->select('ratings_feedback.*')
            ->whereBetween('ratings_feedback.created_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->whereHas('booking.trip', fn ($t) => $t->whereIn('toda_id', (array) $toda)))
            ->when($f['stars'] === 'LOW', fn ($q) => $q->where('ratings_feedback.rating', '<=', 2))
            ->when($f['stars'] === 'COMMENTS', fn ($q) => $q->whereNotNull('ratings_feedback.feedback_text')->where('ratings_feedback.feedback_text', '<>', ''))
            ->when(ctype_digit((string) $f['stars']), fn ($q) => $q->where('ratings_feedback.rating', (int) $f['stars']))
            ->when($f['q'] !== '', fn ($q) => $q->whereHas('driver', fn ($d) => $d->where('full_name', 'like', '%'.$f['q'].'%')));
    }
}
