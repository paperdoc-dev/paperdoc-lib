<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Document, Footnote, Image, Paragraph, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{TableStyle, TextStyle};
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\DocumentManager;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\Attributes\{DataProvider, RequiresPhpExtension};
use PHPUnit\Framework\TestCase;

/**
 * Geometry of the tables: rows as tall as their content, columns that
 * follow spans and widths, and the inline content of the cells.
 */
class PdfRendererTableLayoutTest extends TestCase
{
    use ReadsPdfLayout;

    private const LONG = 'A long description that certainly does not fit on a single line of a half-width column and therefore has to wrap.';

    /**
     * @param list<list<TableCell|string>> $rows
     */
    private function table(array $rows, bool $withHeader = false): Table
    {
        $table = new Table();

        foreach ($rows as $i => $cells) {
            $row = (new TableRow())->setHeader($withHeader && $i === 0);

            foreach ($cells as $cell) {
                $row->addCell(is_string($cell) ? $this->cell($cell) : $cell);
            }

            $table->addRow($row);
        }

        return $table;
    }

    private function cell(TextRun|string $run, int $colspan = 1, int $rowspan = 1): TableCell
    {
        return (new TableCell())
            ->addElement((new Paragraph())->addRun(is_string($run) ? new TextRun($run) : $run))
            ->setColspan($colspan)
            ->setRowspan($rowspan);
    }

    /**
     * @return list<array{
     *     texts: list<array{x: float, y: float, font: string, size: float, text: string}>,
     *     rects: list<array{x: float, y: float, w: float, h: float}>,
     *     images: list<array{x: float, y: float, w: float, h: float}>,
     *     lines: list<array{x1: float, y1: float, x2: float, y2: float}>,
     *     links: list<array{x1: float, y1: float, x2: float, y2: float, uri: string}>
     * }>
     */
    private function render(Table $table): array
    {
        $document = Document::make('pdf');
        $document->openSection()->addElement($table);

        return $this->pdfPages((new PdfRenderer())->render($document));
    }

    /**
     * The box the text starting with `$text` is drawn in.
     *
     * @param array{
     *     texts: list<array{x: float, y: float, font: string, size: float, text: string}>,
     *     rects: list<array{x: float, y: float, w: float, h: float}>
     * } $page
     * @return array{x: float, y: float, w: float, h: float}
     */
    private function boxOf(array $page, string $text): array
    {
        foreach ($page['texts'] as $drawn) {
            if (! str_starts_with($drawn['text'], $text)) {
                continue;
            }

            foreach ($page['rects'] as $rect) {
                if ($drawn['x'] > $rect['x'] && $drawn['x'] < $rect['x'] + $rect['w']
                    && $drawn['y'] > $rect['y'] && $drawn['y'] < $rect['y'] + $rect['h']) {
                    return $rect;
                }
            }

            $this->fail("\"$text\" is drawn outside every box.");
        }

        $this->fail("\"$text\" is not drawn.");
    }

    /* ---------------------------------------------------------------
     | Row height
     |--------------------------------------------------------------- */

    public function test_a_row_is_as_tall_as_its_wrapped_text(): void
    {
        $page = $this->render($this->table([['One', self::LONG], ['Two', 'Short.']]))[0];

        $first  = $this->boxOf($page, 'A long');
        $second = $this->boxOf($page, 'Two');
        $lines  = array_values(array_filter($page['texts'], static fn (array $t): bool => $t['x'] > 300 && $t['text'] !== 'Short.'));

        $this->assertGreaterThan(2, count($lines));
        $this->assertEqualsWithDelta(count($lines) * 12.0 * 1.15 + 8.0, $first['h'], 0.05);
        $this->assertEqualsWithDelta($first['y'], $second['y'] + $second['h'], 0.05);

        foreach ($lines as $line) {
            $this->assertGreaterThan($first['y'], $line['y']);
        }

        // A row of one line keeps the height it always had.
        $this->assertEqualsWithDelta(12.0 * 1.15 + 8.0, $second['h'], 0.05);
    }

    public function test_a_row_is_as_tall_as_its_biggest_font(): void
    {
        $page = $this->render($this->table([
            [$this->cell(new TextRun('BIG', TextStyle::make()->setFontSize(30.0))), 'normal'],
            ['next', ''],
        ]))[0];

        $big = $this->boxOf($page, 'BIG');
        $this->assertEqualsWithDelta(30.0 * 1.15 + 8.0, $big['h'], 0.05);
        $this->assertLessThanOrEqual($big['y'] + 0.01, $this->boxOf($page, 'next')['y'] + $this->boxOf($page, 'next')['h']);
    }

    public function test_the_height_of_a_header_is_measured_with_its_bold_font(): void
    {
        // Fits on one line in Helvetica, takes two in Helvetica-Bold.
        $text = 'The width of these words depends on weight';
        $rows = [[$text, 'b'], ['c', 'd']];

        $plain  = $this->render($this->table($rows))[0];
        $header = $this->render($this->table($rows, true))[0];

        $this->assertEqualsWithDelta(21.8, $this->boxOf($plain, 'The width')['h'], 0.05);
        $this->assertEqualsWithDelta(35.6, $this->boxOf($header, 'The width')['h'], 0.05);
    }

    public function test_a_row_that_does_not_fit_goes_to_the_next_page_whole(): void
    {
        $document = Document::make('pdf');
        $section = $document->openSection();

        for ($i = 0; $i < 36; $i++) {
            $section->addText("line $i");
        }

        $section->addElement($this->table([[self::LONG, self::LONG . ' ' . self::LONG]]));
        $pages = $this->pdfPages((new PdfRenderer())->render($document));

        $this->assertCount(2, $pages);
        $this->assertSame([], $pages[0]['rects']);
        $this->assertCount(2, $pages[1]['rects']);
    }

    public function test_a_row_taller_than_a_page_goes_on_over_the_next_ones(): void
    {
        $words = implode(' ', array_map(static fn (int $i): string => "word$i", range(1, 1200)));
        $pages = $this->render($this->table([['side', $words], ['after', 'the end']]));

        $this->assertGreaterThan(2, count($pages));

        $column = '';

        foreach ($pages as $page) {
            foreach ($page['texts'] as $text) {
                $this->assertGreaterThan(40.0, $text['y'], $text['text']);

                if ($text['x'] > 300 && $text['text'] !== 'the end') {
                    $column .= $text['text'] . ' ';
                }
            }

            foreach ($page['rects'] as $rect) {
                $this->assertGreaterThanOrEqual(39.99, $rect['y']);
            }
        }

        $this->assertSame($words, trim($column));
        $this->boxOf($pages[count($pages) - 1], 'the end');
    }

    /* ---------------------------------------------------------------
     | Spans
     |--------------------------------------------------------------- */

    public function test_a_colspan_covers_the_columns_below_it(): void
    {
        $page = $this->render($this->table([
            [$this->cell('Name', 2), 'Total'],
            ['Ada', 'Lovelace', '42'],
        ], true))[0];

        $name = $this->boxOf($page, 'Name');
        $this->assertEqualsWithDelta($this->boxOf($page, 'Ada')['w'] + $this->boxOf($page, 'Lovelace')['w'], $name['w'], 0.02);
        $this->assertEqualsWithDelta($this->boxOf($page, '42')['x'], $this->boxOf($page, 'Total')['x'], 0.02);
        $this->assertCount(5, $page['rects']);
    }

    public function test_a_rowspan_keeps_the_cells_beside_it_in_their_column(): void
    {
        $page = $this->render($this->table([
            ['Group', 'Item', 'Price'],
            [$this->cell('Two rows', 1, 2), 'x1', '10'],
            ['x2', '20'],
            ['Last', 'x3', '30'],
        ]))[0];

        foreach (['x1', 'x2', 'x3'] as $item) {
            $this->assertEqualsWithDelta($this->boxOf($page, 'Item')['x'], $this->boxOf($page, $item)['x'], 0.02);
        }

        $group = $this->boxOf($page, 'Two rows');
        $this->assertEqualsWithDelta($this->boxOf($page, 'x1')['h'] + $this->boxOf($page, 'x2')['h'], $group['h'], 0.02);
        $this->assertEqualsWithDelta($this->boxOf($page, 'x2')['y'], $group['y'], 0.02);
        $this->assertCount(11, $page['rects']);
    }

    public function test_a_spanning_cell_makes_its_rows_taller_when_they_lack_room(): void
    {
        $page = $this->render($this->table([
            [$this->cell(self::LONG . ' ' . self::LONG, 1, 2), 'a'],
            ['b'],
            ['next', 'c'],
        ]))[0];

        $group = $this->boxOf($page, 'A long');
        $this->assertEqualsWithDelta($group['y'], $this->boxOf($page, 'next')['y'] + $this->boxOf($page, 'next')['h'], 0.02);
        $this->assertEqualsWithDelta($group['y'], $this->boxOf($page, 'b')['y'], 0.02);
    }

    public function test_rows_tied_by_a_rowspan_can_be_longer_than_a_page(): void
    {
        $rows = [[$this->cell('Span', 1, 100), 'row 0']];

        for ($i = 1; $i < 100; $i++) {
            $rows[] = ["row $i"];
        }

        $pages = $this->render($this->table($rows));
        $texts = array_merge(...array_map(static fn (array $page): array => $page['texts'], $pages));

        $this->assertGreaterThan(1, count($pages));
        $this->assertCount(101, $texts);
        $this->assertCount(1, array_unique(array_column(array_slice($texts, 1), 'x')));

        foreach ($texts as $text) {
            $this->assertGreaterThan(40.0, $text['y'], $text['text']);
        }
    }

    public function test_an_absurd_colspan_does_not_squeeze_the_other_columns(): void
    {
        $page = $this->render($this->table([
            [$this->cell('Whole row', PHP_INT_MAX)],
            ['a', 'b'],
            [$this->cell('negative', -3, -3), 'c'],
        ]))[0];

        $this->assertEqualsWithDelta(515.28, $this->boxOf($page, 'Whole')['w'], 0.02);
        $this->assertEqualsWithDelta(515.28 / 2, $this->boxOf($page, 'a')['w'], 0.02);
        $this->assertEqualsWithDelta(515.28 / 2, $this->boxOf($page, 'negative')['w'], 0.02);
    }

    public function test_a_short_row_is_completed_with_empty_boxes(): void
    {
        $page = $this->render($this->table([['a', 'b', 'c'], ['d']]))[0];

        $this->assertCount(6, $page['rects']);
    }

    public function test_spans_of_an_html_table(): void
    {
        $document = DocumentManager::openString(
            '<table><tr><th colspan="2">Name</th><th>Total</th></tr><tr><td>Ada</td><td>Lovelace</td><td>42</td></tr></table>',
            'html',
        );
        $page = $this->pdfPages((new PdfRenderer())->render($document))[0];

        $this->assertEqualsWithDelta($this->boxOf($page, '42')['x'], $this->boxOf($page, 'Total')['x'], 0.02);
    }

    /* ---------------------------------------------------------------
     | Column widths
     |--------------------------------------------------------------- */

    /**
     * @return array<string, array{list<float>, list<float>}>
     */
    public static function widths(): array
    {
        return [
            'all given'               => [[1.0, 2.0, 1.0], [0.25, 0.5, 0.25]],
            'sum of zero'             => [[0.0, 0.0, 0.0], [1 / 3, 1 / 3, 1 / 3]],
            'fewer than the columns'  => [[1.0, 3.0], [1 / 6, 3 / 6, 2 / 6]],
            'more than the columns'   => [[1.0, 1.0, 2.0, 4.0, 4.0], [0.25, 0.25, 0.5]],
            'negative'                => [[2.0, -5.0, 2.0], [1 / 3, 1 / 3, 1 / 3]],
            'not a number'            => [[1.0, NAN, INF], [1 / 3, 1 / 3, 1 / 3]],
        ];
    }

    /**
     * @param list<float> $widths
     * @param list<float> $expected shares of the content width
     */
    #[DataProvider('widths')]
    public function test_column_widths_fill_the_content_width(array $widths, array $expected): void
    {
        $table = $this->table([['a', 'b', 'c']]);
        $table->setColumnWidths($widths);

        $page = $this->render($table)[0];

        $this->assertCount(3, $page['rects']);

        foreach ($expected as $i => $share) {
            $this->assertEqualsWithDelta($share * 515.28, $page['rects'][$i]['w'], 0.02);
        }
    }

    public function test_widths_are_given_per_column_under_a_colspan(): void
    {
        $table = $this->table([[$this->cell('Name', 2), 'Total'], ['a', 'b', 'c']]);
        $table->setColumnWidths([1.0, 2.0, 1.0]);

        $page = $this->render($table)[0];

        $this->assertEqualsWithDelta(0.75 * 515.28, $this->boxOf($page, 'Name')['w'], 0.02);
        $this->assertEqualsWithDelta(0.5 * 515.28, $this->boxOf($page, 'b')['w'], 0.02);
    }

    /* ---------------------------------------------------------------
     | Cell content
     |--------------------------------------------------------------- */

    /**
     * @return array<string, array{string, string}>
     */
    public static function headerFonts(): array
    {
        return [
            'Helvetica'      => ['Helvetica', 'Helvetica-BoldOblique'],
            'Times'          => ['Times New Roman', 'Times-BoldItalic'],
            'Courier'        => ['Courier', 'Courier-BoldOblique'],
        ];
    }

    #[DataProvider('headerFonts')]
    public function test_an_italic_header_uses_a_standard_bold_font(string $family, string $font): void
    {
        $style = TextStyle::make()->setFontFamily($family)->setItalic();
        $page = $this->render($this->table([[$this->cell(new TextRun('Head', $style))], ['x']], true))[0];

        $this->assertSame([$font, 'Helvetica'], array_column($page['texts'], 'font'));
    }

    public function test_a_cell_keeps_the_styles_links_and_notes_of_its_runs(): void
    {
        $cell = new TableCell();
        $cell->addElement((new Paragraph())
            ->addRun(new TextRun('See '))
            ->addRun(new TextRun('the site', null, TextLink::make('https://example.org/')))
            ->addRun(new TextRun(' or ', null))
            ->addRun(new TextRun('call', TextStyle::make()->setBold(), null, new Footnote('Office hours only.'))));

        $page = $this->render($this->table([[$cell, 'other']]))[0];

        $box = $this->boxOf($page, 'See');
        $this->assertEqualsWithDelta(21.8, $box['h'], 0.05);
        $this->assertContains('Helvetica-Bold', array_column($page['texts'], 'font'));
        $this->assertSame(['https://example.org/'], array_column($page['links'], 'uri'));
        $this->assertGreaterThan($box['y'], $page['links'][0]['y1']);
        $this->assertLessThan($box['y'] + $box['h'], $page['links'][0]['y2']);

        $texts = array_column($page['texts'], 'text');
        $this->assertContains('[1]', $texts);
        $this->assertContains('[1] Office hours only.', $texts);
    }

    public function test_each_paragraph_of_a_cell_has_its_own_line(): void
    {
        $cell = $this->cell("first\nsecond");
        $cell->addElement((new Paragraph())->addRun(new TextRun('third')));
        $cell->addElement(new Paragraph());

        $page = $this->render($this->table([[$cell]]))[0];

        $this->assertSame(['first', 'second', 'third'], $this->pdfLines($page));
        $this->assertEqualsWithDelta(3 * 13.8 + 8.0, $page['rects'][0]['h'], 0.05);
    }

    #[RequiresPhpExtension('gd')]
    public function test_a_cell_is_as_tall_as_its_text_and_image(): void
    {
        $im = imagecreatetruecolor(40, 20);
        $this->assertNotFalse($im);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();

        $cell = $this->cell(self::LONG);
        $cell->addElement(Image::fromData($png, 'image/png', 40, 20));

        $page = $this->render($this->table([[$cell, 'b']]))[0];

        $box = $this->boxOf($page, 'A long');
        $this->assertCount(1, $page['images']);
        $this->assertEquals([40.0, 20.0], [$page['images'][0]['w'], $page['images'][0]['h']]);
        $this->assertGreaterThan($box['y'], $page['images'][0]['y']);

        foreach ($page['texts'] as $text) {
            if ($text['x'] < 100) {
                $this->assertLessThan($text['y'], $page['images'][0]['y'] + 20.0);
            }
        }
    }

    public function test_colours_of_a_table_are_css_colours(): void
    {
        $table = $this->table([['Head'], ['x']], true);
        $table->setStyle((new TableStyle())->setBorderColor('#ccc')->setHeaderBg('transparent'));

        $document = Document::make('pdf');
        $document->openSection()->addElement($table);
        $pdf = (new PdfRenderer())->render($document);

        preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', $pdf, $streams);
        $content = implode("\n", array_map(static fn (string $s): string => (string) @gzuncompress($s), $streams[1]));

        $this->assertStringContainsString('0.80 0.80 0.80 RG', $content);
        // No fill behind the header: only strokes.
        $this->assertStringNotContainsString("re\nB", $content);
    }
}
