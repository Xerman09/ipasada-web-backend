<?php

namespace App\Services\DocumentCheck;

use App\Contracts\DocumentVerifier;

/**
 * Test double: no AI is called. Flags the first paper HIGH when the form's TODA name contains
 * "FAKE", so tests can exercise both outcomes. Batches "end" on the first collect.
 * Only bound in the testing environment.
 */
class FakeDocumentVerifier implements DocumentVerifier
{
    /** @var array<string, array<string, mixed>> results waiting in fake batches */
    public static array $batches = [];

    /** @var list<string> */
    public static array $canceled = [];

    public function verify(array $claims, array $documents): array
    {
        $high = str_contains(strtoupper((string) ($claims['toda_name'] ?? '')), 'FAKE');

        return [
            'overall_risk' => $high ? 'HIGH' : 'LOW',
            'summary' => $high ? 'Test check: the accreditation looks edited.' : 'Test check: nothing notable seen.',
            'documents' => array_map(fn ($d, $i) => [
                'key' => $d['key'],
                'looks_like' => $d['label'],
                'is_expected_type' => true,
                'readable' => true,
                'risk' => $high && $i === 0 ? 'HIGH' : 'LOW',
                'tampering_signs' => $high && $i === 0 ? ['The validity date is in a different font from the rest of the page.'] : [],
                'mismatches' => [],
                'instructions_found' => [],
                'notes' => '',
            ], $documents, array_keys($documents)),
            'cross_checks' => [],
            'model' => 'fake',
            'usage' => ['input_tokens' => 1000 * count($documents), 'output_tokens' => 400],
        ];
    }

    public function submitBatch(string $customId, array $claims, array $documents): string
    {
        $id = 'fakebatch_'.$customId;
        self::$batches[$id] = $this->verify($claims, $documents);

        return $id;
    }

    public function collectBatch(string $batchId): ?array
    {
        return self::$batches[$batchId] ?? null;
    }

    public function cancelBatch(string $batchId): void
    {
        self::$canceled[] = $batchId;
        unset(self::$batches[$batchId]);
    }
}
