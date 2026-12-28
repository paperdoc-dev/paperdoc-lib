<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Contracts\DocumentElementInterface;
use Paperdoc\Document\{Blockquote, Document, Footnote, Heading, ListBlock, ListItem, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\{PageSetup, TextStyle};
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\Pdf\PdfEngine;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\TestCase;

/**
 * Where there is little room: labels, narrow columns, deeply nested lists,
 * big fonts right below small ones.
 */
class PdfRendererTightSpaceTest extends TestCase
{
    use ReadsPdfLayout;

    private function paragraph(string $text, ?float $size = null): Paragraph
    {
        return (new Paragraph())->addRun(new TextRun($text, $size !== null ? TextStyle::make()->setFontSize($size) : null));
    }

    /**
     * Baseline of the first piece starting with each text.
     *
     * @param  array{texts: list<array{x: float, y: float, font: string, size: float, text: string}>} $page
     * @return array<string, float>
     */
    private function baselines(array $page): array
    {
        return array_column(array_reverse($page['texts']), 'y', 'text');
    }

    /* ---------------------------------------------------------------
     | Big fonts
     |--------------------------------------------------------------- */

    public function test_a_list_item_in_a_big_font_is_clear_of_the_one_above(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addElement(ListBlock::make()
            ->addItem(ListItem::make('Price per month'))
            ->addItem(ListItem::make('99 EUR', TextStyle::make()->setFontSize(28.0)))
            ->addItem(ListItem::make('next'))
            ->addItem(ListItem::make('last')));

        $y = $this->baselines($this->pdfPages((new PdfRenderer())->render($document))[0]);

        // Capitals 28 * 0.718 high over descenders 12 * 0.2 deep.
        $this->assertGreaterThan(22.4, $y['• Price per month'] - $y['99 EUR']);
        $this->assertEqualsWithDelta(28.0 * 1.15, $y['99 EUR'] - $y['• next'], 0.02);
        $this->assertEqualsWithDelta(13.8, $y['• next'] - $y['• last'], 0.02);
    }

    public function test_a_big_first_item_is_clear_of_the_paragraph(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addText('Offer');
        $section->addElement(ListBlock::make()->addItem(ListItem::make('99 EUR', TextStyle::make()->setFontSize(48.0))));

        $y = $this->baselines($this->pdfPages((new PdfRenderer())->render($document))[0]);

        $this->assertGreaterThan(48.0 * 0.718, $y['Offer'] - $y['99 EUR']);
    }

    public function test_a_quoted_paragraph_in_a_big_font_is_clear_of_the_one_above(): void
    {
        $quote = new Blockquote();
        $quote->addElement($this->paragraph('small', 8.0));
        $quote->addElement($this->paragraph('BIG', 28.0));

        $document = Document::make('pdf');
        $document->openSection()->addElement($quote);

        $y = $this->baselines($this->pdfPages((new PdfRenderer())->render($document))[0]);

        $this->assertGreaterThan(28.0 * 0.718 + 8.0 * 0.2, $y['small'] - $y['BIG']);
    }

    /* ---------------------------------------------------------------
     | Deep indentation
     |--------------------------------------------------------------- */

    public function test_a_deeply_nested_list_keeps_room_for_its_text(): void
    {
        $text = rtrim(str_repeat('deep text here ', 200));
        $list = ListBlock::make()->addItem(ListItem::make($text));

        for ($i = 0; $i < 40; $i++) {
            $list = ListBlock::make()->addItem(ListItem::make('x')->addList($list));
        }

        $document = Document::make('pdf');
        $document->openSection()->addElement($list);

        $pages  = $this->pdfPages((new PdfRenderer())->render($document));
        $engine = new PdfEngine();

        $this->assertLessThan(5, count($pages));

        foreach ($pages as $page) {
            foreach ($page['texts'] as $drawn) {
                $end = $drawn['x'] + $engine->measureTextWidth(rtrim($drawn['text']), $drawn['font'], $drawn['size']);
                $this->assertLessThan(595.28 - 40.0 + 0.1, $end, $drawn['text']);
            }
        }
    }

    /* ---------------------------------------------------------------
     | Small pages
     |--------------------------------------------------------------- */

    /**
     * @param  \Closure(string): list<DocumentElementInterface> $content of each label
     * @return array{list<list<string>>, string} texts of each page, and the file
     */
    private function labels(\Closure $content, float $height = 82.0): array
    {
        $document = Document::make('pdf');

        foreach (['A', 'B'] as $name) {
            $section = Section::make($name)->setPageSetup(
                PageSetup::custom(176, $height)->setPadding(10)->setBackgroundColor('#ffffee'),
            );

            foreach ($content($name) as $element) {
                $section->addElement($element);
            }

            $document->addSection($section);
        }

        $pdf = (new PdfRenderer())->render($document);

        return [
            array_map(static fn (array $page): array => array_column($page['texts'], 'text'), $this->pdfPages($pdf)),
            $pdf,
        ];
    }

    public function test_the_heading_of_a_label_leaves_no_blank_page(): void
    {
        [$pages, $pdf] = $this->labels(static fn (string $name): array => [Heading::make("Label $name", 1)]);

        $this->assertSame([['Label A'], ['Label B']], $pages);

        // Each bookmark points to the page its heading is printed on.
        preg_match('/\/Kids \[([^\]]*)\]/', $pdf, $kids);
        preg_match_all('/(\d+) 0 R/', $kids[1] ?? '', $refs);
        preg_match_all('/\/Title \(Label ([AB])\).*?\/Dest \[(\d+) 0 R/s', $pdf, $m);
        $this->assertSame(array_combine(['A', 'B'], $refs[1]), array_combine($m[1], $m[2]));
    }

    public function test_the_heading_of_a_label_stays_whole_and_with_its_text(): void
    {
        [$pages] = $this->labels(static fn (string $name): array => [Heading::make("Label long enough $name", 1)]);
        $this->assertSame([['Label long', 'enough A'], ['Label long', 'enough B']], $pages);

        [$pages] = $this->labels(fn (string $name): array => [Heading::make("Label $name", 1), $this->paragraph('text')]);
        $this->assertSame([['Label A', 'text'], ['Label B', 'text']], $pages);
    }

    public function test_a_heading_with_a_note_fits_a_small_page(): void
    {
        [$pages] = $this->labels(static fn (string $name): array => [
            Heading::make("Label $name", 1)->addRun(new TextRun('!', null, null, new Footnote('note'))),
        ], 110.0);

        $this->assertSame(['Label A![1][1] note', 'Label B![2][2] note'], array_map('implode', $pages));
    }

    public function test_a_line_taller_than_the_page_leaves_no_blank_page(): void
    {
        [$pages] = $this->labels(fn (string $name): array => [$this->paragraph("Big $name", 40.0)], 50.0);

        $this->assertSame([['Big A'], ['Big B']], $pages);
    }

    public function test_a_tall_row_starts_on_the_first_page_of_a_label(): void
    {
        [$pages] = $this->labels(static function (string $name): array {
            $table = new Table();
            $table->addRowFromArray(["cell $name long text that wraps over several lines of the label"]);

            return [$table];
        }, 60.0);

        $this->assertStringStartsWith('cell A', $pages[0][0] ?? '');
        $this->assertNotContains([], $pages);
    }

    /* ---------------------------------------------------------------
     | Narrow cells
     |--------------------------------------------------------------- */

    public function test_nothing_crosses_the_right_edge_of_a_narrow_cell(): void
    {
        $bold    = TextStyle::make()->setBold();
        $noted   = new TextRun('Population', null, null, new Footnote('A note'));
        $indent  = new TextRun('                         indented', TextStyle::make()->setFontFamily('Courier'));
        $samples = [[new TextRun('mmmmmm', $bold), new TextRun('wwww')], [$noted], [$indent]];
        $table   = new Table();

        foreach ($samples as $runs) {
            $row = new TableRow();

            for ($i = 0; $i < 7; $i++) {
                $paragraph = new Paragraph();
                array_map($paragraph->addRun(...), $runs);
                $row->addCell((new TableCell())->addElement($paragraph));
            }

            $table->addRow($row);
        }

        $document = Document::make('pdf');
        $document->openSection()->addElement($table);

        $page   = $this->pdfPages((new PdfRenderer())->render($document))[0];
        $engine = new PdfEngine();
        $width  = $page['rects'][0]['w'];
        $drawn  = '';

        foreach ($page['texts'] as $text) {
            if (str_contains($text['text'], 'note')) {
                continue;
            }

            $edge = 40.0 + (floor(($text['x'] - 40.0) / $width) + 1) * $width - 4.0;
            $end  = $text['x'] + $engine->measureTextWidth($text['text'], $text['font'], $text['size']);

            $this->assertLessThan($edge + 0.05, $end, $text['text']);
            $drawn .= $text['text'];
        }

        $this->assertSame(7, substr_count($drawn, 'mmmmmmwwww'));
        $this->assertSame(7, substr_count($drawn, 'Population['));
        $this->assertSame(7, substr_count($drawn, 'indented'));
    }
}
