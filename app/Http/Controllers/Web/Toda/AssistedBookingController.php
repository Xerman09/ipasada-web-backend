<?php

namespace App\Http\Controllers\Web\Toda;

use App\Exceptions\DispatchException;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\DestinationQrCode;
use App\Models\Terminal;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Services\AssistedBookingService;
use App\Services\FareCalculatorService;
use App\Support\Assistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 21, TODA portal → Book a ride: the TODA president or dispatcher books a tricycle for
 * someone at the terminal (walk-in) or who phoned the TODA hotline, follows today's assisted
 * bookings live, and sets the codes people text to book from each terminal.
 */
class AssistedBookingController extends Controller
{
    public function __construct(private AssistedBookingService $bookings) {}

    public function index(Request $request): View
    {
        $todaId = $request->user()->toda_id;

        return view('toda.bookings.index', [
            'terminals' => Terminal::where('toda_id', $todaId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sms_code', 'location']),
            'landmarks' => DestinationQrCode::where('toda_id', $todaId)->where('qr_type', 'DESTINATION_LANDMARK')->orderBy('landmark_name')->get(['id', 'landmark_name', 'destination_location']),
            'feed' => $this->rows($todaId, $this->bookedBy($request)),
            'isDispatcher' => $request->user()->hasRole('TODA_DISPATCHER'),
            'smsEnabled' => filled(config('services.sms_inbound.secret')),
        ]);
    }

    /** JSON for the "Today" list, polled every 10 seconds. */
    public function feed(Request $request): JsonResponse
    {
        return response()->json($this->rows($request->user()->toda_id, $this->bookedBy($request)));
    }

    /** Fare preview for the form. */
    public function quote(Request $request, FareCalculatorService $fares): JsonResponse
    {
        $data = $request->validate([
            'pickup_latitude' => ['required', 'numeric', 'between:4,22'], 'pickup_longitude' => ['required', 'numeric', 'between:116,127'],
            'dropoff_latitude' => ['required', 'numeric', 'between:4,22'], 'dropoff_longitude' => ['required', 'numeric', 'between:116,127'],
        ]);
        $quote = $fares->calculateFare($request->user()->toda_id, 'IRIDE',
            new Point((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], 4326),
            new Point((float) $data['dropoff_latitude'], (float) $data['dropoff_longitude'], 4326), now());

        return response()->json(['fare' => (float) $quote->total]);
    }

    public function store(Request $request): RedirectResponse
    {
        $todaId = $request->user()->toda_id;
        $data = $request->validate([
            'channel' => ['required', Rule::in(AssistedBookingService::DISPATCHER_CHANNELS)],
            'terminal_id' => ['nullable', 'required_if:channel,WALK_IN', Rule::exists('terminals', 'id')->where('toda_id', $todaId)],
            'pickup_latitude' => ['nullable', 'required_if:channel,HOTLINE', 'numeric', 'between:4,22'],
            'pickup_longitude' => ['nullable', 'required_if:channel,HOTLINE', 'numeric', 'between:116,127'],
            'pickup_address' => ['nullable', 'string', 'max:255'],
            'dropoff_latitude' => ['required', 'numeric', 'between:4,22'],
            'dropoff_longitude' => ['required', 'numeric', 'between:116,127'],
            'dropoff_address' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['required', 'string', 'max:80'],
            'contact_phone' => ['nullable', 'string', 'max:20', function ($attr, $value, $fail) {
                if (filled($value) && ! AssistedBookingService::normalisePhone($value)) {
                    $fail('Use a mobile number like 0917 123 4567.');
                }
            }],
            'has_baggage' => ['sometimes', 'boolean'],
            'assistance' => ['sometimes', 'array'],
            'assistance.*' => [Rule::in(array_keys(Assistance::NEEDS))],
            'pickup_note' => ['nullable', 'string', 'max:120'],
        ], [
            'terminal_id.required_if' => 'Pick the terminal the rider is at.',
            'pickup_latitude.required_if' => 'Click the map to pin where the caller is.',
            'dropoff_latitude.required' => 'Click the map to pin where the rider is going.',
            'contact_name.required' => 'Type the rider’s name so the driver knows who to look for.',
        ]);

        try {
            $booking = $this->bookings->bookForRider($request->user(), $data);
        } catch (DispatchException $e) {
            return back()->withInput()->withErrors(['channel' => $e->getMessage()]);
        }

        return redirect()->route('toda.bookings.index')
            ->with('status', "Ride booked for {$booking->contact_name}. Boarding PIN {$booking->boarding_pin}: tell it to the rider.");
    }

    /** By id, not a bound model: the TODA scope middleware cannot place a booking with no trip yet. */
    public function cancel(Request $request, string $bookingId): RedirectResponse
    {
        $booking = Booking::findOrFail($bookingId);
        abort_unless($booking->booking_channel !== 'APP' && $this->inToda($booking, $request->user()->toda_id), 404);
        // Phase 39.3: a dispatcher cancels only the rides they booked.
        abort_if(($by = $this->bookedBy($request)) && $booking->booked_by !== $by, 403, 'Only the president or the dispatcher who booked it can cancel this ride.');

        try {
            $this->bookings->cancel($request->user(), $booking);
        } catch (DispatchException $e) {
            return back()->withErrors(['cancel' => $e->getMessage()]);
        }

        return back()->with('status', 'Booking cancelled.');
    }

    /** The code people text to book from each terminal ("SAKAY BAY1 City Hall"). */
    public function codes(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $todaId = $request->user()->toda_id;
        $terminals = Terminal::where('toda_id', $todaId)->pluck('id')->all();
        $data = $request->validate(['codes' => ['array'], 'codes.*' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9]+$/']],
            ['codes.*.regex' => 'Codes are letters and numbers only, no spaces.']);

        foreach ($data['codes'] ?? [] as $id => $code) {
            if (! in_array($id, $terminals, true)) {
                continue;
            }
            $code = filled($code) ? strtoupper($code) : null;
            if ($code && Terminal::where('sms_code', $code)->whereKeyNot($id)->exists()) {
                return back()->withErrors(['codes' => "The code {$code} is already used by another terminal."]);
            }
            $terminal = Terminal::find($id);
            if ($terminal->sms_code !== $code) {
                $logger->log('terminal_sms_code_changed', $terminal, ['sms_code' => $terminal->sms_code], ['sms_code' => $code]);
                $terminal->update(['sms_code' => $code]);
            }
        }

        return back()->with('status', 'Text codes saved.');
    }

    /** A ride booked on this TODA's walk-in account. */
    private function inToda(Booking $booking, string $todaId): bool
    {
        $toda = Toda::find($todaId);

        return $toda && $booking->passenger_id === $this->bookings->walkInAccount($toda)->id;
    }

    /** Phase 39.3: a dispatcher sees and cancels only their own bookings; the president sees all. */
    private function bookedBy(Request $request): ?string
    {
        return $request->user()->hasRole('TODA_DISPATCHER') ? $request->user()->id : null;
    }

    /** Today's rides booked for people without the app, newest first. */
    private function rows(string $todaId, ?string $bookedBy = null): array
    {
        $account = $this->bookings->walkInAccount(Toda::findOrFail($todaId));

        return Booking::with('trip.driver:id,full_name', 'trip.vehicle:id,plate_number')
            ->where('passenger_id', $account->id)->where('created_at', '>=', today())
            ->when($bookedBy, fn ($q) => $q->where('booked_by', $bookedBy))
            ->latest()->limit(50)->get()
            ->map(fn (Booking $b) => [
                'id' => $b->id,
                'channel' => AssistedBookingService::LABELS[$b->booking_channel] ?? $b->booking_channel,
                'name' => $b->contact_name ?? ($b->contact_phone ? '•••'.substr($b->contact_phone, -4) : 'Rider'),
                'to' => $b->dropoff_address,
                'status' => $b->status,
                'driver' => $b->trip ? trim(($b->trip->driver?->full_name ?? '').($b->trip->vehicle ? ' · '.$b->trip->vehicle->plate_number : '')) : null,
                // The PIN is shown until the rider boards, so the dispatcher can tell it again.
                'pin' => in_array($b->status, ['PENDING', 'ACCEPTED'], true) ? $b->boarding_pin : null,
                'fare' => (float) $b->calculated_fare,
                'time' => $b->created_at->format('g:i A'),
                'can_cancel' => $b->status === 'PENDING' && ! $b->trip_id,
                'cancel_url' => route('toda.bookings.cancel', $b),
            ])->all();
    }
}
