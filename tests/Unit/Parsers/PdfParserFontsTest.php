<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Paragraph;
use Paperdoc\Document\Table;
use Paperdoc\Document\TextRun;
use Paperdoc\Parsers\PdfParser;

/**
 * Font resources, character decoding and glyph widths as the mainstream
 * producers (LibreOffice, Dompdf, mPDF, pdfTeX…) actually write them.
 */
class PdfParserFontsTest extends TestCase
{
    private PdfParser $parser;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->parser = new PdfParser();
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_pdf_fonts_tests_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*');
        if ($files) {
            array_map('unlink', $files);
        }
        @rmdir($this->tmpDir);
    }

    /* -------------------------------------------------------------
     | Where the fonts of a page are declared
     | ------------------------------------------------------------- */

    public function test_font_dictionary_behind_an_indirect_reference(): void
    {
        // LibreOffice: /Resources 4 0 R → /Font 5 0 R → << /F1 6 0 R >>
        $doc = $this->parse([
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources 4 0 R /Contents 20 0 R >>',
            4 => '<< /Font 5 0 R /ProcSet [/PDF /Text] >>',
            5 => '<< /F1 6 0 R /F2 7 0 R >>',
            6 => $this->subsetFont(8),
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            8 => $this->toUnicode(['01' => '0048', '02' => '0069']),
            20 => $this->stream("BT\n/F1 12 Tf\n72 700 Td\n<0102> Tj\nET\nBT\n/F2 12 Tf\n72 650 Td\n(Bold) Tj\nET\n"),
        ]);

        $runs = $this->runs($doc);

        $this->assertSame(['Hi', 'Bold'], array_keys($runs));
        $this->assertTrue($runs['Bold']->getStyle()?->isBold());
    }

    public function test_fonts_inherited_from_the_pages_node(): void
    {
        // Dompdf declares the fonts once, on the root /Pages node.
        $doc = $this->parse([
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 /Resources << /Font << /F1 6 0 R /F2 7 0 R >> >> >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 20 0 R >>',
            6 => $this->subsetFont(8),
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            8 => $this->toUnicode(['01' => '0048', '02' => '0069']),
            20 => $this->stream("BT\n/F1 12 Tf\n72 700 Td\n<0102> Tj\nET\nBT\n/F2 12 Tf\n72 650 Td\n(Bold) Tj\nET\n"),
        ]);

        $runs = $this->runs($doc);

        $this->assertSame(['Hi', 'Bold'], array_keys($runs));
        $this->assertTrue($runs['Bold']->getStyle()?->isBold());
    }

    public function test_fonts_declared_by_a_form_xobject(): void
    {
        $form = "BT\n/FX 12 Tf\n72 700 Td\n<0102> Tj\nET\n";

        $doc = $this->parse([
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . ' /Resources << /XObject << /Fm1 9 0 R >> >> /Contents 20 0 R >>',
            6 => $this->subsetFont(8),
            8 => $this->toUnicode(['01' => '0048', '02' => '0069']),
            9 => '<< /Type /XObject /Subtype /Form /BBox [0 0 595 842] /Resources << /Font << /FX 6 0 R >> >>'
                . ' /Length ' . strlen($form) . " >>\nstream\n{$form}\nendstream",
            20 => $this->stream("/Fm1 Do\n"),
        ]);

        $this->assertSame(['Hi'], $this->paragraphs($doc));
    }

    /* -------------------------------------------------------------
     | Character decoding
     | ------------------------------------------------------------- */

    public function test_literal_strings_go_through_the_to_unicode_cmap(): void
    {
        // LibreOffice mixes hex and literal spellings of the same codes
        // inside one TJ array; \b (0x08) and \f (0x0C) are character codes.
        $doc = $this->parse($this->pageWithFont(
            $this->subsetFont(8),
            [8 => $this->toUnicode(['01' => '0048', '08' => '0065', '0C' => '006C', '28' => '006F', '5C' => '0021'])],
            "BT\n/F1 12 Tf\n72 700 Td\n[<01>-2(\\b\\f)1(\\f\\050\\\\)] TJ\nET\n",
        ));

        $this->assertSame(['Hello!'], $this->paragraphs($doc));
    }

    public function test_two_byte_literal_strings_go_through_the_cmap(): void
    {
        // iText writes Identity-H text as escaped literals.
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+Font /Encoding /Identity-H /ToUnicode 8 0 R >>',
            [8 => $this->toUnicode(['0003' => '0020', '0024' => '0041', '0025' => '0042'])],
            "BT\n/F1 12 Tf\n72 700 Td\n(\\000\\044\\000\\003\\000\\045) Tj\nET\n",
        ));

        $this->assertSame(['A B'], $this->paragraphs($doc));
    }

    public function test_identity_cmap_spanning_the_surrogates_does_not_fail(): void
    {
        // mPDF, Dompdf and TCPDF map <0000>–<FFFF> onto itself; U+D800–DFFF
        // are not characters and used to raise a TypeError.
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . "1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\nendcmap\nend\nend\n";

        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+DejaVuSans /Encoding /Identity-H /ToUnicode 8 0 R >>',
            [8 => $this->stream($cmap)],
            "BT\n/F1 12 Tf\n72 700 Td\n<041F04400438043204350442> Tj\nET\n",
        ));

        $this->assertSame(['Привет'], $this->paragraphs($doc));
    }

    public function test_cmap_blocks_written_on_a_single_line(): void
    {
        $cmap = 'begincmap 1 begincodespacerange <00> <FF> endcodespacerange '
            . '2 beginbfchar <01> <0048> <02> <0069> endbfchar '
            . '1 beginbfrange <03> <04> <0021> endbfrange endcmap';

        $doc = $this->parse($this->pageWithFont(
            $this->subsetFont(8),
            [8 => $this->stream($cmap)],
            "BT\n/F1 12 Tf\n72 700 Td\n<01020304> Tj\nET\n",
        ));

        $this->assertSame(['Hi!"'], $this->paragraphs($doc));
    }

    public function test_literal_escape_sequences(): void
    {
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            [],
            "BT\n/F1 12 Tf\n72 700 Td\n(caf\\351 \\50ok\\51 a\\\\nb one\\\ntwo \\7x\\q) Tj\nET\n",
        ));

        // \351 → é, \50 \51 → ( ), \\n → backslash + n (not a line feed),
        // backslash-newline → nothing, \7 → BEL dropped by nobody (kept),
        // \q → q.
        $this->assertSame(["café (ok) a\\nb onetwo \x07xq"], $this->paragraphs($doc));
    }

    public function test_odd_length_hex_string_is_padded_not_reported(): void
    {
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            [],
            "BT\n/F1 12 Tf\n72 700 Td\n<48656C6C6F2> Tj\nET\n",
        ));

        // <…2> reads <…20>: "Hello" followed by a space.
        $this->assertSame(['Hello'], $this->paragraphs($doc));
    }

    /* -------------------------------------------------------------
     | Spaces that are not characters
     | ------------------------------------------------------------- */

    public function test_words_positioned_one_by_one_are_separated(): void
    {
        // Helvetica 12 pt: "Total" is 26.7 pt wide and ends at 98.7;
        // "amount" starts one space (3.3 pt) further, "due" likewise.
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            [],
            "BT\n/F1 12 Tf\n72 700 Td\n(Total) Tj\nET\n"
            . "BT\n102 700 Td\n(amount) Tj\nET\n"
            . "BT\n145.4 700 Td\n(due) Tj\nET\n",
        ));

        $this->assertSame(['Total amount due'], $this->paragraphs($doc));
    }

    public function test_adjacent_pieces_of_one_word_are_not_separated(): void
    {
        // "Pa" (14.7 pt) then "per" placed exactly where it ends, then
        // "doc" kerned 0.4 pt closer: no space anywhere.
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            [],
            "BT\n/F1 12 Tf\n72 700 Td\n(Pa) Tj\nET\n"
            . "BT\n86.7 700 Td\n(per) Tj\nET\n"
            . "BT\n103.6 700 Td\n(doc) Tj\nET\n",
        ));

        $this->assertSame(['Paperdoc'], $this->paragraphs($doc));
    }

    public function test_cells_of_a_narrow_table_row_do_not_merge(): void
    {
        // Columns 50 pt apart: too close for the table detector, but the
        // numbers must not run into each other ("1229.99359.88").
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            [],
            "BT\n/F1 11 Tf\n72 700 Td\n(Widget) Tj\nET\nBT\n122 700 Td\n(12) Tj\nET\n"
            . "BT\n172 700 Td\n(29.99) Tj\nET\nBT\n222 700 Td\n(359.88) Tj\nET\n",
        ));

        $this->assertSame(['Widget 12 29.99 359.88'], $this->paragraphs($doc));
    }

    public function test_large_tj_displacement_is_a_word_space(): void
    {
        // pdfTeX writes no space character at all.
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Roman >>',
            [],
            "BT\n/F1 10 Tf\n72 700 Td\n[(The)-333(quic)28(k)-250(bro)28(wn)-333(fo)28(x)] TJ\nET\n",
        ));

        $this->assertSame(['The quick brown fox'], $this->paragraphs($doc));
    }

    public function test_strings_shown_one_after_the_other_follow_each_other(): void
    {
        // No positioning operator between the Tj: the second string starts
        // where the first one ends, whatever the fonts.
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            [9 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>'],
            "BT\n/F1 12 Tf\n72 700 Td\n(A fairly long opening that pushes the next string far to the right, ) Tj\n"
            . "/F2 12 Tf\n(bold) Tj\n/F1 12 Tf\n( and regular again.) Tj\nET\n",
            fontResources: '/F1 6 0 R /F2 9 0 R',
        ));

        $this->assertSame(
            ['A fairly long opening that pushes the next string far to the right, bold and regular again.'],
            $this->paragraphs($doc),
        );
        $this->assertSame([], $this->tables($doc), 'a font change is not a column');
    }

    public function test_space_between_differently_styled_runs_is_kept(): void
    {
        $doc = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            [9 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>'],
            "BT\n/F1 11 Tf\n72 700 Td\n(Some ) Tj\nET\nBT\n/F2 11 Tf\n101.4 700 Td\n(bold) Tj\nET\n"
            . "BT\n/F1 11 Tf\n124.6 700 Td\n(, and ) Tj\nET\nBT\n/F2 11 Tf\n152.1 700 Td\n(more) Tj\nET\n",
            fontResources: '/F1 6 0 R /F2 9 0 R',
        ));

        $this->assertSame(['Some bold, and more'], $this->paragraphs($doc));

        $runs = $this->runs($doc);
        $this->assertTrue($runs[' bold']->getStyle()?->isBold());
        $this->assertTrue($runs[' more']->getStyle()?->isBold());
    }

    public function test_widths_array_behind_a_reference_and_two_byte_widths(): void
    {
        // Simple font: /Widths 9 0 R. "ab" = 2 × 500 → 12 pt at 12 pt.
        $simple = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /TrueType /BaseFont /AAAAAA+Custom /FirstChar 97 /LastChar 98 /Widths 9 0 R >>',
            [9 => '[500 500]'],
            "BT\n/F1 12 Tf\n72 700 Td\n(ab) Tj\nET\nBT\n84.2 700 Td\n(ba) Tj\nET\nBT\n100 700 Td\n(ab) Tj\nET\n",
        ));

        $this->assertSame(['abba ab'], $this->paragraphs($simple));

        // Composite font: /W on the descendant, both notations.
        $composite = $this->parse($this->pageWithFont(
            '<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+Custom /Encoding /Identity-H'
            . ' /DescendantFonts [9 0 R] /ToUnicode 8 0 R >>',
            [
                8 => $this->toUnicode(['0001' => '0061', '0002' => '0062', '0003' => '0063']),
                9 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /AAAAAA+Custom /DW 1000 /W [1 [500] 2 3 250] >>',
            ],
            "BT\n/F1 12 Tf\n72 700 Td\n<000100020003> Tj\nET\nBT\n84.2 700 Td\n<0001> Tj\nET\nBT\n100 700 Td\n<0002> Tj\nET\n",
        ));

        // a(6) + b(3) + c(3) = 12 pt → "a" at 84.2 touches, "b" at 100 does not.
        $this->assertSame(['abca b'], $this->paragraphs($composite));
    }

    /* -------------------------------------------------------------
     | Helpers
     | ------------------------------------------------------------- */

    private function subsetFont(int $toUnicodeObj): string
    {
        return '<< /Type /Font /Subtype /TrueType /BaseFont /BAAAAA+LiberationSerif /FirstChar 0 /LastChar 2'
            . " /Widths [500 722 278] /ToUnicode {$toUnicodeObj} 0 R >>";
    }

    /**
     * @param array<string, string> $map source code (hex) → UTF-16BE (hex)
     */
    private function toUnicode(array $map): string
    {
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n" . count($map) . " beginbfchar\n";

        foreach ($map as $source => $target) {
            $cmap .= "<{$source}> <{$target}>\n";
        }

        return $this->stream($cmap . "endbfchar\nendcmap\nend\nend\n");
    }

    private function stream(string $data): string
    {
        return '<< /Length ' . strlen($data) . " >>\nstream\n{$data}\nendstream";
    }

    /**
     * One page whose /F1 is object 6.
     *
     * @param  array<int, string> $extraObjects
     * @return array<int, string>
     */
    private function pageWithFont(
        string $font,
        array $extraObjects,
        string $content,
        string $fontResources = '/F1 6 0 R',
    ): array {
        return [
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . " /Resources << /Font << {$fontResources} >> >> /Contents 20 0 R >>",
            6 => $font,
            20 => $this->stream($content),
        ] + $extraObjects;
    }

    /**
     * @param array<int, string> $objects object number → body; the catalog
     *                                    (1) and the page tree (2) are added
     */
    private function parse(array $objects): DocumentInterface
    {
        $objects += [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        ];
        ksort($objects);

        $pdf = "%PDF-1.4\n";

        foreach ($objects as $number => $body) {
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $path = $this->tmpDir . '/' . uniqid('doc_', true) . '.pdf';
        file_put_contents($path, $pdf . "trailer\n<< /Root 1 0 R >>\n%%EOF\n");

        return $this->parser->parse($path);
    }

    /**
     * @return list<string>
     */
    private function paragraphs(DocumentInterface $doc): array
    {
        $texts = [];

        foreach ($doc->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $texts[] = $element->getPlainText();
                }
            }
        }

        return $texts;
    }

    /**
     * @return list<Table>
     */
    private function tables(DocumentInterface $doc): array
    {
        $tables = [];

        foreach ($doc->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Table) {
                    $tables[] = $element;
                }
            }
        }

        return $tables;
    }

    /**
     * @return array<string, TextRun> text of each run → the run
     */
    private function runs(DocumentInterface $doc): array
    {
        $runs = [];

        foreach ($doc->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    foreach ($element->getRuns() as $run) {
                        $runs[$run->getText()] = $run;
                    }
                }
            }
        }

        return $runs;
    }
}
