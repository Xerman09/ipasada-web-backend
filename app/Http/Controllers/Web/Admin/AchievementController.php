<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use App\Models\Town;
use App\Models\UserAchievement;
use App\Services\AchievementService;
use App\Services\ActivityLoggerService;
use App\Services\RewardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Phase 42, portal → Badges: the badges, who earned them and what they cost. */
class AchievementController extends Controller
{
    public function index(Request $request): View
    {
        $given = DB::table('user_achievements')->whereNotNull('earned_at')->groupBy('achievement_id')
            ->selectRaw('achievement_id, COUNT(*) AS people, SUM(from_past_rides) AS past')
            ->selectRaw("SUM(CASE WHEN reward_status = 'PAID' THEN reward_amount ELSE 0 END) AS paid, SUM(reward_status = 'PENDING') AS waiting")
            ->get()->keyBy('achievement_id');
        $total = fn (string $type) => (int) UserAchievement::where('reward_status', 'PAID')->where('reward_type', $type)->sum('reward_amount');
        $perBlock = RewardService::setting('REWARD_POINTS_PER_BLOCK');
        $blockPesos = RewardService::setting('REWARD_BLOCK_PESOS');

        return view('admin.achievements.index', [
            'badges' => Achievement::orderByDesc('is_active')->orderBy('sort_order')->orderBy('created_at')->get()->groupBy('audience'),
            'given' => $given,
            'editing' => $request->query('edit') ? Achievement::find($request->query('edit')) : null,
            'towns' => Town::names(),
            'enabled' => AchievementService::enabled(),
            'pointsWorth' => fn (int $points) => $perBlock > 0 ? round($points / $perBlock * $blockPesos, 2) : 0.0,
            'totals' => ['wallet' => $total('WALLET'), 'vouchers' => $total('VOUCHER'), 'points' => $total('POINTS')],
        ]);
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        // Earlier rides count toward it, but someone already there gets no reward.
        $badge = Achievement::create($this->validated($request) + ['rewards_from' => now(), 'created_by' => $request->user()->id]);
        $logger->log('achievement_created', $badge, null, $badge->only(['name', 'criterion', 'target', 'reward_type', 'reward_amount']));

        return redirect()->route('admin.achievements.index')->with('status', "“{$badge->name}” was added.");
    }

    public function update(Request $request, string $achievementId, ActivityLoggerService $logger): RedirectResponse
    {
        $badge = Achievement::findOrFail($achievementId);
        $fields = ['name', 'criterion', 'target', 'min_rating', 'reward_type', 'reward_amount', 'town'];
        $old = $badge->only($fields);
        $badge->fill($this->validated($request, $badge));
        if ($badge->isDirty(['criterion', 'target', 'min_rating'])) {
            $badge->rewards_from = now();
            // Checked again against the new goal; people who already have the badge keep it.
            UserAchievement::where('achievement_id', $badge->id)->whereNull('earned_at')->delete();
        }
        $badge->save();
        $logger->log('achievement_updated', $badge, $old, $badge->only($fields));

        return redirect()->route('admin.achievements.index')->with('status', "“{$badge->name}” was saved.");
    }

    public function toggle(string $achievementId, ActivityLoggerService $logger): RedirectResponse
    {
        $badge = Achievement::findOrFail($achievementId);
        $badge->update(['is_active' => ! $badge->is_active]);
        $logger->log($badge->is_active ? 'achievement_resumed' : 'achievement_stopped', $badge);

        return back()->with('status', "“{$badge->name}” is ".($badge->is_active ? 'on again.' : 'off. People who earned it keep it.'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Achievement $badge = null): array
    {
        // Who a badge is for stays as it was made: people may already have it.
        $audience = $badge->audience ?? $request->input('audience');
        $for = fn (array $options) => array_keys(array_filter($options, fn ($o) => in_array($audience, $o[1], true)));
        $data = $request->validate([
            'audience' => $badge ? ['exclude'] : ['required', Rule::in(['PASSENGER', 'DRIVER'])],
            'name' => ['required', 'string', 'max:60'],
            'icon' => ['required', Rule::in(array_keys(Achievement::ICONS))],
            'criterion' => ['required', Rule::in($for(Achievement::CRITERIA))],
            'target' => ['required', 'integer', 'between:1,100000'],
            'min_rating' => ['required_if:criterion,RATING', 'nullable', 'numeric', 'between:1,5'],
            'reward_type' => ['required', Rule::in($for(Achievement::REWARDS))],
            'reward_amount' => ['nullable', 'integer', 'min:0'],
            'town' => ['nullable', 'string', Rule::exists('towns', 'name')],
        ], [
            'criterion.in' => 'This goal is not for '.($audience === 'DRIVER' ? 'drivers' : 'passengers').'.',
            'reward_type.in' => $audience === 'DRIVER' ? 'Drivers get wallet credit or the badge only.' : 'Passengers get points, a voucher or the badge only.',
            'min_rating.required_if' => 'Set the least average rating, for example 4.8.',
        ]);
        $most = ['WEEKS_IN_A_ROW' => 104, 'RATING' => 500, 'CLEAN_MONTHS' => 60][$data['criterion']] ?? 100000;
        if ($data['target'] > $most) {
            throw ValidationException::withMessages(['target' => "The most for this goal is {$most}."]);
        }
        $limit = Achievement::REWARDS[$data['reward_type']][2];
        $data['reward_amount'] = $limit === 0 ? 0 : (int) ($data['reward_amount'] ?? 0);
        if ($limit > 0 && ($data['reward_amount'] < 1 || $data['reward_amount'] > $limit)) {
            throw ValidationException::withMessages(['reward_amount' => "Set a reward from 1 to {$limit}."]);
        }
        $data['min_rating'] = $data['criterion'] === 'RATING' ? $data['min_rating'] : null;

        return $data + ['town' => null];
    }
}
