<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\TodaApplication;
use App\Services\TodaApplicationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Admin review of TODA applications: check the papers and the area, then approve or reject. */
class TodaApplicationReviewController extends Controller
{
    private const STATUSES = ['PENDING', 'APPROVED', 'REJECTED'];

    public function __construct(private TodaApplicationService $applications) {}

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : 'PENDING';

        return view('admin.toda-applications.index', [
            'applications' => TodaApplication::where('status', $status)->latest()->paginate(25)->withQueryString(),
            'status' => $status,
            'counts' => TodaApplication::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(TodaApplication $application): View
    {
        return view('admin.toda-applications.show', ['application' => $application->load('reviewer:id,full_name', 'toda:id,name')]);
    }

    public function document(TodaApplication $application, string $document): RedirectResponse
    {
        abort_unless(array_key_exists($document, TodaApplication::DOCUMENTS), 404);

        return redirect()->away($this->applications->documentLink($application, $document));
    }

    public function approve(Request $request, TodaApplication $application): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Rule::unique('todas', 'code')],
            'lgu_municipality' => ['required', 'string', 'max:100'],
            'boundary' => ['required', 'string'],
        ], ['code.unique' => 'Another TODA already uses this code.']);

        $toda = $this->applications->approve($application, [
            'name' => $data['name'],
            'code' => $data['code'],
            'lgu_municipality' => $data['lgu_municipality'],
            'boundary_points' => TodaApplicationService::parseBoundary($data['boundary']),
        ], $request->user());

        return redirect()->route('admin.todas.edit', $toda)
            ->with('status', "{$toda->name} is approved. {$application->president_name} can now sign in to the portal with {$application->phone_number}. Add its terminals next.");
    }

    public function reject(Request $request, TodaApplication $application): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.min' => 'Give a reason of at least 10 characters so the TODA knows what to fix.',
        ]);

        $this->applications->reject($application, $data['reason'], $request->user());

        return redirect()->route('admin.toda-applications.index')->with('status', "The application from {$application->toda_name} was rejected. They can see the reason with their reference {$application->reference}.");
    }
}
