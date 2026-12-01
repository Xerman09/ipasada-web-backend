<?php

namespace Database\Seeders;

use App\Models\HelpArticle;
use App\Models\LegalDocument;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Starts the Help center and legal texts from what the apps ship with (data/*.json, exported
 * from iTrikeMobile), so nothing changes for users until an admin edits it. Only fills empty tables.
 */
class ContentSeeder extends Seeder
{
    public function run(): void
    {
        if (! HelpArticle::exists()) {
            foreach (json_decode(file_get_contents(__DIR__.'/data/help_articles.json'), true) as $a) {
                HelpArticle::create([...$a, 'is_published' => true]);
            }
        }

        if (! LegalDocument::exists()) {
            foreach (json_decode(file_get_contents(__DIR__.'/data/legal_documents.json'), true) as $d) {
                LegalDocument::create([
                    'doc' => $d['doc'], 'version' => $d['version'], 'title' => $d['title'],
                    'effective_on' => Carbon::createFromFormat('j F Y', $d['effective'])->toDateString(),
                    'intro' => $d['intro'], 'sections' => $d['sections'],
                    'status' => 'PUBLISHED', 'requires_reaccept' => false, 'published_at' => now(),
                    'change_summary' => 'Version the apps shipped with.',
                ]);
            }
        }
    }
}
