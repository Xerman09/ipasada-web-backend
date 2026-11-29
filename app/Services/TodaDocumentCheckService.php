<?php

namespace App\Services;

use App\Contracts\DocumentVerifier;
use App\Exceptions\DocumentVerifierException;
use App\Models\TodaApplication;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Runs the AI document check on a TODA application and stores the result on it. The result
 * helps the admin; approval stays a human decision.
 *
 * Spending: one check per application. The automatic check goes through the Message Batches
 * API (half price, results usually within the hour); only "Run AI check" pays full price. A
 * daily cap stops a flood of applications from running up the bill, and a finished check is
 * never repeated, since the papers cannot change.
 */
class TodaDocumentCheckService
{
    /** Only these file types can be shown to the AI; others (spreadsheets) are skipped. */
    private const SUPPORTED = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];

    /** Papers worth checking for editing. The member list is long and not a forgery target. */
    private const CHECKED = ['accreditation', 'president_proof', 'president_id', 'registration'];

    /** Longer PDFs are skipped: every page is billed as text plus an image. */
    private const MAX_PDF_PAGES = 5;

    public function __construct(private ActivityLoggerService $logger) {}

    public static function enabled(): bool
    {
        return (bool) config('services.document_check.driver');
    }

    /** Marks a new application as waiting for a check. False when the check is off or the daily cap is reached. */
    public function queue(TodaApplication $application): bool
    {
        if (! self::enabled()) {
            $application->update(['ai_check_status' => 'SKIPPED', 'ai_error' => null]);

            return false;
        }

        $limit = (int) config('services.document_check.daily_limit');
        $today = TodaApplication::whereDate('created_at', today())->whereIn('ai_check_status', ['PENDING', 'DONE', 'FAILED'])->count();
        if ($limit > 0 && $today >= $limit) {
            $application->update(['ai_check_status' => 'SKIPPED', 'ai_error' => "Not checked automatically: today's limit of {$limit} AI checks was reached."]);

            return false;
        }

        $application->update(['ai_check_status' => 'PENDING', 'ai_error' => null]);

        return true;
    }

    /** The queued path: a half-price batch request, or a direct call when batching is turned off. */
    public function runQueued(TodaApplication $application): void
    {
        if (! config('services.document_check.batch')) {
            $this->run($application);

            return;
        }

        try {
            $batchId = app(DocumentVerifier::class)->submitBatch($application->id, $this->claims($application), $this->documents($application));
        } catch (DocumentVerifierException $e) {
            $this->fail($application, $e);

            return;
        }
        $application->update(['ai_check_status' => 'PENDING', 'ai_batch_id' => $batchId]);
    }

    /** The interactive path (the admin's button): full price, answers now. */
    public function run(TodaApplication $application): void
    {
        if (! self::enabled()) {
            $application->update(['ai_check_status' => 'SKIPPED']);

            return;
        }

        $verifier = app(DocumentVerifier::class);
        // Don't pay twice: drop a batch request that has not run yet.
        if ($application->ai_batch_id) {
            $verifier->cancelBatch($application->ai_batch_id);
        }
        $application->update(['ai_check_status' => 'PENDING', 'ai_error' => null, 'ai_batch_id' => null]);

        try {
            $result = $verifier->verify($this->claims($application), $this->documents($application));
        } catch (DocumentVerifierException $e) {
            $this->fail($application, $e);

            return;
        }

        $this->store($application, $result);
    }

    /** Scheduled every few minutes: saves the results of batch requests that have ended. */
    public function collect(): int
    {
        $collected = 0;
        $verifier = app(DocumentVerifier::class);

        TodaApplication::where('ai_check_status', 'PENDING')->whereNotNull('ai_batch_id')->each(function (TodaApplication $application) use ($verifier, &$collected) {
            try {
                $result = $verifier->collectBatch($application->ai_batch_id);
            } catch (DocumentVerifierException $e) {
                $this->fail($application, $e);

                return;
            }
            if ($result !== null) {
                $this->store($application, $result);
                $collected++;
            }
        });

        return $collected;
    }

    private function store(TodaApplication $application, array $result): void
    {
        $model = (string) ($result['model'] ?? '');
        $usage = $result['usage'] ?? [];
        $batch = (bool) $application->ai_batch_id;
        unset($result['model'], $result['usage']);
        $result['skipped'] = $this->skipped($application);

        $application->update([
            'ai_check_status' => 'DONE',
            'ai_risk' => $result['overall_risk'],
            'ai_findings' => $result,
            'ai_model' => mb_strimwidth($model, 0, 60),
            'ai_error' => null,
            'ai_input_tokens' => $usage['input_tokens'] ?? null,
            'ai_output_tokens' => $usage['output_tokens'] ?? null,
            'ai_checked_at' => now(),
        ]);
        $this->logger->log('toda_application_ai_checked', $application, null, [
            'risk' => $result['overall_risk'], 'model' => $model, 'batch' => $batch,
            'input_tokens' => $usage['input_tokens'] ?? null, 'output_tokens' => $usage['output_tokens'] ?? null,
        ]);
    }

    private function fail(TodaApplication $application, DocumentVerifierException $e): void
    {
        Log::warning('TODA application AI check failed', ['application' => $application->id, 'error' => $e->getPrevious()?->getMessage() ?? $e->getMessage()]);
        $application->update(['ai_check_status' => 'FAILED', 'ai_batch_id' => null, 'ai_error' => mb_strimwidth($e->getMessage(), 0, 300, '…'), 'ai_checked_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function claims(TodaApplication $a): array
    {
        return [
            'toda_name' => $a->toda_name,
            'city_or_municipality' => $a->lgu_municipality,
            'area_served' => $a->area_served,
            'member_count' => $a->member_count,
            'accreditation_number' => $a->accreditation_number,
            'accreditation_valid_until' => $a->accreditation_valid_until?->toDateString(),
            'registration_agency' => $a->registration_agency,
            'registration_number' => $a->registration_number,
            'president_name' => $a->president_name,
        ];
    }

    /**
     * The papers sent to the AI, in the shape the verifier takes.
     *
     * @return list<array{key: string, label: string, media_type: string, bytes: string}>
     */
    private function documents(TodaApplication $a): array
    {
        $documents = [];
        foreach ($this->papers($a) as $key => [$label, $type, $bytes, $skip]) {
            if ($skip === null) {
                $documents[] = ['key' => $key, 'label' => $label, 'media_type' => $type, 'bytes' => $bytes];
            }
        }
        if ($documents === []) {
            throw new DocumentVerifierException('None of the papers is an image or short PDF the AI can read.');
        }

        return $documents;
    }

    /** @return list<string> why some papers were not sent, for the admin */
    private function skipped(TodaApplication $a): array
    {
        $notes = [];
        foreach ($this->papers($a) as [$label, , , $skip]) {
            if ($skip !== null) {
                $notes[] = "{$label}: {$skip}";
            }
        }

        return $notes;
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string}> label, type, bytes, reason skipped */
    private function papers(TodaApplication $a): array
    {
        $vault = Storage::disk('private_vault');
        $papers = [];
        foreach (TodaApplication::DOCUMENTS as $key => [$column, $label]) {
            $path = $a->{$column};
            if (! in_array($key, self::CHECKED, true) || ! $path || ! $vault->exists($path)) {
                continue;
            }
            $bytes = $vault->get($path);
            $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
            $skip = match (true) {
                ! in_array($type, self::SUPPORTED, true) => 'not an image or PDF, so not checked',
                $type === 'application/pdf' && self::pdfPages($bytes) > self::MAX_PDF_PAGES => 'PDF longer than '.self::MAX_PDF_PAGES.' pages, so not checked',
                default => null,
            };
            $papers[$key] = [$label, $type, $bytes, $skip];
        }

        return $papers;
    }

    /** Rough page count from the PDF's page objects; good enough to spot a long file. */
    private static function pdfPages(string $bytes): int
    {
        return preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes);
    }
}
