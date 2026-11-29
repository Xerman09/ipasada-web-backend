<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Jobs\CheckTodaApplicationDocumentsJob;
use App\Models\Toda;
use App\Models\TodaApplication;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;

/**
 * TODA self-registration: a president applies from the public form, an admin approves or rejects.
 * Approval creates the TODA and the president's portal account in one transaction.
 */
class TodaApplicationService
{
    public const LINK_TTL_SECONDS = 300;

    public function __construct(private ActivityLoggerService $logger, private TodaDocumentCheckService $checks) {}

    /**
     * @param  array<string, mixed>  $data  validated form fields
     * @param  array<string, UploadedFile|null>  $files  keyed like TodaApplication::DOCUMENTS
     */
    public function submit(array $data, array $files, ?string $ip): TodaApplication
    {
        $application = new TodaApplication([
            ...$data,
            'reference' => $this->newReference(),
            'status' => 'PENDING',
            'consented_at' => now(),
            'ip_address' => $ip,
        ]);
        $application->id = (string) Str::uuid();

        $vault = Storage::disk('private_vault');
        foreach (TodaApplication::DOCUMENTS as $key => [$column]) {
            $file = $files[$key] ?? null;
            if (! $file) {
                continue; // an optional paper that was not sent
            }
            $path = "toda-applications/{$application->id}/{$key}-".Str::random(8).'.'.($file->guessExtension() ?: 'bin');
            $vault->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);
            $application->{$column} = $path;
        }

        $application->save();
        $this->logger->log('toda_application_submitted', $application, null, ['reference' => $application->reference, 'toda_name' => $application->toda_name]);

        // AI look over the papers for the reviewer, off the web request.
        if ($this->checks->queue($application)) {
            CheckTodaApplicationDocumentsJob::dispatch($application);
        }

        return $application;
    }

    /**
     * Creates the TODA (with the admin's final code, name, LGU and boundary) and the president's
     * TODA_PRESIDENT account, using the password they chose when applying.
     *
     * @param  array{name: string, code: string, lgu_municipality: string, boundary_points: array<int, array{0: float, 1: float}>}  $final
     */
    public function approve(TodaApplication $application, array $final, User $admin): Toda
    {
        if (! $application->isPending()) {
            throw ValidationException::withMessages(['application' => 'This application has already been reviewed.']);
        }
        if (User::where('phone_number', $application->phone_number)->exists()) {
            throw ValidationException::withMessages(['application' => "{$application->phone_number} already has an iPasada account. Reject this application, or change that account first."]);
        }

        $toda = DB::transaction(function () use ($application, $final, $admin) {
            $president = User::create([
                'full_name' => $application->president_name,
                'phone_number' => $application->phone_number,
                'email' => $application->email,
                // Already hashed; the hashed cast keeps a hashed value as is.
                'password' => $application->password,
                'role' => UserRole::TODA_PRESIDENT,
                'phone_verified_at' => now(),
                'is_active' => true,
            ]);

            $toda = Toda::create([
                'name' => $final['name'],
                'code' => strtoupper($final['code']),
                'lgu_municipality' => $final['lgu_municipality'],
                'accreditation_number' => $application->accreditation_number,
                'accreditation_valid_until' => $application->accreditation_valid_until,
                'president_user_id' => $president->id,
                'boundary_polygon' => self::polygon($final['boundary_points']),
            ]);
            $president->update(['toda_id' => $toda->id]);

            $application->update([
                'status' => 'APPROVED',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
                'toda_id' => $toda->id,
                'president_user_id' => $president->id,
            ]);

            return $toda;
        });

        $this->logger->log('toda_application_approved', $application, ['status' => 'PENDING'], ['status' => 'APPROVED', 'toda_id' => $toda->id, 'code' => $toda->code]);

        return $toda;
    }

    public function reject(TodaApplication $application, string $reason, User $admin): void
    {
        if (! $application->isPending()) {
            throw ValidationException::withMessages(['application' => 'This application has already been reviewed.']);
        }

        $application->update(['status' => 'REJECTED', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'rejection_reason' => $reason]);
        $this->logger->log('toda_application_rejected', $application, ['status' => 'PENDING'], ['status' => 'REJECTED', 'reason' => $reason]);
    }

    /** A 5-minute link to one uploaded document, written to the audit trail. */
    public function documentLink(TodaApplication $application, string $document): string
    {
        [$column] = TodaApplication::DOCUMENTS[$document];
        abort_unless($application->{$column}, 404, 'This paper was not sent with the application.');
        $expiresAt = now()->addSeconds(self::LINK_TTL_SECONDS);

        $this->logger->log('toda_application_document_viewed', $application, null, ['document' => $document, 'link_expires_at' => $expiresAt->toIso8601String()]);

        return Storage::disk('private_vault')->temporaryUrl($application->{$column}, $expiresAt);
    }

    /**
     * Parses and checks map points ([[lat, lng], ...]) from a form's hidden JSON field.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public static function parseBoundary(?string $json, string $field = 'boundary'): array
    {
        $points = json_decode((string) $json, true);
        if (! is_array($points) || count($points) < 3) {
            throw ValidationException::withMessages([$field => 'Click at least three points on the map to draw the area your TODA serves.']);
        }
        if (count($points) > 200) {
            throw ValidationException::withMessages([$field => 'Use fewer than 200 points for the area.']);
        }
        foreach ($points as $p) {
            // Roughly the Philippines, so a slip of the map does not create a TODA elsewhere.
            if (! is_array($p) || count($p) !== 2 || ! is_numeric($p[0]) || ! is_numeric($p[1])
                || $p[0] < 4 || $p[0] > 22 || $p[1] < 116 || $p[1] > 127) {
                throw ValidationException::withMessages([$field => 'The area must be drawn on the map within the Philippines.']);
            }
        }

        return array_map(fn ($p) => [round((float) $p[0], 7), round((float) $p[1], 7)], $points);
    }

    /** @param  array<int, array{0: float, 1: float}>  $points */
    public static function polygon(array $points): Polygon
    {
        $ring = array_map(fn ($p) => new Point((float) $p[0], (float) $p[1], 4326), $points);
        $ring[] = $ring[0]; // close the ring

        return new Polygon([new LineString($ring, 4326)], 4326);
    }

    private function newReference(): string
    {
        do {
            // No 0/O or 1/I, so it can be read out over the phone.
            $reference = 'TA-'.collect(range(1, 6))->map(fn () => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'[random_int(0, 31)])->implode('');
        } while (TodaApplication::where('reference', $reference)->exists());

        return $reference;
    }
}
