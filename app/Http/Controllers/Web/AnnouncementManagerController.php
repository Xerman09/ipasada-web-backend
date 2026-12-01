<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Services\AnnouncementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Announcements in the portal. Admins write to everyone, all drivers, one TODA's drivers or all
 * passengers, and can send promos to passengers who opted in. A TODA president writes only to
 * their own TODA's drivers, and never promos.
 */
class AnnouncementManagerController extends Controller
{
    public function __construct(private AnnouncementService $service, private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        return view('announcements.index', [
            'announcements' => Announcement::with(['toda:id,code', 'creator:id,full_name'])
                ->when(! $isAdmin, fn ($q) => $q->where('toda_id', $user->toda_id))
                ->latest()->paginate(20),
            'isAdmin' => $isAdmin,
            'routes' => $isAdmin ? 'admin.announcements' : 'toda.announcements',
            'todas' => $isAdmin ? Toda::orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'service' => $this->service,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:600'],
            'audience' => [$isAdmin ? 'required' : 'nullable', Rule::in(array_keys(Announcement::AUDIENCES))],
            'toda_id' => ['nullable', 'uuid', Rule::exists('todas', 'id')],
            'kind' => [$isAdmin ? 'required' : 'nullable', Rule::in(['INFO', 'PROMO'])],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:now'],
            'send_push' => ['nullable', 'boolean'],
        ], ['ends_at.after' => 'The end must be in the future.']);

        if ($isAdmin) {
            if ($data['kind'] === 'PROMO' && ($data['audience'] === 'DRIVERS' || filled($data['toda_id'] ?? null))) {
                return back()->withInput()->withErrors(['kind' => 'Promos go to passengers only. Choose Passengers or Everyone, with no TODA.']);
            }
            if (filled($data['toda_id'] ?? null) && $data['audience'] === 'PASSENGERS') {
                return back()->withInput()->withErrors(['toda_id' => 'A TODA can be chosen only for drivers. Choose Drivers, or no TODA.']);
            }
        } else {
            // A president writes only to their own drivers.
            $data['audience'] = 'DRIVERS';
            $data['toda_id'] = $user->toda_id;
            $data['kind'] = 'INFO';
        }

        // Times are entered in Philippine time.
        $startsAt = filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at'], 'Asia/Manila') : now();
        $endsAt = filled($data['ends_at'] ?? null) ? Carbon::parse($data['ends_at'], 'Asia/Manila') : null;
        if ($endsAt && $endsAt->lte($startsAt)) {
            return back()->withInput()->withErrors(['ends_at' => 'The end must be after the start.']);
        }

        $a = Announcement::create([
            'title' => trim($data['title']), 'body' => trim($data['body']),
            'audience' => $data['audience'], 'toda_id' => $data['toda_id'] ?? null, 'kind' => $data['kind'],
            'starts_at' => $startsAt, 'ends_at' => $endsAt,
            'send_push' => (bool) ($data['send_push'] ?? false), 'created_by' => $user->id,
        ]);
        $this->logger->log('announcement_created', $a, null, ['audience' => $a->audience, 'toda_id' => $a->toda_id, 'kind' => $a->kind]);

        $reach = $this->service->recipients($a)->count();
        $when = $startsAt->isFuture() ? 'It starts '.$startsAt->timezone('Asia/Manila')->format('M j, g:i A').'.' : 'It is live now.';

        return redirect()->route(($isAdmin ? 'admin' : 'toda').'.announcements.index')
            ->with('status', "Announcement saved for {$reach} people. {$when}".($a->send_push ? ' The push goes out within a minute of the start.' : ''));
    }

    /** End an announcement now (its banner disappears from the apps). */
    public function end(Request $request, Announcement $announcement): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || ($announcement->toda_id && $announcement->toda_id === $user->toda_id), 403);
        $announcement->update(['ends_at' => now()]);
        $this->logger->log('announcement_ended', $announcement);

        return back()->with('status', 'Announcement ended.');
    }
}
