<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Api\V1\PassengerAccountController;
use App\Http\Controllers\Controller;
use App\Models\DataBreach;
use App\Models\DataRequest;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\ActivityLoggerService;
use App\Services\DataRetentionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Privacy compliance (RA 10173): people's requests about their data, the data-breach record for
 * the National Privacy Commission, and how long personal data is kept.
 */
class PrivacyController extends Controller
{
    public const TABS = ['requests' => 'Data requests', 'breaches' => 'Breach record', 'retention' => 'Retention'];

    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request, DataRetentionService $retention): View
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'requests';

        return view('admin.privacy.index', [
            'tab' => $tab,
            'openRequests' => DataRequest::with('user:id,full_name,phone_number')->where('status', 'OPEN')->orderBy('due_on')->get(),
            'closedRequests' => $tab === 'requests' ? DataRequest::with('closer:id,full_name')->where('status', '!=', 'OPEN')->latest('closed_at')->limit(20)->get() : collect(),
            'breaches' => $tab === 'breaches' ? DataBreach::with('recorder:id,full_name')->latest('discovered_at')->get() : collect(),
            'breachesOwed' => DataBreach::where('serious_harm_likely', true)->whereNull('npc_notified_at')->count(),
            'retention' => collect(DataRetentionService::SETTINGS)->map(fn ($s, $key) => [
                'label' => $s[0], 'what' => $s[1], 'default' => $s[2], 'minimum' => $s[3], 'days' => DataRetentionService::days($key),
            ]),
            'preview' => $tab === 'retention' ? $retention->preview() : [],
        ]);
    }

    /* ---------- Data requests ---------- */

    public function storeRequest(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(DataRequest::TYPES))],
            'requester_name' => ['required', 'string', 'max:150'],
            'contact' => ['required', 'string', 'max:150'],
            'account_phone' => ['nullable', 'regex:/^\+639\d{9}$/'],
            'channel' => ['required', Rule::in(array_keys(DataRequest::CHANNELS))],
            'received_at' => ['required', 'date', 'before_or_equal:now'],
            'details' => ['required', 'string', 'min:5', 'max:2000'],
        ], ['account_phone.regex' => 'Use the +639XXXXXXXXX format.']);

        $userId = null;
        if (filled($data['account_phone'] ?? null)) {
            $userId = User::where('phone_number', $data['account_phone'])->value('id');
            if (! $userId) {
                return back()->withInput()->withErrors(['account_phone' => 'No account uses that number. Leave it blank if the person has no account.']);
            }
        }
        $received = Carbon::parse($data['received_at']);

        $dr = DataRequest::create([
            ...collect($data)->except('account_phone')->all(),
            'user_id' => $userId, 'received_at' => $received, 'due_on' => $received->copy()->addDays(DataRequest::DUE_DAYS)->toDateString(),
            'recorded_by' => $request->user()->id,
        ]);
        $this->logger->log('data_request_recorded', $dr, null, ['type' => $dr->type]);

        return redirect()->route('admin.privacy.requests.show', $dr)->with('status', 'Request recorded. Answer by '.$dr->due_on->format('M j, Y').'.');
    }

    public function showRequest(DataRequest $dataRequest, AccountErasureService $erasure): View
    {
        $user = $dataRequest->user;

        return view('admin.privacy.request', [
            'dr' => $dataRequest->load(['recorder:id,full_name', 'closer:id,full_name']),
            'account' => $user,
            'erasureBlocker' => $user && ! $user->is_delete ? $erasure->blocker($user) : null,
        ]);
    }

    /** A copy of the person's data for a COPY request (passenger accounts). */
    public function export(DataRequest $dataRequest): StreamedResponse
    {
        $user = $dataRequest->user;
        abort_unless($user && $user->hasRole('PASSENGER') && ! $user->is_delete, 404, 'There is no passenger account to export.');
        $this->logger->log('data_request_export', $dataRequest, null, ['user_id' => $user->id]);

        return response()->streamDownload(
            fn () => print (json_encode(PassengerAccountController::exportData($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'ipasada-data-'.now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json; charset=UTF-8'],
        );
    }

    public function erase(Request $request, DataRequest $dataRequest, AccountErasureService $erasure): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'in:ERASE']], ['confirm.in' => 'Type ERASE to confirm.', 'confirm.required' => 'Type ERASE to confirm.']);
        $user = $dataRequest->user;
        abort_unless($dataRequest->type === 'ERASURE' && $dataRequest->status === 'OPEN' && $user && ! $user->is_delete, 404);
        if ($notHere = $erasure->portalBlocker($user)) {
            return back()->withErrors(['confirm' => $notHere]);
        }

        try {
            $erasure->erase($user);
        } catch (\DomainException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }
        $dataRequest->update(['status' => 'DONE', 'outcome' => 'Account erased from the portal.', 'closed_by' => $request->user()->id, 'closed_at' => now()]);
        $this->logger->log('data_request_erased', $dataRequest);

        return back()->with('status', 'The account was erased and the request closed.');
    }

    public function closeRequest(Request $request, DataRequest $dataRequest): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['DONE', 'DENIED'])],
            'outcome' => ['required', 'string', 'min:5', 'max:2000'],
        ], [], ['outcome' => 'what was done']);
        abort_unless($dataRequest->status === 'OPEN', 409, 'This request is already closed.');

        $dataRequest->update([...$data, 'closed_by' => $request->user()->id, 'closed_at' => now()]);
        $this->logger->log('data_request_closed', $dataRequest, null, ['status' => $data['status']]);

        return redirect()->route('admin.privacy.index')->with('status', 'Request closed.');
    }

    /* ---------- Breach record ---------- */

    public function storeBreach(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:5000'],
            'data_involved' => ['required', 'string', 'max:500'],
            'people_affected' => ['nullable', 'integer', 'min:0'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
            'discovered_at' => ['required', 'date', 'before_or_equal:now'],
            'serious_harm_likely' => ['required', 'boolean'],
            'measures' => ['nullable', 'string', 'max:5000'],
        ]);
        $breach = DataBreach::create([...$data, 'recorded_by' => $request->user()->id]);
        $this->logger->log('data_breach_recorded', $breach, null, ['serious_harm_likely' => $breach->serious_harm_likely]);

        return redirect()->route('admin.privacy.index', ['tab' => 'breaches'])->with('status', $breach->serious_harm_likely
            ? 'Recorded. Notify the National Privacy Commission and the people affected by '.$breach->notifyBy()->format('M j, Y g:i A').'.'
            : 'Recorded. It goes in the yearly report to the National Privacy Commission.');
    }

    public function updateBreach(Request $request, DataBreach $breach): RedirectResponse
    {
        $data = $request->validate([
            'measures' => ['nullable', 'string', 'max:5000'],
            'npc_notified_at' => ['nullable', 'date', 'before_or_equal:now'],
            'people_notified_at' => ['nullable', 'date', 'before_or_equal:now'],
            'status' => ['required', Rule::in(['OPEN', 'CLOSED'])],
        ]);
        $old = $breach->only(['measures', 'npc_notified_at', 'people_notified_at', 'status']);
        $breach->update($data);
        $this->logger->log('data_breach_updated', $breach, $old, $breach->only(['measures', 'npc_notified_at', 'people_notified_at', 'status']));

        return back()->with('status', 'Breach record updated.');
    }

    /* ---------- Retention ---------- */

    public function updateRetention(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (DataRetentionService::SETTINGS as $key => [$label, , , $minimum]) {
            $rules["days.$key"] = ['required', 'integer', 'min:0', 'max:36500', function ($attr, $value, $fail) use ($minimum, $label) {
                if ((int) $value !== 0 && (int) $value < $minimum) {
                    $fail("{$label}: use 0 to keep forever, or at least {$minimum} days.");
                }
            }];
        }
        $data = $request->validate($rules);

        foreach ($data['days'] as $key => $days) {
            $config = SystemConfiguration::firstOrNew(['key' => $key], ['description' => DataRetentionService::SETTINGS[$key][1]]);
            $old = $config->value;
            if ((string) $old !== (string) (int) $days) {
                $config->value = (string) (int) $days;
                $config->save();
                $this->logger->log('system_config_updated', $config, [$key => $old], [$key => (string) (int) $days]);
            }
        }

        return back()->with('status', 'Retention saved. The cleanup runs every night at 3 AM.');
    }
}
