<?php

namespace Tests\Feature;

use App\Models\DiscountApplication;
use App\Models\RideCheck;
use App\Models\User;
use App\Models\VehicleCareItem;
use App\Services\DriverComplianceService;
use App\Support\Text;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Phase 34.4: push and SMS text in the person's saved language. */
class PushTextTest extends TestCase
{
    /** Placeholder values that are translated when they are known English lines. */
    private const VALUES = ['the drop-off', 'today', 'tomorrow', 'Your TODA', 'Just checking in.', 'Your contact', 'An iTrike user'];

    public function test_every_push_and_sms_line_has_filipino(): void
    {
        $fil = Text::lines('fil');
        $missing = [];
        foreach ($this->englishLines() as $line => $where) {
            if (! isset($fil[$line])) {
                $missing[] = "{$where}: {$line}";
            } elseif ($this->placeholders($fil[$line]) !== $this->placeholders($line)) {
                $missing[] = "{$where}: placeholders differ in Filipino for: {$line}";
            }
        }

        $this->assertSame([], $missing, "Add these to lang/fil.json:\n".implode("\n", $missing));
    }

    public function test_the_scan_finds_the_messages(): void
    {
        $lines = $this->englishLines();

        $this->assertArrayHasKey('Your {label} expires in {days} days', $lines);
        $this->assertArrayHasKey('{label} is due in {km} km.', $lines);        // via Text::msg
        $this->assertArrayNotHasKey('PABILI', $lines);                          // a comparison, not text
        $this->assertArrayNotHasKey('M j, Y', $lines);                          // a date format inside the vars
    }

    public function test_text_follows_the_saved_locale_and_falls_back_to_english(): void
    {
        $fil = new User(['locale' => 'fil']);

        $this->assertSame('Nakakuha ka ng bonus', Text::for($fil, 'Bonus earned'));
        $this->assertSame('Bonus earned', Text::for(new User(['locale' => 'en']), 'Bonus earned'));
        $this->assertSame('Bonus earned', Text::for(new User(['locale' => 'ceb']), 'Bonus earned'));   // until the native review
        $this->assertSame('Bonus earned', Text::for(null, 'Bonus earned'));
        $this->assertSame('Not a message yet', Text::for($fil, 'Not a message yet'));
    }

    public function test_placeholders_and_known_values_are_filled_in(): void
    {
        $fil = new User(['locale' => 'fil']);

        $this->assertSame(
            'Mag-e-expire ang iyong NBI clearance sa loob ng 7 araw',
            Text::for($fil, 'Your {label} expires in {days} days', ['label' => 'NBI clearance', 'days' => 7]),
        );
        // A known value (the document name) is translated; a name is left alone.
        $this->assertStringContainsString('lisensya', Text::for($fil, 'Your {label} expires in {days} days', ['label' => 'driver\'s license', 'days' => 7]));
        $this->assertSame(
            'Susunduin ka ni Juan bukas nang 3:00 PM.',
            Text::for($fil, '{name} will pick you up {when}.', ['name' => 'Juan', 'when' => Text::for($fil, '{day} at {time}', ['day' => 'tomorrow', 'time' => '3:00 PM'])]),
        );
    }

    /** @return array<string, string> English line => where it was found */
    private function englishLines(): array
    {
        $lines = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            foreach ($this->literalsIn($file->getContents()) as $line) {
                $lines[$line] ??= $file->getRelativePathname();
            }
        }
        $tables = array_merge(
            DriverComplianceService::LABELS,
            RideCheck::REASONS,
            VehicleCareItem::KINDS,
            array_map('strtolower', DiscountApplication::LABELS),
            self::VALUES,
        );
        foreach ($tables as $line) {
            $lines[$line] ??= 'placeholder value';
        }

        return $lines;
    }

    /**
     * String literals passed straight to Text::for() or Text::msg(), including both sides of a
     * ternary, but not array contents (the placeholder values) or the right side of a comparison.
     *
     * @return list<string>
     */
    private function literalsIn(string $php): array
    {
        $tokens = token_get_all($php);
        $found = [];
        $count = count($tokens);
        for ($i = 0; $i < $count - 3; $i++) {
            $isCall = is_array($tokens[$i]) && $tokens[$i][1] === 'Text' && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_DOUBLE_COLON;
            if (! $isCall || ! is_array($tokens[$i + 2]) || ! in_array($tokens[$i + 2][1], ['for', 'msg'], true) || $tokens[$i + 3] !== '(') {
                continue;
            }
            $depth = 0;
            $previous = null;
            for ($j = $i + 3; $j < $count; $j++) {
                $t = $tokens[$j];
                if (in_array($t, ['(', '[', '{'], true) || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif (in_array($t, [')', ']', '}'], true)) {
                    if (--$depth === 0) {
                        break;
                    }
                } elseif ($depth === 1 && is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && $t[1][0] === "'"
                    && ! in_array($previous, [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL], true)) {
                    $found[] = str_replace(["\\'", '\\\\'], ["'", '\\'], substr($t[1], 1, -1));
                }
                if (! (is_array($t) && $t[0] === T_WHITESPACE)) {
                    $previous = is_array($t) ? $t[0] : $t;
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function placeholders(string $text): array
    {
        preg_match_all('/\{(\w+)\}/', $text, $m);
        $names = array_unique($m[1]);
        sort($names);

        return $names;
    }
}
