<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Document\Style\PdfProtection;
use Paperdoc\Support\Pdf\PdfEngine;
use Paperdoc\Support\Pdf\TrueTypeFont;
use Paperdoc\Support\Text\ArabicShaper;
use PHPUnit\Framework\TestCase;

/**
 * How fonts are written into the file.
 */
class PdfEngineFontTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
        $this->files = [];
    }

    /* -------------------------------------------------------------
     | ToUnicode
     |------------------------------------------------------------- */

    /**
     * Arial, among many, draws U+0020 and U+00A0 with one glyph, U+002D
     * and U+00AD with another: whichever came last named the code.
     */
    public function test_a_glyph_shared_by_two_characters_means_the_ordinary_one(): void
    {
        $font = PdfEngineFixtures::font([
            ['adv' => 500],
            ['cps' => [0x20, 0xA0], 'adv' => 250, 'outline' => false],
            ['cps' => [0x2D, 0x2010]],
            ['cps' => [0x61]],
            ['cps' => [0x1F600]],
        ]);
        $engine = $this->engineWith($font);
        $engine->writeText("a a-a", 'F');
        $engine->writeText("a\u{A0}a\u{2010}a", 'F');

        $pdf = $engine->output();

        // In drawing order: the glyph of "a", the space, the hyphen.
        $this->assertSame(['0001' => 'a', '0002' => ' ', '0003' => '-'], PdfEngineFixtures::toUnicode($pdf));
        $this->assertStringContainsString('3 beginbfchar', $pdf);
    }

    /**
     * The page holds the shaped letters in visual order; an extractor
     * reverses what the CMap gives and must find what was typed.
     */
    public function test_arabic_is_extracted_as_the_letters_that_were_typed(): void
    {
        $word = 'السلام';
        $engine = $this->engineWith(PdfEngineFixtures::fontFor(ArabicShaper::shape($word)));
        $engine->writeText($word, 'F');

        $pdf = $engine->output();
        $characters = PdfEngineFixtures::toUnicode($pdf);
        $this->assertSame(1, preg_match('/<([0-9A-F]+)> Tj/', PdfEngineFixtures::pageContent($pdf), $m));

        $visual = implode('', array_map(static fn (string $code): string => $characters[$code], str_split($m[1], 4)));

        $this->assertSame($word, implode('', array_reverse(mb_str_split($visual))));
    }

    /* -------------------------------------------------------------
     | Font program
     |------------------------------------------------------------- */

    public function test_the_font_program_is_compressed_like_the_page(): void
    {
        foreach ([PdfEngineFixtures::fontFor('abc '), PdfEngineFixtures::fontFor('abc ', [], ['cff' => str_repeat('outlines', 99)])] as $font) {
            [$raw, $rawDictionary] = $this->fontProgram($this->drawn($font, false));
            [$deflated, $dictionary] = $this->fontProgram($this->drawn($font, true));

            $this->assertStringNotContainsString('/Filter', $rawDictionary);
            $this->assertStringContainsString('/Filter /FlateDecode', $dictionary);
            $this->assertLessThan(strlen($raw), strlen($deflated));
            $this->assertSame($raw, gzuncompress($deflated));

            if (str_contains($dictionary, '/Length1')) {
                $this->assertStringContainsString(sprintf('/Length1 %d ', strlen($raw)), $dictionary);
            }
        }
    }

    public function test_a_compressed_font_program_is_encrypted_after_compression(): void
    {
        $engine = $this->engineWith(PdfEngineFixtures::fontFor('abc '));
        $engine->setProtection(PdfProtection::make('secret'));
        $engine->writeText('abc', 'F');
        $pdf = $engine->output();

        $key = PdfEngineFixtures::readerKey($pdf, 'secret');
        $this->assertNotNull($key);

        $objects = PdfEngineFixtures::objects($pdf);
        $number = PdfEngineFixtures::find($objects, '/^<< \/Length \d+ \/Length1 /');
        $data = PdfEngineFixtures::decrypt($key, $number, (string) PdfEngineFixtures::streamData($objects[$number]));

        $this->assertSame("\x00\x01\x00\x00", substr((string) gzuncompress($data), 0, 4));
    }

    /**
     * CFF outlines are embedded whole. The container of a collection is
     * not a font program: readers drew its first face, or nothing.
     */
    public function test_only_the_selected_face_of_a_cff_collection_is_embedded(): void
    {
        $regular = PdfEngineFixtures::fontFor('abc ', [], ['psName' => 'Face-Regular', 'cff' => 'REGULAR-OUTLINES']);
        $bold = PdfEngineFixtures::fontFor('abc ', [], ['psName' => 'Face-Bold', 'cff' => 'BOLD-OUTLINES']);

        $engine = $this->engineWith(PdfEngineFixtures::collection([$regular, $bold]), 1);
        $engine->setCompression(false);
        $engine->writeText('abc', 'F');
        $pdf = $engine->output();

        [$program] = $this->fontProgram($pdf);

        $this->assertStringContainsString('/BaseFont /Face-Bold', $pdf);
        $this->assertStringStartsWith('OTTO', $program);
        $this->assertStringContainsString('BOLD-OUTLINES', $program);
        $this->assertStringNotContainsString('REGULAR-OUTLINES', $program);
        $this->assertSame('Face-Bold', (new TrueTypeFont($program))->getPostScriptName());
    }

    /* -------------------------------------------------------------
     | Names
     |------------------------------------------------------------- */

    public function test_a_subset_carries_a_tag_of_its_own(): void
    {
        $font = PdfEngineFixtures::font([
            ['adv' => 500],
            ['cps' => [0x61], 'adv' => 600],
            ['cps' => [0x62], 'adv' => 700],
        ]);
        $engine = $this->engineWith($font);
        $engine->registerTrueTypeFont('G', $this->file($font));
        $engine->writeText('a', 'F');
        $engine->writeText('b', 'G');

        $pdf = $engine->output();
        preg_match_all('~/(?:BaseFont|FontName) /(\S+)~', $pdf, $matches);
        $names = array_count_values($matches[1]);

        // Type0 font, CIDFont and descriptor agree on each name.
        $this->assertSame([3, 3], array_values($names));

        foreach (array_keys($names) as $name) {
            $this->assertMatchesRegularExpression('/^[A-Z]{6}\+PaperdocTest$/', (string) $name);
        }

        $this->assertSame($pdf, $engine->output(), 'the tag must not depend on the run');
    }

    public function test_a_font_embedded_whole_keeps_its_name(): void
    {
        $pdf = $this->drawn(PdfEngineFixtures::fontFor('abc ', [], ['cff' => 'OUTLINES']), true);

        $this->assertSame(3, preg_match_all('~/(?:BaseFont|FontName) /PaperdocTest ~', $pdf));
    }

    /**
     * An unregistered alias, for instance: the dictionary it is written to
     * must stay readable.
     */
    public function test_a_font_name_with_spaces_or_delimiters_is_escaped(): void
    {
        $engine = new PdfEngine();
        $engine->writeText('x', 'Helvetica Neue (75)/#');

        $this->assertStringContainsString(
            '/BaseFont /Helvetica#20Neue#20#2875#29#2F#23 /Encoding ',
            $engine->output(),
        );
    }

    /* -------------------------------------------------------------
     | Widths
     |------------------------------------------------------------- */

    public function test_registering_an_alias_again_forgets_the_widths_of_the_former_font(): void
    {
        $engine = $this->engineWith(PdfEngineFixtures::fontFor('a'));
        $this->assertEqualsWithDelta(12.0, $engine->measureTextWidth('aa', 'F', 10), 0.001);

        $engine->registerTrueTypeFont('F', $this->file(PdfEngineFixtures::font([
            ['adv' => 500],
            ['cps' => [0x61], 'adv' => 300],
        ])));

        $this->assertEqualsWithDelta(6.0, $engine->measureTextWidth('aa', 'F', 10), 0.001);
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    private function file(string $bytes): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'paperdoc_font_');
        file_put_contents($file, $bytes);

        return $this->files[] = $file;
    }

    private function engineWith(string $font, int $face = 0): PdfEngine
    {
        $engine = new PdfEngine();
        $engine->registerTrueTypeFont('F', $this->file($font), $face);

        return $engine;
    }

    private function drawn(string $font, bool $compressed): string
    {
        $engine = $this->engineWith($font);
        $engine->setCompression($compressed);
        $engine->writeText('abc', 'F');

        return $engine->output();
    }

    /**
     * @return array{string, string} data and dictionary of the embedded font file
     */
    private function fontProgram(string $pdf): array
    {
        $objects = PdfEngineFixtures::objects($pdf);
        $descriptor = $objects[PdfEngineFixtures::find($objects, '/^<< \/Type \/FontDescriptor /')];
        $this->assertSame(1, preg_match('~/FontFile[23] (\d+) 0 R~', $descriptor, $m));
        $file = $objects[(int) $m[1]];

        return [(string) PdfEngineFixtures::streamData($file), PdfEngineFixtures::dictionary($file)];
    }
}
