<?php

namespace App\Contracts;

use App\Exceptions\DocumentVerifierException;

/**
 * Looks over the papers of a TODA application and reports signs that one was edited, is not
 * the kind of paper asked for, or does not match the form. An aid for the admin: it cannot
 * prove a paper is genuine, and it never approves or rejects.
 *
 * Two ways to run it: verify() answers now (an admin is waiting); submitBatch() + collectBatch()
 * go through the Message Batches API at half price when nobody is waiting.
 *
 * Result shape:
 * array{
 *     overall_risk: 'LOW'|'MEDIUM'|'HIGH',
 *     summary: string,
 *     documents: list<array{key: string, looks_like: string, is_expected_type: bool, readable: bool, risk: 'LOW'|'MEDIUM'|'HIGH', tampering_signs: list<string>, mismatches: list<string>, notes: string}>,
 *     cross_checks: list<string>,
 *     model: string,
 *     usage: array{input_tokens: int, output_tokens: int}
 * }
 */
interface DocumentVerifier
{
    /**
     * @param  array<string, mixed>  $claims  what the applicant typed in the form
     * @param  list<array{key: string, label: string, media_type: string, bytes: string}>  $documents
     * @return array<string, mixed> see the result shape above
     *
     * @throws DocumentVerifierException when the AI service cannot be reached or gives no usable answer.
     */
    public function verify(array $claims, array $documents): array;

    /**
     * Queues the same check as one Message Batches request.
     *
     * @param  array<string, mixed>  $claims
     * @param  list<array{key: string, label: string, media_type: string, bytes: string}>  $documents
     * @return string the batch id
     *
     * @throws DocumentVerifierException
     */
    public function submitBatch(string $customId, array $claims, array $documents): string;

    /**
     * @return array<string, mixed>|null the result once the batch has ended, null while it is still running
     *
     * @throws DocumentVerifierException when the request errored or expired
     */
    public function collectBatch(string $batchId): ?array;

    /** Best effort: requests not yet processed are not billed. */
    public function cancelBatch(string $batchId): void;
}
