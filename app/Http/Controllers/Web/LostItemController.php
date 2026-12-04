<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LostItem;
use App\Services\LostItemService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Lost and found: admins see every item; a TODA president sees the items left in their TODA's tricycles. */
class LostItemController extends Controller
{
    public function __construct(private LostItemService $items) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $open = $request->query('show') !== 'closed';

        $items = LostItem::with(['passenger:id,full_name,phone_number', 'driver:id,full_name,phone_number', 'toda:id,code', 'updater:id,full_name', 'booking:id,created_at,pickup_address,dropoff_address'])
            ->when(! $user->isAdmin(), fn ($q) => $q->where('toda_id', $user->toda_id), fn ($q) => TownScope::whereToda($q, $user))
            ->when($open, fn ($q) => $q->whereNull('closed_at'), fn ($q) => $q->whereNotNull('closed_at'))
            ->latest()->paginate(20)->withQueryString();

        return view('lost-items.index', [
            'items' => $items, 'open' => $open, 'isAdmin' => $user->isAdmin(),
            'routes' => $user->isAdmin() ? 'admin.lost-items' : 'toda.lost-items',
        ]);
    }

    public function update(Request $request, LostItem $item): RedirectResponse
    {
        $user = $request->user();
        // EnsureTodaScope already refuses another TODA's item; this keeps the rule if the route moves.
        abort_unless($user->isAdmin() || ($item->toda_id && $item->toda_id === $user->toda_id), 403);

        $data = $request->validate([
            'status' => ['required', Rule::in(['FOUND', 'RETURNED', 'NOT_FOUND'])],
            'note' => ['nullable', 'string', 'max:500', Rule::requiredIf(in_array($request->input('status'), ['FOUND', 'NOT_FOUND'], true))],
        ], ['note.required' => 'Add a short note for the passenger (where to claim it, or what was checked).']);

        try {
            $this->items->update($item, $user, $data['status'], $data['note'] ?? null);
        } catch (\DomainException $e) {
            return back()->withErrors(['item' => $e->getMessage()]);
        }

        return back()->with('status', 'Saved. The passenger was told: '.LostItem::LABELS[$data['status']].'.');
    }
}
