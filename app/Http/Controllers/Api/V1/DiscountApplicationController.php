<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DiscountApplication;
use App\Services\ActivityLoggerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Account → Fare discount in the passenger app: send a senior, PWD or student ID for checking.
 * Admins review it in the portal (Admin\DiscountReviewController).
 */
class DiscountApplicationController extends Controller
{
    public function __construct(private readonly ActivityLoggerService $logger) {}

    /** GET /me/discount: the discount in use (if any) and the latest request. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->status($request->user()));
    }

    /** POST /me/discount (multipart) {discount_type, id_number, id_expires_on?, id_image} */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'discount_type' => ['required', Rule::in(DiscountApplication::TYPES)],
            'id_number' => ['required', 'string', 'min:4', 'max:40'],
            'id_expires_on' => [Rule::requiredIf($request->input('discount_type') === 'STUDENT'), 'nullable', 'date_format:Y-m-d', 'after:today'],
            'id_image' => ['required', 'file', 'mimes:jpeg,jpg,png', 'max:10240'],
        ], [
            'id_expires_on.required' => 'Enter the date your student ID is valid until.',
            'id_expires_on.after' => 'This ID has expired. Send a current one.',
            'id_expires_on.date_format' => 'Use YYYY-MM-DD, for example 2027-06-30.',
        ]);

        if ($data['discount_type'] === 'SENIOR' && $user->birth_date && $user->birth_date->age < DiscountApplication::SENIOR_AGE) {
            throw ValidationException::withMessages(['discount_type' => 'The senior citizen discount is for passengers aged 60 and up. Check your birthday under My information.']);
        }

        $idNumber = preg_replace('/[^A-Za-z0-9]/', '', $data['id_number']);
        if (strlen($idNumber) < 4) {
            throw ValidationException::withMessages(['id_number' => 'Enter the ID number as printed on the card.']);
        }

        // Random, unguessable key in the private vault; the original file name is never kept.
        $file = $request->file('id_image');
        $key = "discount-ids/{$user->id}/".hash('sha256', (string) Str::uuid()).'.'.($file->guessExtension() ?: 'jpg');
        Storage::disk('private_vault')->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']);

        $application = DB::transaction(function () use ($user, $data, $idNumber, $key) {
            // A new request replaces one still waiting for review.
            DiscountApplication::where('user_id', $user->id)->where('status', 'PENDING')->get()->each->delete();

            return DiscountApplication::create([
                'user_id' => $user->id,
                'discount_type' => $data['discount_type'],
                'id_number_last4' => strtoupper(substr($idNumber, -4)),
                'id_expires_on' => $data['id_expires_on'] ?? null,
                'file_path' => $key,
                'status' => 'PENDING',
            ]);
        });
        $this->logger->log('discount_application_submitted', $application, null, ['discount_type' => $application->discount_type]);

        return response()->json(['message' => 'Sent. We’ll check your ID, usually within a day.', ...$this->status($user)], 201);
    }

    private function status($user): array
    {
        $profile = $user->passengerProfile;
        $active = $profile && $profile->discount_id_verified && $profile->discount_type !== 'NONE'
            && (! $profile->discount_expires_on || ! $profile->discount_expires_on->isPast());

        return [
            'active' => $active ? [
                'discount_type' => $profile->discount_type,
                'expires_on' => $profile->discount_expires_on?->format('Y-m-d'),
            ] : null,
            'latest_application' => DiscountApplication::where('user_id', $user->id)->latest()->first()?->toApi(),
        ];
    }
}
