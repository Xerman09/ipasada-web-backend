<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\DiscountApplication;
use App\Models\PassengerProfile;
use App\Services\ActivityLoggerService;
use App\Services\PushNotificationService;
use App\Support\Text;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Fare discount checks: compare the passenger's senior, PWD or student ID photo with their
 * details, then approve (the 20% discount starts on their next booking) or reject with a reason.
 */
class DiscountReviewController extends Controller
{
    /** Same short life as driver document links. */
    public const LINK_TTL_SECONDS = 300;

    public function __construct(private ActivityLoggerService $logger, private PushNotificationService $push) {}

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['PENDING', 'APPROVED', 'REJECTED'], true) ? $request->query('status') : 'PENDING';

        return view('admin.discounts.index', [
            // Phase 35.6: limited to the admin's towns where the person's town is known.
            'applications' => TownScope::whereUser(DiscountApplication::with('user:id,full_name,phone_number,birth_date'), $request->user())
                ->where('status', $status)
                ->when($status === 'PENDING', fn ($q) => $q->oldest(), fn ($q) => $q->latest('reviewed_at'))
                ->paginate(25)->withQueryString(),
            'status' => $status,
            'counts' => TownScope::whereUser(DiscountApplication::query(), $request->user())->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(DiscountApplication $application): View
    {
        return view('admin.discounts.show', [
            'application' => $application->load(['user.passengerProfile', 'reviewer:id,full_name']),
            'history' => DiscountApplication::where('user_id', $application->user_id)->whereKeyNot($application->id)->latest()->limit(5)->get(),
        ]);
    }

    /** A 5-minute link to the ID photo; every opening is written to the audit trail. */
    public function image(DiscountApplication $application): RedirectResponse
    {
        $expiresAt = now()->addSeconds(self::LINK_TTL_SECONDS);
        $this->logger->log('discount_id_viewed', $application, null, ['link_expires_at' => $expiresAt->toIso8601String()]);

        return redirect()->away(Storage::disk('private_vault')->temporaryUrl($application->file_path, $expiresAt));
    }

    public function approve(Request $request, DiscountApplication $application): RedirectResponse
    {
        abort_unless($application->status === 'PENDING', 422, 'This request was already reviewed.');
        if ($application->id_expires_on?->isPast()) {
            return back()->withErrors(['application' => 'This ID has expired. Reject it and ask for a current one.']);
        }

        DB::transaction(function () use ($request, $application) {
            $application->update(['status' => 'APPROVED', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
            $profile = PassengerProfile::firstOrCreate(['user_id' => $application->user_id]);
            $profile->update([
                'discount_type' => $application->discount_type,
                'discount_id_verified' => true,
                'discount_expires_on' => $application->id_expires_on,
            ]);
        });
        $this->logger->log('discount_approved', $application, ['status' => 'PENDING'], ['status' => 'APPROVED', 'discount_type' => $application->discount_type]);
        $this->notify($application, Text::msg('Your fare discount is approved'), Text::msg('Your 20% {kind} discount applies from your next ride.'), ['kind' => strtolower(DiscountApplication::LABELS[$application->discount_type])]);

        return redirect()->route('admin.discounts.index')->with('status', 'Discount approved. It applies from the passenger’s next booking.');
    }

    public function reject(Request $request, DiscountApplication $application): RedirectResponse
    {
        abort_unless($application->status === 'PENDING', 422, 'This request was already reviewed.');
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        $application->update(['status' => 'REJECTED', 'rejection_reason' => trim($data['reason']), 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        $this->logger->log('discount_rejected', $application, ['status' => 'PENDING'], ['status' => 'REJECTED', 'reason' => $data['reason']]);
        $this->notify($application, Text::msg('We couldn’t approve your fare discount'), Text::msg('Open Account → Fare discount to see why and send it again.'));

        return redirect()->route('admin.discounts.index')->with('status', 'Request rejected. The passenger sees your reason in the app.');
    }

    private function notify(DiscountApplication $application, string $title, string $body, array $vars = []): void
    {
        if ($u = $application->user) {
            $this->push->send($u, Text::for($u, $title, $vars), Text::for($u, $body, $vars), ['type' => 'DISCOUNT_REVIEWED', 'application_id' => $application->id]);
        }
    }
}
