<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\MoneyAdjustment;
use App\Models\PassengerWallet;
use App\Models\PassengerWalletEntry;
use App\Models\User;
use App\Services\MoneyAdjustmentService;
use App\Services\PitakaService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Phase 45.9: every passenger's Pitaka, its history, corrections, and the hold (freeze) button. */
class PitakaController extends Controller
{
    public const FILTERS = ['ALL', 'WITH_BALANCE', 'FROZEN'];

    public function __construct(private readonly PitakaService $pitaka) {}

    public function index(Request $request): View
    {
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'ALL';
        $search = trim((string) $request->query('q'));
        $mine = fn () => TownScope::whereUser(PassengerWallet::query(), $request->user(), 'passenger_id');
        $ids = fn () => $mine()->select('id');
        $month = now()->timezone('Asia/Manila')->startOfMonth()->timezone(config('app.timezone'));

        return view('admin.pitaka.index', [
            'wallets' => $mine()->with('passenger:id,full_name,phone_number')
                ->when($search !== '', fn ($q) => $q->whereHas('passenger', function ($p) use ($search) {
                    $digits = preg_replace('/\D/', '', $search);
                    $p->where(fn ($p) => $p->where('full_name', 'like', '%'.$search.'%')
                        ->when(strlen($digits) >= 4, fn ($p) => $p->orWhere('phone_number', 'like', '%'.substr($digits, -10).'%')));
                }))
                ->when($filter === 'WITH_BALANCE', fn ($q) => $q->where('balance', '>', 0))
                ->when($filter === 'FROZEN', fn ($q) => $q->where('is_frozen', true))
                ->orderByDesc('balance')->orderBy('id')->paginate(25)->withQueryString(),
            'totals' => [
                'balance' => (float) $mine()->sum('balance'),
                'held' => (float) $mine()->sum('held'),
                'topups' => (float) PassengerWalletEntry::whereIn('wallet_id', $ids())->where('type', 'TOP_UP')->where('created_at', '>=', $month)->sum('amount'),
                'fares' => -(float) PassengerWalletEntry::whereIn('wallet_id', $ids())->where('type', 'RIDE_FARE')->where('created_at', '>=', $month)->sum('amount'),
            ],
            'frozen' => $mine()->where('is_frozen', true)->count(),
            'filter' => $filter,
            'search' => $search,
            'enabled' => PitakaService::enabled(),
            'topupEnabled' => PitakaService::topupEnabled(),
        ]);
    }

    public function show(Request $request, User $passenger): View
    {
        $this->assertMine($request, $passenger);
        $wallet = $this->pitaka->wallet($passenger);

        return view('admin.pitaka.show', [
            'passenger' => $passenger,
            'wallet' => $wallet->load('frozenBy:id,full_name'),
            'entries' => $wallet->entries()->with('creator:id,full_name')->latest('created_at')->paginate(30),
            'waiting' => MoneyAdjustment::where('passenger_id', $passenger->id)->where('status', 'PENDING')->count(),
            'threshold' => MoneyAdjustmentService::threshold(),
        ]);
    }

    public function adjust(Request $request, User $passenger, MoneyAdjustmentService $money): RedirectResponse
    {
        $this->assertMine($request, $passenger);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['PITAKA_CREDIT', 'PITAKA_DEBIT'])],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'between:1,10000'],
            'reason' => ['required', 'string', 'min:10', 'max:200'],
            'reference' => ['nullable', 'string', 'max:120'],
        ], ['reason.min' => 'Say why in at least 10 characters, so the next admin understands it.']);

        try {
            $a = $money->pitakaAdjustment($request->user(), $passenger->id, $data['kind'], (float) $data['amount'], $data['reason'], $data['reference'] ?? null);
        } catch (\DomainException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }
        $peso = '₱'.number_format((float) $a->amount, 2);

        return back()->with('status', $a->status === 'APPLIED'
            ? "{$a->label()} of {$peso} applied."
            : "{$a->label()} of {$peso} is waiting for a second admin to approve it.");
    }

    public function freeze(Request $request, User $passenger): RedirectResponse
    {
        $this->assertMine($request, $passenger);
        $data = $request->validate(['freeze_reason' => ['required', 'string', 'min:10', 'max:255']], [], ['freeze_reason' => 'reason']);
        $this->pitaka->setFrozen($passenger, true, $request->user(), $data['freeze_reason']);

        return back()->with('status', 'Pitaka frozen. The passenger cannot top up or pay with it; rides already booked can still finish.');
    }

    public function unfreeze(Request $request, User $passenger): RedirectResponse
    {
        $this->assertMine($request, $passenger);
        $data = $request->validate(['freeze_reason' => ['required', 'string', 'min:10', 'max:255']], [], ['freeze_reason' => 'reason']);
        $this->pitaka->setFrozen($passenger, false, $request->user(), $data['freeze_reason']);

        return back()->with('status', 'Pitaka unfrozen. The passenger can use it again.');
    }

    private function assertMine(Request $request, User $passenger): void
    {
        abort_unless($passenger->hasRole(UserRole::PASSENGER)
            && TownScope::whereUser(User::whereKey($passenger->id), $request->user(), 'users.id')->exists(), 404);
    }
}
