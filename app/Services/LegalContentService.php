<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\AuthController;
use App\Models\LegalDocument;
use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Published Terms of Service and Privacy Policy versions, and who still has to accept them.
 * When no version is published yet (a fresh install), the versions in AuthController apply and
 * the apps show their bundled text.
 */
class LegalContentService
{
    public function __construct(private ActivityLoggerService $logger) {}

    public function current(string $doc): ?LegalDocument
    {
        return LegalDocument::where('doc', $doc)->where('status', 'PUBLISHED')->latest('published_at')->first();
    }

    public function currentVersion(string $doc): string
    {
        return $this->current($doc)?->version
            ?? ($doc === 'TERMS_OF_SERVICE' ? AuthController::TERMS_OF_SERVICE_VERSION : AuthController::PRIVACY_POLICY_VERSION);
    }

    public function publish(LegalDocument $draft, User $admin, bool $requiresReaccept): void
    {
        if ($draft->status !== 'DRAFT') {
            throw new \DomainException('Only a draft can be published.');
        }
        DB::transaction(function () use ($draft, $admin, $requiresReaccept) {
            LegalDocument::where('doc', $draft->doc)->where('status', 'PUBLISHED')->update(['status' => 'RETIRED']);
            $draft->update(['status' => 'PUBLISHED', 'requires_reaccept' => $requiresReaccept, 'published_at' => now(), 'published_by' => $admin->id]);
        });
        $this->logger->log('legal_document_published', $draft, null, ['doc' => $draft->doc, 'version' => $draft->version, 'requires_reaccept' => $requiresReaccept]);
    }

    /**
     * Documents the user must accept again: the latest version published with "ask again" that
     * the user has not accepted (they accepted neither it nor any version published after it).
     *
     * @return list<LegalDocument> the current version of each such document
     */
    public function pendingFor(User $user): array
    {
        $pending = [];
        foreach (array_keys(LegalDocument::DOCS) as $doc) {
            $gate = LegalDocument::where('doc', $doc)->whereIn('status', ['PUBLISHED', 'RETIRED'])->where('requires_reaccept', true)
                ->latest('published_at')->first();
            if (! $gate) {
                continue;
            }
            // The version that asked again, or any published after it (not one published the same second before it).
            $okVersions = LegalDocument::where('doc', $doc)->whereIn('status', ['PUBLISHED', 'RETIRED'])
                ->where(fn ($q) => $q->whereKey($gate->id)->orWhere('published_at', '>', $gate->published_at))->pluck('version');
            $accepted = UserConsent::where('user_id', $user->id)->where('consent_type', $doc)->whereIn('policy_version', $okVersions)->exists();
            if (! $accepted && ($current = $this->current($doc))) {
                $pending[] = $current;
            }
        }

        return $pending;
    }

    /** Records the user's acceptance of the current version of each document. */
    public function accept(User $user, array $docs, Request $request): void
    {
        foreach ($docs as $doc) {
            UserConsent::create([
                'user_id' => $user->id,
                'consent_type' => $doc,
                'policy_version' => $this->currentVersion($doc),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'consented_at' => now(),
            ]);
        }
    }
}
