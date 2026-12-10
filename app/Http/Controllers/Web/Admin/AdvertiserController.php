<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Advertiser;
use App\Services\AdCampaignService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Businesses that advertise in the passenger app. */
class AdvertiserController extends Controller
{
    public function __construct(private AdCampaignService $ads) {}

    public function index(Request $request): View
    {
        $editing = $request->query('edit') ? Advertiser::find($request->query('edit')) : null;

        return view('admin.ads.advertisers', [
            'advertisers' => Advertiser::withCount([
                'campaigns',
                'campaigns as live_count' => fn ($q) => $q->live(),
            ])->orderByDesc('is_active')->orderBy('business_name')->paginate(25)->withQueryString(),
            'editing' => $editing,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ads->saveAdvertiser(null, $this->validated($request), $request->user());

        return redirect()->route('admin.ads.advertisers.index')->with('status', 'Advertiser added. You can now make an ad campaign for it.');
    }

    public function update(Request $request, Advertiser $advertiser): RedirectResponse
    {
        $data = $this->validated($request) + ['is_active' => $request->boolean('is_active')];
        $this->ads->saveAdvertiser($advertiser, $data, $request->user());

        return redirect()->route('admin.ads.advertisers.index')->with('status', $advertiser->is_active
            ? 'Advertiser saved.'
            : 'Advertiser saved and turned off. Its ads stop showing.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:120'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'regex:/^(\+63|0)[\d\s-]{9,13}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'rate_per_1000_views' => ['nullable', 'numeric', 'between:0,100000'],
            'rate_per_tap' => ['nullable', 'numeric', 'between:0,10000'],
        ], ['phone.regex' => 'Use a Philippine number, for example 0917 123 4567.']);

        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
    }
}
