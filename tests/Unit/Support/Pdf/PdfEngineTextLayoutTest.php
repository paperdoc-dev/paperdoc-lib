<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\PdfEngine;
use Paperdoc\Support\Text\Bidi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a text becomes between the caller and the page: lines, spaces,
 * direction, justification.
 */
class PdfEngineTextLayoutTest extends TestCase
{
    private ?string $fontFile = null;

    protected function tearDown(): void
    {
        if ($this->fontFile !== null) {
            unlink($this->fontFile);
            $this->fontFile = null;
        }
    }

    /* -------------------------------------------------------------
     | Line breaks, tabs, indentation
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function multiLineTexts(): iterable
    {
        yield 'LF, CR LF and CR' => ["ACME\n12 rue de la Paix\r\n75002 Paris\rFrance", ['ACME', '12 rue de la Paix', '75002 Paris', 'France']];
        yield 'Unicode line separator' => ["one\u{2028}two", ['one', 'two']];
        yield 'empty line kept' => ["one\n\ntwo", ['one', '', 'two']];
        yield 'final break ends the last line' => ["one\n", ['one']];
        yield 'final empty line' => ["one\n\n", ['one', '']];
        yield 'a lone break is one line' => ["\n", ['']];
        yield 'empty text is one line' => ['', ['']];
        yield 'indentation after a break' => ["def f(x):\n    if x:\n\treturn 1", ['def f(x):', '    if x:', '    return 1']];
        yield 'blank line of spaces' => ["a\n   \nb", ['a', '', 'b']];
        // The space between two runs of a sentence, not an indentation.
        yield 'leading space of a run' => [' world', ['world']];
        yield 'tab inside a line' => ["a\tb", ['a    b']];
        yield 'inner spaces kept' => ['a  b', ['a  b']];
        yield 'invalid UTF-8' => ["caf\xE9\nnoir", ["caf\xE9", 'noir']];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('multiLineTexts')]
    public function test_wrap_text_follows_the_line_breaks_of_the_text(string $text, array $lines): void
    {
        $this->assertSame($lines, (new PdfEngine())->wrapText($text, 'Courier', 10, 400));
    }

    public function test_each_line_of_the_text_gets_its_own_baseline(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);

        $height = $engine->writeWrappedText("first\nsecond\n    third", 'Courier', 10, lineSpacing: 1.0);

        $this->assertSame(30.0, $height);
        $this->assertSame(
            [[801.89, 'first'], [791.89, 'second'], [781.89, '    third']],
            array_map(static fn (array $line): array => [$line[1], $line[2]], $this->shownLines($engine)),
        );
    }

    public function test_leading_spaces_can_be_kept_for_source_code(): void
    {
        $engine = new PdfEngine();
        $engine->setKeepLeadingSpaces(true);
        $this->assertSame(['        return 1'], $engine->wrapText("\t\treturn 1", 'Courier', 10, 400));

        // 4 + 6 characters of 6 points: the second word does not fit, and
        // the continuation line has the whole width.
        $this->assertSame(
            ['    return', 'something'],
            $engine->wrapText('    return something', 'Courier', 10, 65),
        );

        // An indentation wider than the line would leave no room at all.
        $this->assertSame(['word'], $engine->wrapText('              word', 'Courier', 10, 40));

        $engine->setKeepLeadingSpaces(false);
        $this->assertSame(['return 1'], $engine->wrapText("\t\treturn 1", 'Courier', 10, 400));
    }

    public function test_the_first_line_budget_only_applies_to_the_first_line(): void
    {
        $lines = (new PdfEngine())->wrapText("aaaa bbbb\ncccc dddd", 'Courier', 10, 60, 0.0, 30.0);

        $this->assertSame(['aaaa', 'bbbb', 'cccc dddd'], $lines);
    }

    /**
     * Control codes select no glyph: the words around them are glued.
     */
    public function test_no_control_code_reaches_a_show_operator(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->writeText("a\nb\tc\x01d");
        $engine->writeTextAt("a\r\nb", 'Helvetica', 10, 50, 50);
        $engine->drawWatermarkText("a\nb", 'Helvetica', 10, '#000', 0.5, 0);

        $this->assertSame(['a b    cd', 'a b', 'a b'], array_column($this->shownLines($engine), 2));
        $this->assertSame(
            $engine->measureTextWidth('a b', 'Helvetica', 10),
            $engine->measureTextWidth("a\nb", 'Helvetica', 10),
        );
    }

    /* -------------------------------------------------------------
     | Width
     |------------------------------------------------------------- */

    public function test_the_default_width_ends_at_the_right_margin_wherever_the_text_starts(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $text = str_repeat('word ', 200);

        foreach ([0.0, 58.0, 160.0, 400.0] as $x) {
            $engine->writeWrappedText($text, x: $x);
        }

        foreach ($this->shownLines($engine) as [$x, , $line]) {
            $this->assertLessThanOrEqual(555.28, $x + $engine->measureTextWidth($line, 'Helvetica', 12));
        }
    }

    public function test_the_default_width_is_relative_to_the_column(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->setColumns(2, 20);
        $right = $engine->getColumnOriginX() + $engine->getColumnWidth();

        $engine->writeWrappedText(str_repeat('word ', 60), x: $engine->getColumnOriginX() + 36);

        foreach ($this->shownLines($engine) as [$x, , $line]) {
            $this->assertSame(76.0, $x);
            $this->assertLessThanOrEqual($right, $x + $engine->measureTextWidth($line, 'Helvetica', 12));
        }
    }

    /**
     * `x` is a position on the page: the indent is what separates it from
     * the column the text starts in, whichever that is.
     */
    public function test_a_paragraph_keeps_its_indent_in_the_second_column(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->setColumns(2, 20);
        $first = $engine->getColumnOriginX();

        // From the first column into the second...
        $engine->moveCursorY($engine->getBottomMargin() + 20 - $engine->getCursorY());
        $engine->writeWrappedText(str_repeat('word ', 30), x: $first + 36);
        $second = $engine->getColumnOriginX();
        $this->assertGreaterThan($first, $second);

        // ... then from the start in the second.
        $engine->writeWrappedText(str_repeat('text ', 30), x: $second + 50);

        $origins = [];

        foreach ($this->shownLines($engine) as [$x, , $line]) {
            $column = $x < $second ? $first : $second;
            $origins[substr($line, 0, 4)][] = round($x - $column, 2);
            $this->assertLessThanOrEqual(
                $column + $engine->getColumnWidth(),
                $x + $engine->measureTextWidth($line, 'Helvetica', 12),
            );
        }

        $this->assertSame(['word' => [36.0], 'text' => [50.0]], array_map(
            static fn (array $indents): array => array_values(array_unique($indents)),
            $origins,
        ));
    }

    public function test_an_explicit_width_keeps_its_meaning(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->writeWrappedText('aaaa bbbb', 'Courier', 10, maxWidth: 54, x: 500);

        $this->assertCount(1, $this->shownLines($engine));
    }

    /* -------------------------------------------------------------
     | Characters without a glyph
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function standInTexts(): iterable
    {
        // What NumberFormatter prints for fr_FR.
        yield 'French amount' => ["1\u{202F}234\u{202F}567,50\u{A0}€", "1\u{A0}234\u{A0}567,50\u{A0}€"];
        yield 'thin spaces and minus sign' => ["temp\u{2009}:\u{2009}\u{2212}5°C", 'temp : -5°C'];
        yield 'non-breaking hyphen' => ["e\u{2011}mail", 'e-mail'];
        yield 'zero-width characters' => ["\u{FEFF}zero\u{200B}width\u{200E}", 'zerowidth'];
        yield 'soft hyphen' => ["co\u{AD}operation", 'cooperation'];
        yield 'missing glyphs stay visible' => ['π √', '? ?'];
    }

    #[DataProvider('standInTexts')]
    public function test_core_fonts_draw_and_measure_the_same_stand_in(string $text, string $drawn): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->writeText($text);

        $this->assertSame($drawn, $this->shownLines($engine)[0][2]);
        $this->assertSame(
            $engine->measureTextWidth($drawn, 'Helvetica', 12, 0.5),
            $engine->measureTextWidth($text, 'Helvetica', 12, 0.5),
        );
    }

    public function test_embedded_fonts_draw_no_glyph_for_invisible_characters(): void
    {
        $text = "co\u{AD}op \u{FEFF}zero\u{200B}width\u{200D}\u{FE0F}";
        $engine = $this->engineWithFont($text);
        $engine->writeText($text, 'Synth');

        $this->assertSame('coop zerowidth', $this->shownLines($engine)[0][2]);
        $this->assertSame(
            $engine->measureTextWidth('coop zerowidth', 'Synth', 12, 0.5),
            $engine->measureTextWidth($text, 'Synth', 12, 0.5),
        );
    }

    public function test_measuring_does_not_depend_on_the_substitute_of_the_application(): void
    {
        $engine = new PdfEngine();
        $expected = $engine->measureTextWidth('π?', 'Helvetica', 12);
        $previous = mb_substitute_character();

        try {
            mb_substitute_character('none');
            $this->assertSame($expected, $engine->measureTextWidth('π?', 'Helvetica', 12));
        } finally {
            mb_substitute_character($previous);
        }
    }

    /* -------------------------------------------------------------
     | Justification
     |------------------------------------------------------------- */

    public function test_justified_lines_of_an_embedded_font_end_at_the_right_edge(): void
    {
        $text = 'lorem ipsum dolor sit amet elit sed do eiusmod tempor nulla ut labore et dolore magna';
        $engine = $this->engineWithFont($text);
        $engine->beginLink('https://example.org/');
        $engine->writeWrappedText($text, 'Synth', 10, maxWidth: 200, align: 'justify');
        $engine->endLink();

        $lines = $this->shownLines($engine);
        $this->assertGreaterThan(2, count($lines));
        $last = array_pop($lines);

        foreach ($lines as $line) {
            $this->assertEqualsWithDelta(240.0, $line[0] + $line[3], 0.02, $line[2]);
        }

        // The last line is not stretched, and its link box fits the text.
        $this->assertEqualsWithDelta($engine->measureTextWidth($last[2], 'Synth', 10), $last[3], 0.001);
        $this->assertSame($text, implode(' ', array_column([...$lines, $last], 2)));

        $pdf = $engine->output();
        $this->assertStringNotContainsString(' Tw', $pdf);
        $this->assertStringContainsString(sprintf('/Rect [40.00 %.2F 240.00 ', $lines[0][1] - 2.0), $pdf);
    }

    public function test_core_fonts_keep_the_word_spacing_operator(): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->writeWrappedText(str_repeat('lorem ipsum dolor ', 12), align: 'justify');

        $content = PdfEngineFixtures::pageContent($engine->output());

        $this->assertMatchesRegularExpression('/^\d+\.\d{3} Tw$/m', $content);
        $this->assertStringNotContainsString('TJ', $content);
    }

    public function test_a_line_that_ends_with_a_line_break_is_not_stretched(): void
    {
        // 20 characters of 6 points: 120 of the 130 points available.
        $line = 'aaaa bbbb cccc ddddd';

        foreach (["{$line}\nend", "{$line} eeeeeee"] as $index => $text) {
            foreach (['writeWrappedText', 'writeWrappedTextAt'] as $method) {
                $engine = new PdfEngine();
                $engine->setCompression(false);

                if ($method === 'writeWrappedText') {
                    $engine->writeWrappedText($text, 'Courier', 10, maxWidth: 130, align: 'justify');
                } else {
                    $engine->writeWrappedTextAt($text, 'Courier', 10, 40, 40, 130, align: 'justify');
                }

                $content = PdfEngineFixtures::pageContent($engine->output());

                // Only the line cut for lack of room is stretched.
                $this->assertSame($index, preg_match_all('/^\d+\.\d{3} Tw$/m', $content), "{$method} {$index}");
            }
        }
    }

    public function test_spaces_at_the_end_of_a_justified_line_take_no_share(): void
    {
        $text = 'aaaa bbbb cccc  dddddddddd';
        $engine = $this->engineWithFont($text);
        $engine->writeWrappedText($text, 'Synth', 10, maxWidth: 90, align: 'justify');

        [$line] = $this->shownLines($engine);

        $this->assertSame('aaaa bbbb cccc', $line[2]);
        $this->assertEqualsWithDelta(130.0, $line[0] + $line[3], 0.02);
    }

    /**
     * The space of a short line is shared between the glyphs drawn: an
     * invisible character has none.
     */
    public function test_invisible_characters_take_no_share_of_the_letter_spacing(): void
    {
        $text = "aa\u{AD}aa b\u{200B}b\u{AD}bb cc\u{2060}cc dddddddddd";
        $engine = $this->engineWithFont($text);
        $engine->writeWrappedText($text, 'Synth', 10, maxWidth: 90, align: 'justify');

        [$line] = $this->shownLines($engine);

        $this->assertSame('aaaa bbbb cccc', $line[2]);
        $this->assertStringContainsString(' Tc', PdfEngineFixtures::pageContent($engine->output()));
        $this->assertEqualsWithDelta(130.0, $line[0] + $line[3], 0.02);
    }

    /* -------------------------------------------------------------
     | Direction
     |------------------------------------------------------------- */

    /**
     * The second line starts with a Latin word: taken alone it would be a
     * left-to-right paragraph.
     */
    public function test_every_line_follows_the_direction_of_its_paragraph(): void
    {
        $text = 'זהו מסמך בפורמט PDF תקני לחלוטין';

        foreach (['writeWrappedText', 'writeWrappedTextAt'] as $method) {
            $engine = $this->engineWithFont($text);

            if ($method === 'writeWrappedText') {
                $engine->writeWrappedText($text, 'Synth', 10, maxWidth: 90);
            } else {
                $engine->writeWrappedTextAt($text, 'Synth', 10, 40, 40, 90);
            }

            $this->assertSame(
                [Bidi::reorder('זהו מסמך בפורמט', true), 'ןיטולחל ינקת PDF'],
                array_column($this->shownLines($engine), 2),
                $method,
            );
        }

        $text = 'International שלום is a word';
        $engine = $this->engineWithFont($text);
        $engine->writeWrappedText($text, 'Synth', 10, maxWidth: 90);
        $this->assertSame(['International', 'םולש is a word'], array_column($this->shownLines($engine), 2));
    }

    public function test_the_caller_can_impose_the_direction_of_the_paragraph(): void
    {
        $cell = 'שלום HTML ברוך XML';
        $line = 'HTML ברוך XML';

        $engine = $this->engineWithFont($cell);
        $engine->setParagraphDirection(Bidi::paragraphDirection($cell));
        $engine->writeTextAt($line, 'Synth', 10, 40, 100);
        $engine->writeText($line, 'Synth', 10);
        $engine->writeWrappedText($line, 'Synth', 10);
        $engine->writeWrappedTextAt($line, 'Synth', 10, 40, 40, 400);
        $engine->setParagraphDirection(null);
        $engine->writeTextAt($line, 'Synth', 10, 40, 100);

        $this->assertSame(
            ['XML ךורב HTML', 'XML ךורב HTML', 'XML ךורב HTML', 'XML ךורב HTML', 'HTML ךורב XML'],
            array_column($this->shownLines($engine), 2),
        );
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    private function engineWithFont(string $text): PdfEngine
    {
        $this->fontFile ??= (string) tempnam(sys_get_temp_dir(), 'paperdoc_font_');
        file_put_contents($this->fontFile, PdfEngineFixtures::fontFor($text));

        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->registerTrueTypeFont('Synth', $this->fontFile);

        return $engine;
    }

    /**
     * What the page shows, one entry per show operator: x, y, text (UTF-8,
     * in the order drawn) and advance width — of an embedded font only.
     *
     * @return list<array{float, float, string, float}>
     */
    private function shownLines(PdfEngine $engine): array
    {
        $pdf = $engine->output();
        $characters = PdfEngineFixtures::toUnicode($pdf);
        $number = '(-?\d+\.\d+)';
        $lines = [];

        preg_match_all(
            "/^\S+ {$number} Tf\n(?:{$number} Tw\n)?(?:{$number} Tc\n)?{$number} {$number} Td\n(.*?) (?:Tj|TJ)$/ms",
            PdfEngineFixtures::pageContent($pdf),
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as [, $size, , $tc, $x, $y, $operand]) {
            if ($operand[0] === '(') {
                $text = str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], substr($operand, 1, -1));
                $lines[] = [(float) $x, (float) $y, mb_convert_encoding($text, 'UTF-8', 'Windows-1252'), 0.0];

                continue;
            }

            preg_match_all('/<([0-9A-F]*)>|-?\d+\.\d+/', $operand, $items, PREG_SET_ORDER);
            $text = '';
            $width = 0.0;

            foreach ($items as $item) {
                if (! isset($item[1])) {
                    $width -= (float) $item[0] * (float) $size / 1000;

                    continue;
                }

                foreach (str_split($item[1], 4) as $code) {
                    $text .= $characters[$code];
                    // The advances PdfEngineFixtures::fontFor() gives.
                    $width += ($characters[$code] === ' ' ? 250 : 600) * (float) $size / 1000 + (float) $tc;
                }
            }

            $lines[] = [(float) $x, (float) $y, $text, $width - (float) $tc];
        }

        return $lines;
    }
}
