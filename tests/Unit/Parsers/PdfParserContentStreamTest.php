<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Paragraph;
use Paperdoc\Document\TextRun;
use Paperdoc\Parsers\PdfParser;

/**
 * Content streams are token sequences: how a producer breaks them into
 * physical lines must not change what is extracted (issue #13).
 */
class PdfParserContentStreamTest extends TestCase
{
    private PdfParser $parser;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->parser = new PdfParser();
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_pdf_stream_tests_' . uniqid();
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
     | Issue #13 — several text objects on one physical line
     | ------------------------------------------------------------- */

    public function test_several_text_objects_on_one_line_are_all_extracted(): void
    {
        // What TCPDF writes: each cell is a complete q … BT … ET … Q group
        // and consecutive groups share a line.
        $content = 'q 0 g BT /F1 12 Tf 72 700 Td [(First)] TJ ET Q q 0 g BT 72 680 Td [(Second)] TJ ET Q '
            . "q 0 g BT 72 660 Td [(Third)] TJ ET Q\n";

        $this->assertSame(['First', 'Second', 'Third'], $this->paragraphs($content));
    }

    public function test_unclosed_text_object_after_a_complete_one_on_the_same_line(): void
    {
        $content = "BT /F1 12 Tf 72 700 Td (First) Tj ET BT 72 680 Td\n(Second) Tj\nET\n";

        $this->assertSame(['First', 'Second'], $this->paragraphs($content));
    }

    public function test_text_object_opened_on_the_line_that_closes_the_previous_one(): void
    {
        $content = "BT\n/F1 12 Tf\n72 700 Td\n(First) Tj\nET BT 72 680 Td (Second) Tj ET\nBT 72 660 Td (Third) Tj ET\n";

        $this->assertSame(['First', 'Second', 'Third'], $this->paragraphs($content));
    }

    public function test_whole_page_on_a_single_line(): void
    {
        $content = 'q BT /F1 12 Tf 72 700 Td (First) Tj 0 -20 Td (Second) Tj ET Q BT 72 660 Td (Third) Tj ET';

        $this->assertSame(['First', 'Second', 'Third'], $this->paragraphs($content));
    }

    public function test_layout_of_the_stream_does_not_change_the_result(): void
    {
        $tokens = ['q', '1 0 0 1 0 -10 cm', 'BT', '/F1 12 Tf', '72 700 Td', '(Alpha) Tj', 'ET', 'Q',
            'BT', '72 650 Td', '[(Be) -5 (ta)] TJ', 'ET', 'BT', '72 600 Td', '(Gamma) Tj', 'ET'];

        $perLine = $this->paragraphs(implode("\n", $tokens));

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $perLine);
        $this->assertSame($perLine, $this->paragraphs(implode(' ', $tokens)));
        $this->assertSame($perLine, $this->paragraphs(implode("\r\n", $tokens)));
        $this->assertSame($perLine, $this->paragraphs(implode("  \n\t", $tokens)));
    }

    public function test_transformations_between_text_objects_of_one_line_apply_in_order(): void
    {
        // "Bottom" is written first but placed lower on the page: each text
        // object must be positioned by the cm in force when it is shown.
        $content = 'q 1 0 0 1 0 100 cm BT /F1 12 Tf 72 0 Td (Bottom) Tj ET Q '
            . 'q 1 0 0 1 0 700 cm BT 72 0 Td (Top) Tj ET Q '
            . 'q 1 0 0 1 0 400 cm BT 72 0 Td (Middle) Tj ET Q';

        $this->assertSame(['Top', 'Middle', 'Bottom'], $this->paragraphs($content));
    }

    public function test_font_changes_between_text_objects_of_one_line_apply_in_order(): void
    {
        $content = 'BT /F2 20 Tf 50 150 Td (Title) Tj ET BT /F1 12 Tf 50 120 Td (Body) Tj ET';

        $runs = $this->runs($content);

        $this->assertSame(['Title', 'Body'], array_keys($runs));
        $this->assertSame(20.0, $runs['Title']->getStyle()?->getFontSize());
        $this->assertTrue($runs['Title']->getStyle()?->isBold());
        $this->assertNull($runs['Body']->getStyle());
    }

    public function test_operator_names_inside_a_string_do_not_end_the_text_object(): void
    {
        $content = 'BT /F1 12 Tf 72 700 Td (The BT and ET operators \(and Tj\)) Tj ET';

        $this->assertSame(['The BT and ET operators (and Tj)'], $this->paragraphs($content));
    }

    /* -------------------------------------------------------------
     | Text positioning
     | ------------------------------------------------------------- */

    public function test_positioning_operators_of_one_line_apply_in_order(): void
    {
        $content = 'BT /F1 12 Tf 72 700 Td (One) Tj 0 -20 Td (Two) Tj 1 0 0 1 72 600 Tm (Three) Tj ET';

        $this->assertSame(['One', 'Two', 'Three'], $this->paragraphs($content));
    }

    public function test_td_moves_in_text_matrix_units(): void
    {
        // `/F1 1 Tf` + `12 0 0 12 … Tm` (Quartz, InDesign…): a Td of -1.5
        // is a 18 pt line feed, not 1.5 pt.
        $content = "BT\n/F1 1 Tf\n12 0 0 12 72 700 Tm\n(First line) Tj\n0 -1.5 Td\n(Second line) Tj\nET\n";

        $this->assertSame(['First line', 'Second line'], $this->paragraphs($content));
    }

    public function test_font_size_is_the_rendered_size(): void
    {
        $runs = $this->runs(
            "BT\n/F1 1 Tf\n24 0 0 24 72 700 Tm\n(Scaled by Tm) Tj\nET\n"
            . "q\n0.1 0 0 0.1 0 0 cm\nBT\n/F1 180 Tf\n720 6000 Td\n(Scaled by cm) Tj\nET\nQ\n"
            . "BT\n/F1 1 Tf\n12 0 0 12 72 500 Tm\n(Default size) Tj\nET\n",
        );

        $this->assertSame(24.0, $runs['Scaled by Tm']->getStyle()?->getFontSize());
        $this->assertSame(18.0, $runs['Scaled by cm']->getStyle()?->getFontSize());
        $this->assertNull($runs['Default size']->getStyle(), '12 pt is the default: no style needed');
    }

    public function test_next_line_operators_use_the_leading(): void
    {
        $content = "BT\n/F1 12 Tf\n14 TL\n72 700 Td\n(One) Tj\nT*\n(Two) Tj\n(Three) '\n0 0 (Four) \"\n"
            . "0 -20 TD\n(Five) Tj\nT*\n(Six) Tj\nET\n";

        $this->assertSame(['One', 'Two', 'Three', 'Four', 'Five', 'Six'], $this->paragraphs($content));
    }

    public function test_hex_string_without_cmap_keeps_its_trailing_space(): void
    {
        $content = "BT\n/F1 12 Tf\n72 700 Td\n<48656C6C6F20> Tj\n<576F726C64> Tj\nET\n";

        $this->assertSame(['Hello World'], $this->paragraphs($content));
    }

    public function test_font_set_outside_a_text_object_is_used(): void
    {
        $content = "/F2 20 Tf\nBT\n50 150 Td\n(Title) Tj\nET\n";

        $runs = $this->runs($content);

        $this->assertSame(20.0, $runs['Title']->getStyle()?->getFontSize());
        $this->assertTrue($runs['Title']->getStyle()?->isBold());
    }

    /* -------------------------------------------------------------
     | Content streams split in several parts
     | ------------------------------------------------------------- */

    public function test_contents_array_is_read_as_one_stream(): void
    {
        // The q/cm of the first part still applies in the second one.
        $pdf = $this->buildPdf([
            "q\n1 0 0 1 0 500 cm\n",
            "BT\n/F1 12 Tf\n72 100 Td\n(Shifted) Tj\nET\nQ\nBT\n72 100 Td\n(Not shifted) Tj\nET\n",
        ]);

        $this->assertSame(['Shifted', 'Not shifted'], $this->paragraphsOf($pdf));
    }

    public function test_text_object_may_span_two_parts_of_a_contents_array(): void
    {
        $pdf = $this->buildPdf([
            "BT\n/F1 12 Tf\n72 700 Td\n(Opened in part one) Tj\n",
            "0 -20 Td\n(Closed in part two) Tj\nET\n",
        ]);

        $this->assertSame(['Opened in part one', 'Closed in part two'], $this->paragraphsOf($pdf));
    }

    /* -------------------------------------------------------------
     | Things that are not text
     | ------------------------------------------------------------- */

    public function test_inline_image_data_is_not_read_as_operators(): void
    {
        $content = "BT\n/F1 12 Tf\n72 700 Td\n(Before) Tj\nET\n"
            . "BI /W 4 /H 1 /BPC 8 /CS /G ID \x00(BT (Ghost) Tj ET\xFF\nEI\n"
            . "BT\n72 680 Td\n(After) Tj\nET\n";

        $this->assertSame(['Before', 'After'], $this->paragraphs($content));
    }

    public function test_image_xobject_data_is_not_read_as_operators(): void
    {
        $pixels = 'BT /F1 12 Tf 72 500 Td (Ghost) Tj ET';
        $image = '<< /Type /XObject /Subtype /Image /Width 6 /Height 6 /ColorSpace /DeviceGray'
            . ' /BitsPerComponent 8 /Length ' . strlen($pixels) . " >>\nstream\n{$pixels}\nendstream";

        $pdf = $this->buildPdf(
            ["BT\n/F1 12 Tf\n72 700 Td\n(Real text) Tj\nET\nq 6 0 0 6 72 400 cm /Im1 Do Q\n"],
            resources: '/XObject << /Im1 9 0 R >>',
            extraObjects: [9 => $image],
        );

        $this->assertSame(['Real text'], $this->paragraphsOf($pdf));
    }

    public function test_damaged_stream_still_yields_the_readable_text(): void
    {
        $content = "BT\n/F1 12 Tf\n72 700 Td\n(Before) Tj\nET\n"
            . "[ 1 2 3 ( unbalanced << /A\n"
            . "BT\n72 680 Td\n(After) Tj\nET\n";

        $this->assertSame(['Before', 'After'], $this->paragraphs($content));
    }

    /* -------------------------------------------------------------
     | Background rectangles (highlights)
     | ------------------------------------------------------------- */

    public function test_filled_rectangle_behind_text_is_a_highlight_whatever_the_layout(): void
    {
        $tokens = ['1 1 0 rg', '70 695 120 16 re', 'f', 'BT', '/F1 12 Tf', '72 700 Td', '(Marked) Tj', 'ET'];

        foreach (["\n", ' '] as $separator) {
            $runs = $this->runs(implode($separator, $tokens));

            $this->assertSame('#FFFF00', $runs['Marked']->getStyle()?->getHighlight());
        }
    }

    public function test_clipping_rectangle_is_not_a_highlight(): void
    {
        // `re W n` only clips. The page-sized rectangle must not be
        // attributed to the next, unrelated, fill operator.
        $content = "1 1 0 rg\n0 0 595 842 re\nW n\n300 300 m\n310 310 l\n300 310 l\nf\n"
            . "BT\n/F1 12 Tf\n72 700 Td\n(Plain) Tj\nET\n";

        $this->assertNull($this->runs($content)['Plain']->getStyle());
    }

    public function test_fill_colour_is_restored_with_the_graphics_state(): void
    {
        $content = "q\n1 1 0 rg\nQ\n70 695 120 16 re\nf\nBT\n/F1 12 Tf\n72 700 Td\n(Plain) Tj\nET\n";

        $this->assertNull($this->runs($content)['Plain']->getStyle());
    }

    /* -------------------------------------------------------------
     | Helpers
     | ------------------------------------------------------------- */

    /**
     * @return list<string> plain text of each paragraph, top to bottom
     */
    private function paragraphs(string $content): array
    {
        return $this->paragraphsOf($this->buildPdf([$content]));
    }

    /**
     * @return list<string>
     */
    private function paragraphsOf(string $pdf): array
    {
        $texts = [];

        foreach ($this->parse($pdf)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $texts[] = $element->getPlainText();
                }
            }
        }

        return $texts;
    }

    /**
     * @return array<string, TextRun> text of each run → the run
     */
    private function runs(string $content): array
    {
        $runs = [];

        foreach ($this->parse($this->buildPdf([$content]))->getSections() as $section) {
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

    private function parse(string $pdf): DocumentInterface
    {
        $path = $this->tmpDir . '/' . uniqid('doc_', true) . '.pdf';
        file_put_contents($path, $pdf);

        return $this->parser->parse($path);
    }

    /**
     * Builds a one-page PDF around uncompressed content stream parts.
     * /F1 is Helvetica, /F2 is Helvetica-Bold.
     *
     * @param list<string> $contentParts one entry per content stream
     * @param array<int, string> $extraObjects object number (≥ 9) → body
     */
    private function buildPdf(array $contentParts, string $resources = '', array $extraObjects = []): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];

        $next = 20;
        $contentRefs = [];

        foreach ($contentParts as $part) {
            $objects[$next] = '<< /Length ' . strlen($part) . " >>\nstream\n{$part}\nendstream";
            $contentRefs[] = "{$next} 0 R";
            $next++;
        }

        $contents = count($contentRefs) === 1 ? $contentRefs[0] : '[' . implode(' ', $contentRefs) . ']';

        $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
            . " /Resources << /Font << /F1 5 0 R /F2 7 0 R >> {$resources} >>"
            . " /Contents {$contents} >>";

        $objects += $extraObjects;
        ksort($objects);

        $pdf = "%PDF-1.4\n";

        foreach ($objects as $number => $body) {
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        return $pdf . "trailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }
}
