<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HelpArticle;
use App\Models\LegalDocument;
use App\Services\LegalContentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Content edited in the portal: Help center FAQs and the published Terms and Privacy Policy, plus
 * the "accept the new version" step. The apps keep their bundled text as a fallback.
 */
class ContentController extends Controller
{
    public function __construct(private LegalContentService $legal) {}

    /** GET /content/faqs?app=passenger|driver (public) */
    public function faqs(Request $request): JsonResponse
    {
        $app = $request->query('app') === 'driver' ? 'DRIVER' : 'PASSENGER';

        return response()->json(['faqs' => HelpArticle::where('is_published', true)->whereIn('app', [$app, 'BOTH'])
            ->orderBy('sort_order')->orderBy('created_at')->get()->map(fn ($a) => ['id' => $a->id, 'q' => $a->question, 'a' => $a->answer])]);
    }

    /** GET /content/legal/{terms|privacy} (public): the published version. */
    public function legal(string $slug): JsonResponse
    {
        $doc = LegalDocument::SLUGS[$slug] ?? abort(404);
        $current = $this->legal->current($doc) ?? abort(404, 'No published version yet.');

        return response()->json(['document' => $current->toApi()]);
    }

    /** GET /me/consents/pending: documents changed since the user last accepted them. */
    public function pending(Request $request): JsonResponse
    {
        return response()->json(['pending' => array_map(fn (LegalDocument $d) => $d->toApi(), $this->legal->pendingFor($request->user()))]);
    }

    /** POST /me/consents/accept {docs: ["terms", "privacy"]} */
    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate(['docs' => ['required', 'array', 'min:1'], 'docs.*' => [Rule::in(array_keys(LegalDocument::SLUGS))]]);
        $this->legal->accept($request->user(), array_map(fn ($s) => LegalDocument::SLUGS[$s], array_unique($data['docs'])), $request);

        return response()->json(['message' => 'Thanks. Your acceptance was recorded.', 'pending' => array_map(fn ($d) => $d->toApi(), $this->legal->pendingFor($request->user()))]);
    }
}
