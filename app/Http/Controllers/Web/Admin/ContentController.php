<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\HelpArticle;
use App\Models\LegalDocument;
use App\Models\UserConsent;
use App\Services\ActivityLoggerService;
use App\Services\LegalContentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Help center FAQs and Terms / Privacy Policy versions, edited without an app release. */
class ContentController extends Controller
{
    public function __construct(private ActivityLoggerService $logger, private LegalContentService $legal) {}

    /* ---------- Help center ---------- */

    public function faqs(Request $request): View
    {
        $app = array_key_exists((string) $request->query('app'), HelpArticle::APPS) ? $request->query('app') : 'PASSENGER';

        return view('admin.content.faqs', [
            'app' => $app,
            'articles' => HelpArticle::whereIn('app', [$app, 'BOTH'])->orderBy('sort_order')->orderBy('created_at')->get(),
        ]);
    }

    public function storeFaq(Request $request): RedirectResponse
    {
        $article = HelpArticle::create([...$this->validateFaq($request), 'updated_by' => $request->user()->id]);
        $this->logger->log('help_article_created', $article);

        return back()->with('status', 'Question added. The apps show it the next time Help opens.');
    }

    public function updateFaq(Request $request, HelpArticle $article): RedirectResponse
    {
        $old = $article->only(['question', 'answer', 'app', 'sort_order', 'is_published']);
        $article->update([...$this->validateFaq($request), 'updated_by' => $request->user()->id]);
        $this->logger->log('help_article_updated', $article, $old, $article->only(array_keys($old)));

        return back()->with('status', 'Saved.');
    }

    public function destroyFaq(HelpArticle $article): RedirectResponse
    {
        $article->delete();
        $this->logger->log('help_article_deleted', null, ['question' => $article->question], null);

        return back()->with('status', 'Question removed.');
    }

    private function validateFaq(Request $request): array
    {
        $data = $request->validate([
            'app' => ['required', Rule::in(array_keys(HelpArticle::APPS))],
            'question' => ['required', 'string', 'max:200'],
            'answer' => ['required', 'string', 'max:2000'],
            'sort_order' => ['required', 'integer', 'between:0,9999'],
        ]);

        return [...$data, 'is_published' => $request->boolean('is_published')];
    }

    /* ---------- Terms and Privacy Policy ---------- */

    public function legal(Request $request): View
    {
        $doc = array_key_exists((string) $request->query('doc'), LegalDocument::DOCS) ? $request->query('doc') : 'TERMS_OF_SERVICE';
        $versions = LegalDocument::with('publisher:id,full_name')->where('doc', $doc)->latest('created_at')->get();
        $current = $versions->firstWhere('status', 'PUBLISHED');

        return view('admin.content.legal', [
            'doc' => $doc,
            'versions' => $versions,
            'current' => $current,
            'draft' => $versions->firstWhere('status', 'DRAFT'),
            'accepted' => $current ? UserConsent::where('consent_type', $doc)->where('policy_version', $current->version)->distinct('user_id')->count('user_id') : 0,
        ]);
    }

    /** Creates or updates the one draft of a document (starting from the published text). */
    public function saveDraft(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'doc' => ['required', Rule::in(array_keys(LegalDocument::DOCS))],
            'version' => ['required', 'string', 'max:20', 'regex:/^\d+(\.\d+){0,2}$/'],
            'effective_on' => ['required', 'date'],
            'intro' => ['required', 'string', 'max:3000'],
            'sections_text' => ['required', 'string', 'max:60000'],
            'change_summary' => ['required', 'string', 'max:500'],
        ], ['version.regex' => 'Use a number like 1.2 or 2.0.']);

        $draft = LegalDocument::where('doc', $data['doc'])->where('status', 'DRAFT')->first();
        $taken = LegalDocument::where('doc', $data['doc'])->where('version', $data['version'])->when($draft, fn ($q) => $q->whereKeyNot($draft->id))->exists();
        if ($taken) {
            return back()->withInput()->withErrors(['version' => 'That version number is already used. Pick a new one.']);
        }
        $sections = LegalDocument::parseSections($data['sections_text']);
        if (! $sections || collect($sections)->contains(fn ($s) => $s['heading'] === '' || ! $s['body'])) {
            return back()->withInput()->withErrors(['sections_text' => 'Start each section with a "## " heading line, and give it at least one paragraph.']);
        }

        $values = [
            'version' => $data['version'], 'effective_on' => $data['effective_on'], 'intro' => $data['intro'], 'sections' => $sections,
            'change_summary' => $data['change_summary'], 'title' => LegalDocument::DOCS[$data['doc']],
        ];
        $draft ? $draft->update($values) : $draft = LegalDocument::create([...$values, 'doc' => $data['doc'], 'status' => 'DRAFT', 'created_by' => $request->user()->id]);
        $this->logger->log('legal_document_draft_saved', $draft, null, ['version' => $draft->version]);

        return redirect()->route('admin.content.legal', ['doc' => $data['doc']])->with('status', 'Draft saved. Nothing changes for users until you publish it.');
    }

    public function publish(Request $request, LegalDocument $document): RedirectResponse
    {
        $request->validate(['confirm_version' => ['required', 'in:'.$document->version]], ['confirm_version.in' => 'Type the version number to confirm.', 'confirm_version.required' => 'Type the version number to confirm.']);
        try {
            $this->legal->publish($document, $request->user(), $request->boolean('requires_reaccept'));
        } catch (\DomainException $e) {
            return back()->withErrors(['publish' => $e->getMessage()]);
        }

        return back()->with('status', 'Version '.$document->version.' is live.'.($request->boolean('requires_reaccept') ? ' Signed-in users are asked to accept it the next time they open the app.' : ''));
    }

    public function discardDraft(LegalDocument $document): RedirectResponse
    {
        abort_unless($document->status === 'DRAFT', 409);
        $document->delete();

        return back()->with('status', 'Draft discarded.');
    }
}
