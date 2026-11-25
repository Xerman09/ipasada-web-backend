<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\DestinationQrCode;
use App\Models\Terminal;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MatanYadaev\EloquentSpatial\Objects\Point;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class DestinationQrGeneratorController extends Controller
{
    public function __construct(private ActivityLoggerService $logger) {}

    public static function qrUrl(DestinationQrCode $qr): string
    {
        return rtrim(config('app.url'), '/').'/api/v1/qr/'.$qr->qr_hash;
    }

    public function index(Request $request): View
    {
        $todaId = $request->user()->toda_id;

        return view('toda.qr.index', [
            'codes' => DestinationQrCode::with('terminal:id,name')->where('toda_id', $todaId)->latest()->get(),
            'terminals' => Terminal::where('toda_id', $todaId)->orderBy('name')->get(['id', 'name', 'location']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $todaId = $request->user()->toda_id;

        $data = $request->validate([
            'qr_type' => ['required', Rule::in(['DESTINATION_LANDMARK', 'TERMINAL_CHECKIN'])],
            'landmark_name' => ['required', 'string', 'max:150'],
            'terminal_id' => ['nullable', 'required_if:qr_type,TERMINAL_CHECKIN', Rule::exists('terminals', 'id')->where('toda_id', $todaId)],
            'latitude' => ['required_if:qr_type,DESTINATION_LANDMARK', 'nullable', 'numeric', 'between:4,22'],
            'longitude' => ['required_if:qr_type,DESTINATION_LANDMARK', 'nullable', 'numeric', 'between:116,127'],
            'fixed_fare' => ['nullable', 'numeric', 'between:0,1000'],
        ], [
            'latitude.required_if' => 'Click the map to place the landmark.',
            'terminal_id.required_if' => 'Pick the terminal this check-in poster is for.',
        ]);

        if ($data['qr_type'] === 'TERMINAL_CHECKIN') {
            $terminal = Terminal::find($data['terminal_id']);
            $location = new Point($terminal->location->latitude, $terminal->location->longitude, 4326);
        } else {
            $location = new Point((float) $data['latitude'], (float) $data['longitude'], 4326);
        }

        $qr = DestinationQrCode::create([
            'toda_id' => $todaId,
            'qr_type' => $data['qr_type'],
            'terminal_id' => $data['qr_type'] === 'TERMINAL_CHECKIN' ? $data['terminal_id'] : null,
            'landmark_name' => $data['landmark_name'],
            'destination_location' => $location,
            'qr_hash' => hash('sha256', Str::uuid().Str::random(32)),
            'fixed_fare' => $data['fixed_fare'] ?? null,
        ]);

        $this->logger->log('destination_qr_created', $qr, null, ['landmark_name' => $qr->landmark_name, 'qr_type' => $qr->qr_type]);

        return redirect()->route('toda.qr.index')->with('status', "QR code for {$qr->landmark_name} is ready to print.");
    }

    public function poster(DestinationQrCode $qr): View
    {
        $qr->load('toda');

        return view('toda.qr.poster', [
            'qr' => $qr,
            'svg' => QrCode::format('svg')->size(420)->margin(1)->errorCorrection('M')->generate(self::qrUrl($qr)),
        ]);
    }

    public function destroy(DestinationQrCode $qr): RedirectResponse
    {
        $qr->delete();
        $this->logger->log('destination_qr_deleted', $qr);

        return back()->with('status', "QR code for {$qr->landmark_name} was retired. Printed copies stop working.");
    }
}
