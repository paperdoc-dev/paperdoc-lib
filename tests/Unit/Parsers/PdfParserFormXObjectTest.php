<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Paragraph;
use Paperdoc\Parsers\PdfParser;

/**
 * Form XObjects are interpreted where the `Do` operator draws them: under
 * the matrix in force at that point and with their own resources.
 */
class PdfParserFormXObjectTest extends TestCase
{
    private PdfParser $parser;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->parser = new PdfParser();
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_pdf_form_tests_' . uniqid();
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

    public function test_form_is_placed_by_the_matrix_in_force_at_do(): void
    {
        // The form writes at y = 700 in its own space; the page moves it
        // 100 pt down, below the line the page itself writes at y = 650.
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>'),
            9 => $this->form("BT /F1 12 Tf 72 700 Td (From the form) Tj ET\n", '/Font << /F1 5 0 R >>'),
            20 => $this->stream(
                "q 1 0 0 1 0 -100 cm /Fm1 Do Q\n"
                . "BT /F1 12 Tf 72 650 Td (From the page) Tj ET\n"
            ),
        ]);

        $this->assertSame(['From the page', 'From the form'], $this->paragraphs($doc));
    }

    public function test_form_matrix_entry_is_applied(): void
    {
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>'),
            9 => $this->form(
                "BT /F1 12 Tf 72 700 Td (From the form) Tj ET\n",
                '/Font << /F1 5 0 R >>',
                '/Matrix [1 0 0 1 0 -100]',
            ),
            20 => $this->stream("/Fm1 Do\nBT /F1 12 Tf 72 650 Td (From the page) Tj ET\n"),
        ]);

        $this->assertSame(['From the page', 'From the form'], $this->paragraphs($doc));
    }

    public function test_form_drawn_twice_is_read_at_both_places(): void
    {
        $doc = $this->parse([
            3 => $this->page('/XObject << /Fm1 9 0 R >>'),
            9 => $this->form("BT /F1 12 Tf 72 0 Td (Stamp) Tj ET\n", '/Font << /F1 5 0 R >>'),
            20 => $this->stream("q 1 0 0 1 0 700 cm /Fm1 Do Q\nq 1 0 0 1 0 400 cm /Fm1 Do Q\n"),
        ]);

        $this->assertSame(['Stamp', 'Stamp'], $this->paragraphs($doc));
    }

    public function test_form_that_is_never_drawn_is_not_read(): void
    {
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>'),
            9 => $this->form("BT /F1 12 Tf 72 700 Td (Hidden) Tj ET\n", '/Font << /F1 5 0 R >>'),
            20 => $this->stream("BT /F1 12 Tf 72 650 Td (Visible) Tj ET\n"),
        ]);

        $this->assertSame(['Visible'], $this->paragraphs($doc));
    }

    public function test_font_name_of_a_form_does_not_leak_to_the_page(): void
    {
        // /F1 is Helvetica for the page and a subset font, readable only
        // through its ToUnicode CMap, for the form.
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>'),
            6 => '<< /Type /Font /Subtype /TrueType /BaseFont /BAAAAA+LiberationSerif /FirstChar 0 /LastChar 2'
                . ' /Widths [500 722 278] /ToUnicode 8 0 R >>',
            8 => $this->stream(
                "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n2 beginbfchar\n"
                . "<01> <0048>\n<02> <0069>\nendbfchar\nendcmap\nend\nend\n"
            ),
            9 => $this->form("BT /F1 12 Tf 72 700 Td <0102> Tj ET\n", '/Font << /F1 6 0 R >>'),
            20 => $this->stream(
                "BT /F1 12 Tf 72 750 Td (Before) Tj ET\n"
                . "/Fm1 Do\n"
                . "BT 72 650 Td (After) Tj ET\n"
            ),
        ]);

        $this->assertSame(['Before', 'Hi', 'After'], $this->paragraphs($doc));
    }

    public function test_form_without_resources_uses_those_of_the_page(): void
    {
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>'),
            9 => $this->form("BT /F1 12 Tf 72 700 Td (Shared font) Tj ET\n"),
            20 => $this->stream("/Fm1 Do\n"),
        ]);

        $this->assertSame(['Shared font'], $this->paragraphs($doc));
    }

    public function test_form_drawing_a_form(): void
    {
        $doc = $this->parse([
            3 => $this->page('/XObject << /Outer 9 0 R >>'),
            9 => $this->form(
                "BT /F1 12 Tf 72 700 Td (Outer) Tj ET\nq 1 0 0 1 0 -100 cm /Inner Do Q\n",
                '/Font << /F1 5 0 R >> /XObject << /Inner 10 0 R >>',
            ),
            10 => $this->form("BT /F1 12 Tf 72 700 Td (Inner) Tj ET\n", '/Font << /F1 5 0 R >>'),
            20 => $this->stream("/Outer Do\n"),
        ]);

        $this->assertSame(['Outer', 'Inner'], $this->paragraphs($doc));
    }

    public function test_form_drawing_itself_is_read_once(): void
    {
        $doc = $this->parse([
            3 => $this->page('/XObject << /Fm1 9 0 R >>'),
            9 => $this->form(
                "BT /F1 12 Tf 72 700 Td (Loop) Tj ET\n/Fm1 Do\n",
                '/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>',
            ),
            20 => $this->stream("/Fm1 Do\n"),
        ]);

        $this->assertSame(['Loop'], $this->paragraphs($doc));
    }

    public function test_two_forms_drawing_each_other_terminate(): void
    {
        $doc = $this->parse([
            3 => $this->page('/XObject << /A 9 0 R >>'),
            9 => $this->form(
                "BT /F1 12 Tf 72 700 Td (Ping) Tj ET\n/B Do\n",
                '/Font << /F1 5 0 R >> /XObject << /B 10 0 R >>',
            ),
            10 => $this->form(
                "BT /F1 12 Tf 72 600 Td (Pong) Tj ET\n/A Do\n",
                '/Font << /F1 5 0 R >> /XObject << /A 9 0 R >>',
            ),
            20 => $this->stream("/A Do\n"),
        ]);

        $this->assertSame(['Ping', 'Pong'], $this->paragraphs($doc));
    }

    public function test_nested_forms_drawn_in_bulk_stay_within_a_page_budget(): void
    {
        // 100 × 100 × 100 drawings of one line of text: a million if every
        // `Do` were followed.
        $hundred = str_repeat("/Next Do\n", 100);

        $start = microtime(true);

        $doc = $this->parse([
            3 => $this->page('/XObject << /Next 9 0 R >>'),
            9 => $this->form($hundred, '/XObject << /Next 10 0 R >>'),
            10 => $this->form($hundred, '/XObject << /Next 11 0 R >>'),
            11 => $this->form("BT /F1 12 Tf 72 700 Td (Deep) Tj ET\n", '/Font << /F1 5 0 R >>'),
            20 => $this->stream($hundred),
        ]);

        $elapsed = microtime(true) - $start;
        $occurrences = substr_count(implode(' ', $this->paragraphs($doc)), 'Deep');

        $this->assertGreaterThan(0, $occurrences);
        $this->assertLessThanOrEqual(20_000, $occurrences);
        $this->assertLessThan(5.0, $elapsed, 'Nested forms must not be expanded without limit.');
    }

    public function test_graphics_state_changed_by_a_form_does_not_leak(): void
    {
        // The form scales its content; `Do` restores the page matrix, so
        // the page text that follows keeps its own size and position.
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >> /XObject << /Fm1 9 0 R >>'),
            9 => $this->form("3 0 0 3 0 0 cm\nBT /F1 12 Tf 20 200 Td (Big) Tj ET\n", '/Font << /F1 5 0 R >>'),
            20 => $this->stream("/Fm1 Do\nBT /F1 10 Tf 72 500 Td (Normal) Tj ET\n"),
        ]);

        $sizes = [];

        foreach ($doc->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    foreach ($element->getRuns() as $run) {
                        $sizes[$run->getText()] = $run->getStyle()?->getFontSize();
                    }
                }
            }
        }

        $this->assertSame(['Big' => 36.0, 'Normal' => 10.0], $sizes);
    }

    public function test_unknown_xobject_name_is_ignored(): void
    {
        $doc = $this->parse([
            3 => $this->page('/Font << /F1 5 0 R >>'),
            20 => $this->stream("/Missing Do\nBT /F1 12 Tf 72 650 Td (Still here) Tj ET\n"),
        ]);

        $this->assertSame(['Still here'], $this->paragraphs($doc));
    }

    /* -------------------------------------------------------------
     | Helpers
     | ------------------------------------------------------------- */

    private function page(string $resources): string
    {
        return "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << {$resources} >> /Contents 20 0 R >>";
    }

    private function form(string $content, string $resources = '', string $extra = ''): string
    {
        $resources = $resources === '' ? '' : " /Resources << {$resources} >>";

        return "<< /Type /XObject /Subtype /Form /BBox [0 0 595 842]{$resources} {$extra} /Length "
            . strlen($content) . " >>\nstream\n{$content}\nendstream";
    }

    private function stream(string $data): string
    {
        return '<< /Length ' . strlen($data) . " >>\nstream\n{$data}\nendstream";
    }

    /**
     * @param array<int, string> $objects object number → body; the catalog
     *                                    (1), the page tree (2) and a
     *                                    Helvetica font (5) are added
     */
    private function parse(array $objects): DocumentInterface
    {
        $objects += [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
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
}
