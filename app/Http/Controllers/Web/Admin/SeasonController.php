<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppSeason;
use App\Models\Town;
use App\Services\ActivityLoggerService;
use App\Services\SeasonService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Phase 44, portal → Seasonal looks. */
class SeasonController extends Controller
{
    private const LOGGED = ['name', 'look', 'starts_on', 'ends_on', 'repeats_yearly', 'towns'];

    public function index(Request $request): View
    {
        $today = SeasonService::today();
        $nextYear = Carbon::parse($today)->addYear()->toDateString();
        $seasons = AppSeason::all()->map(fn (AppSeason $s) => ['season' => $s, 'dates' => $s->datesBetween($today, $nextYear)[0] ?? null])
            ->sortBy(fn (array $row) => $row['dates'][0] ?? '9999')->values();

        return view('admin.seasons.index', [
            'seasons' => $seasons,
            'today' => $today,
            'editing' => $request->query('edit') ? AppSeason::find($request->query('edit')) : null,
            'towns' => Town::names(),
            'enabled' => SeasonService::enabled(),
        ]);
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $season = AppSeason::create($this->validated($request) + ['created_by' => $request->user()->id]);
        $logger->log('season_created', $season, null, $season->only(self::LOGGED));

        return redirect()->route('admin.seasons.index')->with('status', "“{$season->name}” was added.");
    }

    public function update(Request $request, string $seasonId, ActivityLoggerService $logger): RedirectResponse
    {
        $season = AppSeason::findOrFail($seasonId);
        $old = $season->only(self::LOGGED);
        $season->update($this->validated($request));
        $logger->log('season_updated', $season, $old, $season->only(self::LOGGED));

        return redirect()->route('admin.seasons.index')->with('status', "“{$season->name}” was saved.");
    }

    public function toggle(string $seasonId, ActivityLoggerService $logger): RedirectResponse
    {
        $season = AppSeason::findOrFail($seasonId);
        $season->update(['is_active' => ! $season->is_active]);
        $logger->log($season->is_active ? 'season_resumed' : 'season_stopped', $season);

        return back()->with('status', "“{$season->name}” is ".($season->is_active ? 'on.' : 'off.'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $color = ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'look' => ['required', Rule::in(array_keys(AppSeason::LOOKS))],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'repeats_yearly' => ['sometimes', 'boolean'],
            'towns' => ['nullable', 'array', 'required_if:look,FIESTA'],
            'towns.*' => ['string', Rule::exists('towns', 'name')],
            'greeting' => ['required', 'string', 'max:60'],
            'greeting_fil' => ['nullable', 'string', 'max:60'],
            'message' => ['nullable', 'string', 'max:140'],
            'message_fil' => ['nullable', 'string', 'max:140'],
            'banner_color' => $color,
            'text_color' => $color,
            'accent_light' => $color,
            'accent_dark' => $color,
        ], [
            'towns.required_if' => 'Pick the town the fiesta is for.',
            'ends_on.after_or_equal' => 'The last day must be on or after the first day.',
        ]);

        $errors = [];
        if (Carbon::parse($data['starts_on'])->diffInDays(Carbon::parse($data['ends_on'])) > 183) {
            $errors['ends_on'] = 'A season can run for six months at most.';
        }
        if (! ($data['towns'] ?? null) && str_contains(implode(' ', array_filter([$data['greeting'], $data['greeting_fil'] ?? '', $data['message'] ?? '', $data['message_fil'] ?? ''])), '{town}')) {
            $errors['greeting'] = '{town} is replaced with the town’s name, so pick the town this season is for.';
        }
        foreach ([
            'text_color' => [$data['banner_color'], 'the banner color'],
            'accent_light' => [AppSeason::LIGHT_SURFACE, 'white'],
            'accent_dark' => [AppSeason::DARK_SURFACE, 'the dark mode background'],
        ] as $field => [$behind, $where]) {
            if (AppSeason::contrast($data[$field], $behind) < AppSeason::MIN_CONTRAST) {
                $errors[$field] = "This color is too hard to read on {$where}. Pick a ".($field === 'accent_dark' ? 'lighter' : ($field === 'accent_light' ? 'darker' : 'lighter or darker')).' one.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['towns' => ($data['towns'] ?? []) ?: null, 'repeats_yearly' => $request->boolean('repeats_yearly')]
            + $data + ['greeting_fil' => null, 'message' => null, 'message_fil' => null];
    }
}
