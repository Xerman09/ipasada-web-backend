<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\TodaApplication;
use App\Services\TodaApplicationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Public "Register your TODA" form. Nothing goes live until an admin approves the application
 * under Admin → TODA applications.
 */
class TodaApplicationController extends Controller
{
    public function __construct(private TodaApplicationService $applications) {}

    public function create(): View
    {
        return view('toda-application.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'toda_name' => ['required', 'string', 'max:150'],
            'lgu_municipality' => ['required', 'string', 'max:100'],
            'area_served' => ['required', 'string', 'max:300'],
            'member_count' => ['required', 'integer', 'min:1', 'max:5000'],
            'accreditation_number' => ['nullable', 'string', 'max:60'],
            'boundary' => ['required', 'string'],
            'president_name' => ['required', 'string', 'max:150'],
            'phone_number' => [
                'required', 'regex:/^\+639\d{9}$/',
                Rule::unique('users', 'phone_number'),
                Rule::unique('toda_applications', 'phone_number')->where('status', 'PENDING'),
            ],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'accreditation_file' => ['required', File::types(['jpg', 'jpeg', 'png', 'pdf'])->max(5 * 1024)],
            'president_id_file' => ['required', File::types(['jpg', 'jpeg', 'png', 'pdf'])->max(5 * 1024)],
            'consent' => ['accepted'],
        ], [
            'phone_number.regex' => 'Enter the mobile number as +639XXXXXXXXX.',
            'phone_number.unique' => 'This number already has an iPasada account or an application under review. Use another number, or check your application status.',
            'accreditation_file.required' => 'Upload your TODA accreditation or LGU registration.',
            'president_id_file.required' => 'Upload a government ID of the TODA president.',
            'consent.accepted' => 'Please agree to the Terms of Service and the Privacy Policy.',
        ]);

        $data['boundary_points'] = TodaApplicationService::parseBoundary($data['boundary']);
        unset($data['boundary'], $data['consent'], $data['accreditation_file'], $data['president_id_file']);

        $application = $this->applications->submit($data, [
            'accreditation' => $request->file('accreditation_file'),
            'president_id' => $request->file('president_id_file'),
        ], $request->ip());

        return redirect()->route('toda-application.submitted')->with('reference', $application->reference);
    }

    public function submitted(Request $request): View|RedirectResponse
    {
        $reference = $request->session()->get('reference');

        return $reference ? view('toda-application.submitted', ['reference' => $reference]) : redirect()->route('toda-application.status');
    }

    public function status(): View
    {
        return view('toda-application.status', ['application' => null]);
    }

    /** Looks up an application by its reference and the president's number (both must match). */
    public function lookup(Request $request): View
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:12'],
            'phone_number' => ['required', 'regex:/^\+639\d{9}$/'],
        ], ['phone_number.regex' => 'Enter the mobile number as +639XXXXXXXXX.']);

        $application = TodaApplication::where('reference', strtoupper(trim($data['reference'])))
            ->where('phone_number', $data['phone_number'])
            ->first();

        return view('toda-application.status', ['application' => $application, 'searched' => true]);
    }
}
