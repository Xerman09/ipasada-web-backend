<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemConfiguration;
use App\Models\Town;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SystemConfigController extends Controller
{
    /** Validation per known key; unknown keys accept free text. */
    private const RULES = [
        'STANDARD_PASSENGER_CAPACITY' => ['required', 'integer', 'between:1,6'],
        'DEFAULT_COMMISSION_RATE' => ['required', 'numeric', 'between:0,0.5'],
        'MOCK_GPS_THRESHOLD_METERS' => ['required', 'integer', 'between:5,500'],
        'GEONAME_RADIUS_DEFAULT_METERS' => ['required', 'integer', 'between:10,500'],
        'MONEY_APPROVAL_THRESHOLD' => ['required', 'numeric', 'between:0,100000'],
        'REWARD_POINTS_PER_RIDE' => ['required', 'integer', 'between:0,1000'],
        'REWARD_POINTS_PER_BLOCK' => ['required', 'integer', 'between:1,100000'],
        'REWARD_BLOCK_PESOS' => ['required', 'integer', 'between:0,100'],
        'REFERRAL_REWARD_PESOS' => ['required', 'integer', 'between:0,200'],
        'REFERRAL_MONTHLY_CAP' => ['required', 'integer', 'between:0,100'],
        'REWARD_POINTS_EXPIRY_MONTHS' => ['required', 'integer', 'between:0,60'],
        'ACHIEVEMENTS_ENABLED' => ['required', 'in:0,1'],
        'ACHIEVEMENTS_LAUNCHED_ON' => ['nullable', 'date'],
        'SEASONS_ENABLED' => ['required', 'in:0,1'],
        'GAME_ENABLED' => ['required', 'in:0,1'],
        'PITAKA_ENABLED' => ['required', 'in:0,1'],
        'PITAKA_TOPUP_ENABLED' => ['required', 'in:0,1'],
        'PITAKA_TOPUP_AMOUNTS' => ['required', 'string', 'max:100', 'regex:/^\\s*\\d{1,5}(\\s*,\\s*\\d{1,5})*\\s*$/'],
        'PITAKA_MAX_BALANCE' => ['required', 'integer', 'between:100,100000'],
        'DRIVER_PAYOUT_ENABLED' => ['required', 'in:0,1'],
        'PITAKA_DAILY_TOPUP_LIMIT' => ['required', 'integer', 'between:50,100000'],
        'REWARD_MONTHLY_BUDGET' => ['required', 'integer', 'between:0,10000000'],
        'BONUS_MONTHLY_BUDGET' => ['required', 'integer', 'between:0,10000000'],
        'ERRAND_FEE_PABILI' => ['required', 'integer', 'between:0,500'],
        'ERRAND_FEE_PADALA' => ['required', 'integer', 'between:0,500'],
        'ERRAND_MAX_BUDGET' => ['required', 'integer', 'between:50,10000'],
        'SUPPORT_DEADLINE_HOURS' => ['required', 'integer', 'between:1,336'],
        'SUPPORT_SAFETY_DEADLINE_HOURS' => ['required', 'integer', 'between:1,168'],
        'SUPPORT_REMINDER_HOURS' => ['required', 'integer', 'between:0,72'],
        'SUPPORT_SECOND_ALERT_HOURS' => ['required', 'integer', 'between:1,72'],
        'TODA_OPEN_HOUR' => ['required', 'integer', 'between:0,23'],
        'TODA_CLOSE_HOUR' => ['required', 'integer', 'between:1,24'],
        'SUPPORT_HOLIDAYS' => ['nullable', 'string', 'max:2000', 'regex:'.Town::DATE_LIST],
        'COMPLAINT_REVIEW_COUNT' => ['required', 'integer', 'between:2,50'],
        'COMPLAINT_REVIEW_DAYS' => ['required', 'integer', 'between:1,365'],
        'RETENTION_GPS_TRACK_DAYS' => ['required', 'integer', 'between:0,36500'],
        'RETENTION_HELP_REQUEST_DAYS' => ['required', 'integer', 'between:0,36500'],
        'RETENTION_AUDIT_LOG_DAYS' => ['required', 'integer', 'between:0,36500'],
        'DISPATCH_ALERT_NO_DRIVER_PERCENT' => ['required', 'integer', 'between:0,100'],
        'DISPATCH_ALERT_TIMEOUT_PERCENT' => ['required', 'integer', 'between:0,100'],
        'DISPATCH_ALERT_MIN_RIDES' => ['required', 'integer', 'between:1,1000'],
        'DISPATCH_SMS_OFFER_AFTER_SECONDS' => ['required', 'integer', 'between:0,3600'],
        'DISPATCH_WHEELCHAIR_WAIT_SECONDS' => ['required', 'integer', 'between:0,1800'],
        'ADS_RATE_PER_1000_VIEWS' => ['required', 'numeric', 'between:0,100000'],
        'ADS_RATE_PER_TAP' => ['required', 'numeric', 'between:0,10000'],
    ];

    public function index(): View
    {
        return view('admin.config.index', ['configs' => SystemConfiguration::orderBy('key')->get()]);
    }

    public function update(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $configs = SystemConfiguration::all()->keyBy('key');

        $rules = [];
        foreach ($configs as $key => $config) {
            $rules["values.$key"] = self::RULES[$key] ?? ['required', 'string', 'max:1000'];
        }
        $data = $request->validate($rules, [], collect($configs->keys())->mapWithKeys(fn ($k) => ["values.$k" => $k])->all());

        $changed = 0;
        foreach ($data['values'] as $key => $value) {
            $config = $configs[$key];
            $value = (string) $value; // a cleared optional setting (the holiday list) saves as empty
            if ((string) $config->value !== $value) {
                $old = $config->value;
                $config->update(['value' => $value]);
                $logger->log('system_config_updated', $config, [$key => $old], [$key => $value]);
                $changed++;
            }
        }

        return back()->with('status', $changed ? "Saved {$changed} setting".($changed === 1 ? '' : 's').'.' : 'No settings changed.');
    }
}
