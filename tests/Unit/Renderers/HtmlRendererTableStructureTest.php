<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\{ParagraphStyle, TableStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Renderers\HtmlRenderer;

class HtmlRendererTableStructureTest extends TestCase
{
    private function render(Table $table): string
    {
        $section = Section::make('s');
        $section->addElement($table);
        $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

        $this->assertSame(1, preg_match('#<table.*</table>#s', $html, $match));

        return $match[0];
    }

    /**
     * @param list<array{string, bool}> $rows
     */
    private function table(array $rows): Table
    {
        $table = Table::make();

        foreach ($rows as [$text, $header]) {
            $table->addRowFromArray([$text], $header);
        }

        return $table;
    }

    public function test_leading_header_rows_share_one_thead(): void
    {
        $this->assertSame(
            "<table>\n<thead>\n<tr><th>2025</th></tr>\n<tr><th>Q1</th></tr>\n</thead>\n<tbody>\n<tr><td>10</td></tr>\n</tbody>\n</table>",
            $this->render($this->table([['2025', true], ['Q1', true], ['10', false]])),
        );
    }

    public function test_header_row_after_a_body_row_keeps_its_place(): void
    {
        $this->assertSame(
            "<table>\n<tr><td>apples</td></tr>\n<tr><th>Pears</th></tr>\n<tr><td>2</td></tr>\n</table>",
            $this->render($this->table([['apples', false], ['Pears', true], ['2', false]])),
        );
        $this->assertSame(
            "<table>\n<thead>\n<tr><th>A</th></tr>\n</thead>\n<tbody>\n<tr><td>1</td></tr>\n<tr><th>B</th></tr>\n<tr><td>2</td></tr>\n</tbody>\n</table>",
            $this->render($this->table([['A', true], ['1', false], ['B', true], ['2', false]])),
        );
    }

    public function test_single_header_row_is_unchanged(): void
    {
        $this->assertSame(
            "<table>\n<thead>\n<tr><th>A</th></tr>\n</thead>\n<tbody>\n<tr><td>1</td></tr>\n</tbody>\n</table>",
            $this->render($this->table([['A', true], ['1', false]])),
        );
        $this->assertSame("<table>\n<tr><td>1</td></tr>\n</table>", $this->render($this->table([['1', false]])));
    }

    public function test_header_only_table_and_empty_table(): void
    {
        $this->assertSame(
            "<table>\n<thead>\n<tr><th>A</th></tr>\n</thead>\n<tbody>\n</tbody>\n</table>",
            $this->render($this->table([['A', true]])),
        );
        $this->assertSame("<table>\n</table>", $this->render(Table::make()));
    }

    public function test_stripes_count_body_rows_only(): void
    {
        $table = $this->table([['A', true], ['B', true], ['1', false], ['2', false], ['C', true], ['3', false], ['4', false]]);
        $table->setStyle(TableStyle::make()->setHeaderBg(null)->setStripedBg('#eeeeee'));

        preg_match_all('#<tr( style="[^"]*")?><t[dh]>(.)#', $this->render($table), $rows);

        $this->assertSame(['A', 'B', '1', '2', 'C', '3', '4'], $rows[2]);
        $this->assertSame(['', '', '', ' style="background:#eeeeee"', '', '', ' style="background:#eeeeee"'], $rows[1]);
    }

    public function test_paragraphs_of_a_cell_are_not_glued(): void
    {
        $cell = (new TableCell())
            ->addElement((new Paragraph())->addRun(new TextRun('First.')))
            ->addElement((new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::RIGHT)))->addRun(new TextRun('Second.')));

        $html = $this->render(Table::make()->addRow((new TableRow())->addCell($cell)));

        $this->assertMatchesRegularExpression('#<td><p>First\.</p>\n<p style="text-align:right[^"]*">Second\.</p>\n</td>#', $html);
    }
}
