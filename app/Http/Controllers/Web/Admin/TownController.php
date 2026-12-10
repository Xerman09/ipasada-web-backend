<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\NotifyTownOpenedJob;
use App\Models\Town;
use App\Models\TownWaitlist;
use App\Services\ActivityLoggerService;
use App\Services\TownService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Phase 28: the towns iPasada runs in. Each has a status (open, being set up, paused), contact
 * details and its own commission rate and errand fees. A new town can start from another's setup,
 * and towns can be compared side by side.
 */
class TownController extends Controller
{
    /** The most towns shown side by side. */
    private const COMPARE_MAX = 6;

    public function __construct(private TownService $towns, private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $towns = TownScope::whereTown(Town::query(), $request->user(), 'name')
            ->with('copiedFrom:id,name')->withCount('todas')->orderBy('name')->get();

        return view('admin.towns.index', ['towns' => $towns, 'canAdd' => ! TownScope::limited($request->user())]);
    }

    public function compare(Request $request): View
    {
        $all = TownScope::whereTown(Town::query(), $request->user(), 'name')->orderBy('name')->get();
        $picked = collect($request->query('towns', []))->filter(fn ($id) => is_string($id))->values();
        $chosen = $picked->isEmpty()
            ? $all->sortByDesc(fn (Town $t) => $t->isActive())->take(self::COMPARE_MAX)->sortBy('name')->values()
            : $all->whereIn('id', $picked)->take(self::COMPARE_MAX)->values();

        return view('admin.towns.compare', [
            'all' => $all,
            'chosen' => $chosen,
            'rows' => $this->towns->compare($chosen),
            'max' => self::COMPARE_MAX,
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.towns.form', [
            'town' => new Town(['status' => 'SETUP']),
            'sources' => Town::orderBy('name')->get(['id', 'name']),
            'copyFrom' => $request->query('from'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $from = filled($data['copy_from'] ?? null) ? Town::findOrFail($data['copy_from']) : null;

        [$town, $copied] = $this->towns->create($data['attributes'], $from, (bool) ($data['copy_ads'] ?? false), $request->user());

        $note = $from
            ? " Copied from {$from->name}: settings, {$copied['ordinances']} fare ordinance".($copied['ordinances'] === 1 ? '' : 's').($copied['ads'] ? " and {$copied['ads']} ad".($copied['ads'] === 1 ? '' : 's') : '').'.'
            : '';

        return redirect()->route('admin.towns.index')->with('status', "{$town->name} was added.{$note}");
    }

    public function edit(Town $town): View
    {
        return view('admin.towns.form', ['town' => $town, 'sources' => collect(), 'copyFrom' => null]);
    }

    public function update(Request $request, Town $town): RedirectResponse
    {
        $data = $this->validated($request, $town);
        $attributes = $data['attributes'];
        $old = $town->only(['name', 'province', 'status', 'hotline_phone', 'support_email', 'settings', 'launched_on']);

        $this->towns->rename($town, $attributes['name']);
        unset($attributes['name']);
        if ($attributes['status'] === 'ACTIVE' && ! $town->launched_on && empty($attributes['launched_on'])) {
            $attributes['launched_on'] = today();
        }
        $town->update($attributes);
        $this->logger->log('town_updated', $town, $old, $town->only(array_keys($old)));

        // Phase 35.2: a town that has just opened tells the passengers waiting for it.
        $note = '';
        if ($old['status'] !== 'ACTIVE' && $town->isActive()) {
            $waiting = TownWaitlist::where('town_id', $town->id)->whereNull('notified_at')->count();
            if ($waiting > 0) {
                NotifyTownOpenedJob::dispatch($town);
                $note = " {$waiting} waiting passenger".($waiting === 1 ? ' is' : 's are').' being told it is open.';
            }
        }

        return redirect()->route('admin.towns.index')->with('status', "{$town->name} was saved.{$note}");
    }

    private function validated(Request $request, ?Town $town = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:100', Rule::unique('towns', 'name')->ignore($town?->id)],
            'province' => ['nullable', 'string', 'max:100'],
            'status' => ['required', Rule::in(array_keys(Town::STATUSES))],
            'hotline_phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+() -]+$/'],
            'support_email' => ['nullable', 'email', 'max:150'],
            'launched_on' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:500'],
            'copy_from' => ['nullable', 'uuid', Rule::exists('towns', 'id')->where('is_delete', 0)],
            'copy_ads' => ['nullable', 'boolean'],
        ];
        $names = [];
        foreach (Town::SETTINGS as $key => [$label, $keyRules]) {
            $rules["settings.$key"] = $keyRules;
            $names["settings.$key"] = $label;
        }
        $input = $request->validate($rules, [], $names);

        // A blank setting means "use the system setting"; a town copied from another keeps its
        // settings unless the form sets some.
        $settings = collect($input['settings'] ?? [])->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v) => (string) $v)->all();
        $attributes = [
            'name' => trim($input['name']),
            'province' => $input['province'] ?? null,
            'status' => $input['status'],
            'hotline_phone' => $input['hotline_phone'] ?? null,
            'support_email' => $input['support_email'] ?? null,
            'launched_on' => $input['launched_on'] ?? null,
            'notes' => $input['notes'] ?? null,
        ];
        if ($town || $settings !== [] || empty($input['copy_from'])) {
            $attributes['settings'] = $settings ?: null;
        }

        return ['attributes' => $attributes, 'copy_from' => $input['copy_from'] ?? null, 'copy_ads' => $input['copy_ads'] ?? false];
    }
}
