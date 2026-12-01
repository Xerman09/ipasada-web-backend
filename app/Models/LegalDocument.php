<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A version of the Terms of Service or the Privacy Policy (draft, published or retired). */
class LegalDocument extends Model
{
    use HasUuids;

    public const DOCS = ['TERMS_OF_SERVICE' => 'Terms of Service', 'PRIVACY_POLICY' => 'Privacy Policy'];

    /** URL slug used by the apps. */
    public const SLUGS = ['terms' => 'TERMS_OF_SERVICE', 'privacy' => 'PRIVACY_POLICY'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sections' => 'array', 'effective_on' => 'date', 'published_at' => 'datetime', 'requires_reaccept' => 'boolean'];
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** As the apps render it (same shape as the bundled LegalDocument in @itrike/shared). */
    public function toApi(): array
    {
        return [
            'id' => array_search($this->doc, self::SLUGS, true),
            'title' => $this->title,
            'version' => $this->version,
            'effective' => $this->effective_on->format('j F Y'),
            'intro' => $this->intro,
            'sections' => $this->sections,
            'requires_reaccept' => $this->requires_reaccept,
            'change_summary' => $this->change_summary,
        ];
    }

    /** Sections as the editor's plain text: "## Heading" lines, then one paragraph per line. */
    public function sectionsText(): string
    {
        return collect($this->sections)->map(fn ($s) => '## '.$s['heading']."\n".implode("\n", $s['body']))->implode("\n\n");
    }

    /** @return list<array{heading: string, body: list<string>}> */
    public static function parseSections(string $text): array
    {
        $sections = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '## ')) {
                $sections[] = ['heading' => trim(substr($line, 3)), 'body' => []];
            } elseif ($sections) {
                $sections[array_key_last($sections)]['body'][] = $line;
            } else {
                $sections[] = ['heading' => '', 'body' => [$line]];
            }
        }

        return $sections;
    }
}
