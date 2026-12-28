<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Document, Footnote, Paragraph, Table, TableCell, TableRow, TextRun};
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\DocumentManager;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\TestCase;

/**
 * Merged cells of the documents saved by Paperdoc 1.1.5: read from a DOCX
 * or a PPTX, their rows also hold an empty cell wherever another one spans.
 */
class PdfRendererStoredTablesTest extends TestCase
{
    use ReadsPdfLayout;

    private function cell(string $text, int $colspan = 1, int $rowspan = 1, ?Footnote $note = null): TableCell
    {
        return (new TableCell())
            ->addElement((new Paragraph())->addRun(new TextRun($text, null, null, $note)))
            ->setColspan($colspan)
            ->setRowspan($rowspan);
    }

    /**
     * Column of each text, given the ones of the first row.
     *
     * @param  list<list<TableCell>> $rows
     * @return array{array<string, int|false>, int} column by text, number of boxes
     */
    private function columns(array $rows): array
    {
        $table = new Table();

        foreach ($rows as $cells) {
            $row = new TableRow();

            foreach ($cells as $cell) {
                $row->addCell($cell);
            }

            $table->addRow($row);
        }

        $document = Document::make('pdf');
        $document->openSection()->addElement($table);
        $document = DocumentManager::openJson(DocumentManager::toJson($document));

        $page = $this->pdfPages((new PdfRenderer())->render($document))[0];
        $x    = array_column($page['texts'], 'x', 'text');

        return [
            array_map(static fn (float $at): int|false => array_search($at, array_slice(array_values($x), 0, count($rows[0])), true), $x),
            count($page['rects']),
        ];
    }

    public function test_an_empty_cell_under_a_vertical_merge_takes_no_column(): void
    {
        [$columns, $boxes] = $this->columns([
            [$this->cell('H1'), $this->cell('H2'), $this->cell('H3')],
            [$this->cell('Group', 1, 2), $this->cell('x1'), $this->cell('10')],
            [$this->cell(''), $this->cell('x2'), $this->cell('20')],
            [$this->cell('Last'), $this->cell('x3'), $this->cell('30')],
        ]);

        $this->assertSame(
            ['H1' => 0, 'H2' => 1, 'H3' => 2, 'Group' => 0, 'x1' => 1, 10 => 2, 'x2' => 1, 20 => 2, 'Last' => 0, 'x3' => 1, 30 => 2],
            $columns,
        );
        $this->assertSame(11, $boxes);
    }

    public function test_a_merge_of_several_columns_and_rows(): void
    {
        [$columns, $boxes] = $this->columns([
            [$this->cell('H1'), $this->cell('H2'), $this->cell('H3')],
            [$this->cell('x1'), $this->cell('Block', 2, 2)],
            [$this->cell('x2'), $this->cell('', 2)],
        ]);

        $this->assertSame(['H1' => 0, 'H2' => 1, 'H3' => 2, 'x1' => 0, 'Block' => 1, 'x2' => 0], $columns);
        $this->assertSame(6, $boxes);
    }

    public function test_the_empty_cells_beside_a_horizontal_merge_take_no_column(): void
    {
        [$columns, $boxes] = $this->columns([
            [$this->cell('H1'), $this->cell('H2'), $this->cell('H3')],
            [$this->cell('Wide', 2), $this->cell(''), $this->cell('x')],
            [$this->cell('Tall', 1, 2), $this->cell('b'), $this->cell('c')],
            [$this->cell(''), $this->cell('d'), $this->cell('e')],
        ]);

        $this->assertSame(
            ['H1' => 0, 'H2' => 1, 'H3' => 2, 'Wide' => 0, 'x' => 2, 'Tall' => 0, 'b' => 1, 'c' => 2, 'd' => 1, 'e' => 2],
            $columns,
        );
        $this->assertSame(10, $boxes);
    }

    /**
     * What an HTML table means: the row under a rowspan does not repeat it,
     * its first cell is the one beside it, empty or not.
     */
    public function test_an_empty_cell_beside_a_rowspan_keeps_its_column(): void
    {
        [$columns, $boxes] = $this->columns([
            [$this->cell('H1'), $this->cell('H2'), $this->cell('H3')],
            [$this->cell('Group', 1, 2), $this->cell('x1'), $this->cell('10')],
            [$this->cell(''), $this->cell('20')],
        ]);

        $this->assertSame(['H1' => 0, 'H2' => 1, 'H3' => 2, 'Group' => 0, 'x1' => 1, 10 => 2, 20 => 2], $columns);
        $this->assertSame(8, $boxes);
    }

    /**
     * Nothing is dropped from the second row, which is then laid out like
     * any other: the wide cell stops at the one spanning down.
     */
    public function test_merges_that_cross_add_no_column(): void
    {
        [$columns, $boxes] = $this->columns([
            [$this->cell('a'), $this->cell('b', 1, 2), $this->cell('c')],
            [$this->cell('wide', 3), $this->cell('z')],
        ]);

        $this->assertSame(['a' => 0, 'b' => 1, 'c' => 2, 'wide' => 0, 'z' => 2], $columns);
        $this->assertSame(5, $boxes);
    }

    public function test_a_cell_with_something_to_show_is_never_dropped(): void
    {
        [$columns] = $this->columns([
            [$this->cell('Group', 1, 2), $this->cell('a')],
            [$this->cell('b'), $this->cell('c')],
        ]);
        $this->assertSame(['Group' => 0, 'a' => 1, 'b' => 1, 'c' => false], $columns);

        [$columns] = $this->columns([
            [$this->cell('Group', 1, 2), $this->cell('a')],
            [$this->cell('', 1, 1, new Footnote('kept')), $this->cell('c')],
        ]);
        $this->assertArrayHasKey('[1] kept', $columns);
        $this->assertSame(1, $columns['[1]']);

        [$columns] = $this->columns([
            [$this->cell('H1'), $this->cell('H2'), $this->cell('H3')],
            [$this->cell('Wide', 2), $this->cell('full'), $this->cell('x')],
        ]);
        $this->assertSame(2, $columns['full']);
        $this->assertArrayHasKey('x', $columns);
    }
}
