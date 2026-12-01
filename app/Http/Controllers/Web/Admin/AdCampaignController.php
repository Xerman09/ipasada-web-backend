<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Models\Advertiser;
use App\Models\SystemActivityLog;
use App\Models\Toda;
use App\Services\AdAnalyticsService;
use App\Services\AdCampaignService;
use Closure;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Ad campaigns in the portal: write, send for approval, review, pause and end. */
class AdCampaignController extends Controller
{
    public const TABS = [
        'PENDING' => 'Waiting for approval',
        'LIVE' => 'Live',
        'SCHEDULED' => 'Starts later',
        'PAUSED' => 'Paused',
        'DRAFT' => 'Drafts',
        'REJECTED' => 'Rejected',
        'ENDED' => 'Ended',
    ];

    public function __construct(private AdCampaignService $ads) {}

    public function index(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? $request->query('tab') : 'LIVE';
        $advertiser = $request->query('advertiser');

        $campaigns = AdCampaign::with(['advertiser:id,business_name,is_active', 'submitter:id,full_name'])
            ->inState($tab)->when($advertiser, fn ($q) => $q->where('advertiser_id', $advertiser))
            ->orderByDesc($tab === 'PENDING' ? 'submitted_at' : 'updated_at')->paginate(20)->withQueryString();

        $counts = collect(array_keys(self::TABS))->mapWithKeys(fn ($s) => [$s => AdCampaign::inState($s)->count()]);

        return view('admin.ads.index', [
            'campaigns' => $campaigns, 'tab' => $tab, 'counts' => $counts,
            'advertisers' => Advertiser::orderBy('business_name')->get(['id', 'business_name']),
            'advertiser' => $advertiser,
            'mine' => AdCampaign::where('status', 'PENDING')->where('submitted_by', '!=', $request->user()->id)->count(),
        ]);
    }

    public function create(Request $request): View
    {
        $campaign = new AdCampaign([
            'advertiser_id' => $request->query('advertiser'), 'cta_type' => 'LINK', 'placements' => ['RIDE_HOME'],
            'starts_on' => today(), 'ends_on' => today()->addDays(30), 'daily_cap' => 3, 'priority' => 2,
        ]);

        return $this->form($campaign);
    }

    public function store(Request $request): RedirectResponse
    {
        [$campaign] = $this->ads->save(null, $this->validated($request), $request->file('image'), $request->user());

        return redirect()->route('admin.ads.show', $campaign)
            ->with('status', 'Saved as a draft. Send it for approval when it is ready.');
    }

    public function show(Request $request, AdCampaign $campaign): View
    {
        $campaign->load(['advertiser', 'submitter:id,full_name', 'reviewer:id,full_name', 'creator:id,full_name']);

        return view('admin.ads.show', [
            'campaign' => $campaign,
            'me' => $request->user()->id,
            'stats' => app(AdAnalyticsService::class)->campaign($campaign),
            'lastRollup' => AdAnalyticsService::lastRollup(),
            'history' => SystemActivityLog::with('user:id,full_name')
                ->where('model_type', $campaign->getMorphClass())->where('model_id', $campaign->id)
                ->latest()->limit(30)->get(),
        ]);
    }

    public function edit(AdCampaign $campaign): View|RedirectResponse
    {
        if (! $campaign->isEditable()) {
            return redirect()->route('admin.ads.show', $campaign)->withErrors(['ad' => 'An ended campaign cannot be changed.']);
        }

        return $this->form($campaign);
    }

    public function update(Request $request, AdCampaign $campaign): RedirectResponse
    {
        try {
            [, $sentBack] = $this->ads->save($campaign, $this->validated($request), $request->file('image'), $request->user());
        } catch (DomainException $e) {
            return back()->withErrors(['ad' => $e->getMessage()]);
        }

        return redirect()->route('admin.ads.show', $campaign)->with('status', $sentBack
            ? 'Saved. Because it changed, it is a draft again and needs approval before it shows.'
            : 'Saved.');
    }

    public function submit(Request $request, AdCampaign $campaign): RedirectResponse
    {
        $request->validate(['policy_confirmed' => ['accepted']], ['policy_confirmed.accepted' => 'Confirm that the ad follows the ad policy.']);

        return $this->act(fn () => $this->ads->submit($campaign, $request->user()), 'Sent for approval. Another admin has to approve it.');
    }

    public function withdraw(Request $request, AdCampaign $campaign): RedirectResponse
    {
        return $this->act(fn () => $this->ads->withdraw($campaign, $request->user()), 'Taken back. It is a draft again.');
    }

    public function approve(Request $request, AdCampaign $campaign): RedirectResponse
    {
        $data = $request->validate([
            'policy_checked' => ['accepted'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['policy_checked.accepted' => 'Confirm that you checked the ad against the ad policy.']);

        return $this->act(fn () => $this->ads->approve($campaign, $request->user(), $data['note'] ?? null), 'Approved. It shows in the app from its start date.');
    }

    public function reject(Request $request, AdCampaign $campaign): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [], ['reason' => 'reason']);

        return $this->act(fn () => $this->ads->reject($campaign, $request->user(), trim($data['reason'])), 'Rejected. The reason is shown on the campaign.');
    }

    public function pause(Request $request, AdCampaign $campaign): RedirectResponse
    {
        return $this->act(fn () => $this->ads->pause($campaign, $request->user()), 'Paused. It stops showing within a few minutes.');
    }

    public function resume(Request $request, AdCampaign $campaign): RedirectResponse
    {
        return $this->act(fn () => $this->ads->resume($campaign, $request->user()), 'Resumed.');
    }

    public function end(Request $request, AdCampaign $campaign): RedirectResponse
    {
        return $this->act(fn () => $this->ads->end($campaign, $request->user()), 'Ended. It no longer shows in the app.');
    }

    public function destroy(Request $request, AdCampaign $campaign): RedirectResponse
    {
        try {
            $this->ads->delete($campaign, $request->user());
        } catch (DomainException $e) {
            return back()->withErrors(['ad' => $e->getMessage()]);
        }

        return redirect()->route('admin.ads.index', ['tab' => 'DRAFT'])->with('status', 'Deleted.');
    }

    /** The ad's image, for the portal and the passenger app. Public: ads are public content. */
    public function image(AdCampaign $campaign): Response
    {
        abort_unless($campaign->image_path && Storage::disk(AdCampaignService::DISK)->exists($campaign->image_path), 404);

        return Storage::disk(AdCampaignService::DISK)->response($campaign->image_path, null, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function form(AdCampaign $campaign): View
    {
        return view('admin.ads.form', [
            'campaign' => $campaign,
            'advertisers' => Advertiser::where('is_active', true)->orWhere('id', $campaign->advertiser_id)->orderBy('business_name')->get(['id', 'business_name']),
            'todas' => Toda::orderBy('code')->get(['id', 'code', 'name']),
            'towns' => $this->towns(),
        ]);
    }

    private function towns(): array
    {
        return Toda::query()->distinct()->orderBy('lgu_municipality')->pluck('lgu_municipality')->filter()->values()->all();
    }

    private function validated(Request $request): array
    {
        $type = $request->input('cta_type');

        $data = $request->validate([
            'advertiser_id' => ['required', 'uuid', Rule::exists('advertisers', 'id')->where('is_delete', false)],
            'name' => ['required', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:60'],
            'body' => ['nullable', 'string', 'max:140'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:1024', 'dimensions:min_width=600,min_height=300,max_width=3000,max_height=3000'],
            'cta_type' => ['required', Rule::in(array_keys(AdCampaign::CTA_TYPES))],
            'cta_value' => array_values(array_filter([
                $type === 'NONE' ? 'nullable' : 'required', 'string', 'max:500',
                $type === 'LINK' ? 'url:https' : null,
                $type === 'LINK' ? $this->noShortLinks() : null,
                $type === 'CALL' ? 'regex:/^(\+63|0)[\d\s-]{9,13}$/' : null,
            ])),
            'placements' => ['required', 'array', 'min:1'],
            'placements.*' => [Rule::in(array_keys(AdCampaign::PLACEMENTS))],
            'toda_ids' => ['nullable', 'array'],
            'toda_ids.*' => ['uuid', Rule::exists('todas', 'id')],
            'towns' => ['nullable', 'array'],
            'towns.*' => [Rule::in($this->towns())],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'after_or_equal:today'],
            'daily_start_time' => ['nullable', 'date_format:H:i', 'required_with:daily_end_time'],
            'daily_end_time' => ['nullable', 'date_format:H:i', 'required_with:daily_start_time', 'after:daily_start_time'],
            'daily_cap' => ['required', 'integer', 'min:1', 'max:20'],
            'priority' => ['required', Rule::in(array_keys(AdCampaign::PRIORITIES))],
        ], [
            'cta_value.required' => $type === 'CALL' ? 'Enter the number to call.' : 'Enter the website link.',
            'cta_value.url' => 'Use a full https:// link.',
            'cta_value.regex' => 'Use a Philippine number, for example 0917 123 4567.',
            'placements.required' => 'Choose at least one spot in the app.',
            'ends_on.after_or_equal' => 'The end date must be on or after the start date and not in the past.',
            'daily_end_time.after' => 'The end time must be after the start time.',
            'image.dimensions' => 'The image must be at least 600 × 300 pixels (1200 × 600 works best).',
            'image.max' => 'The image must be 1 MB or smaller.',
        ], ['cta_value' => 'button target', 'advertiser_id' => 'advertiser', 'daily_cap' => 'cap per passenger']);

        $data['priority'] = (int) $data['priority'];

        return $data;
    }

    /** Link shorteners hide where a link goes, so reviewers cannot check it. */
    private function noShortLinks(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));
            if (in_array(preg_replace('/^www\./', '', $host), ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'is.gd', 'ow.ly', 'cutt.ly', 'rb.gy', 'shorturl.at'], true)) {
                $fail('Use the full link, not a link shortener, so reviewers can see where it goes.');
            }
        };
    }

    private function act(Closure $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (DomainException $e) {
            return back()->withErrors(['ad' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }
}
