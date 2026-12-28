<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Paragraph, Table, TableCell, TableRow, TextRun};
use Paperdoc\Renderers\DocxRenderer;

/**
 * Structure Word requires of a table: every cell ends with a paragraph
 * and the grid has one column per column actually spanned by the rows.
 */
class DocxRendererTableStructureTest extends TestCase
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private function documentXml(Table ...$tables): \DOMXPath
    {
        $doc = Document::make('docx', 'Tables');
        $section = $doc->openSection();
        foreach ($tables as $table) {
            $section->addElement($table);
        }

        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_tbl_');

        try {
            file_put_contents($tmp, (new DocxRenderer())->render($doc));

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            @unlink($tmp);
        }

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS_W);

        return $xpath;
    }

    private function cell(string $text = '', int $colspan = 1, int $rowspan = 1): TableCell
    {
        $cell = (new TableCell())->setColspan($colspan)->setRowspan($rowspan);

        if ($text !== '') {
            $cell->addElement((new Paragraph())->addRun(new TextRun($text)));
        }

        return $cell;
    }

    private function row(TableCell ...$cells): TableRow
    {
        $row = new TableRow();
        foreach ($cells as $cell) {
            $row->addCell($cell);
        }

        return $row;
    }

    /**
     * @return list<int> values of an integer attribute over the nodes matched
     */
    private function ints(\DOMXPath $xpath, string $query, ?\DOMNode $context = null): array
    {
        $values = [];
        $nodes = $xpath->query($query, $context);
        $this->assertNotFalse($nodes);

        foreach ($nodes as $node) {
            $values[] = (int) $node->nodeValue;
        }

        return $values;
    }

    /**
     * @param list<list<TableCell>> $rows
     *
     * @return array{int, list<list<int>>} columns of the grid, and those covered by each cell of each row
     */
    private function layout(array $rows): array
    {
        $table = new Table();
        foreach ($rows as $cells) {
            $table->addRow($this->row(...$cells));
        }

        $xpath = $this->documentXml($table);

        $spans = [];
        $trs = $xpath->query('//w:tr');
        $this->assertNotFalse($trs);
        foreach ($trs as $tr) {
            $row = [];
            $tcs = $xpath->query('w:tc', $tr);
            $this->assertNotFalse($tcs);
            foreach ($tcs as $tc) {
                $this->assertGreaterThan(0, (int) $xpath->evaluate('string(w:tcPr/w:tcW/@w:w)', $tc), 'a cell has no width');
                $row[] = max(1, (int) $xpath->evaluate('string(w:tcPr/w:gridSpan/@w:val)', $tc));
            }
            $spans[] = $row;
        }

        return [count($this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w')), $spans];
    }

    private function assertEveryCellEndsWithAParagraph(\DOMXPath $xpath, int $expectedCells): void
    {
        $cells = $xpath->query('//w:tc');
        $this->assertNotFalse($cells);
        $this->assertCount($expectedCells, $cells);

        foreach ($cells as $cell) {
            $last = $xpath->query('*[last()]', $cell);
            $this->assertNotFalse($last);
            $this->assertSame('p', $last->item(0)?->localName, 'a table cell must end with a paragraph');
        }
    }

    public function test_cell_holding_only_a_nested_table_ends_with_a_paragraph(): void
    {
        $inner = new Table();
        $inner->addRow($this->row($this->cell('inner 1'), $this->cell('inner 2')));

        $outer = new Table();
        $outer->addRow($this->row(
            (new TableCell())->addElement($inner),
            $this->cell('plain'),
        ));

        $xpath = $this->documentXml($outer);

        // 2 outer cells + 2 inner cells
        $this->assertEveryCellEndsWithAParagraph($xpath, 4);
        $this->assertSame(1, (int) $xpath->evaluate('count(//w:tc/w:tbl)'));
    }

    public function test_cell_whose_last_block_is_a_nested_table_ends_with_a_paragraph(): void
    {
        $inner = new Table();
        $inner->addRow($this->row($this->cell('inner')));

        $outer = new Table();
        $outer->addRow($this->row(
            $this->cell('Outer label')->addElement($inner),
        ));

        $xpath = $this->documentXml($outer);

        $this->assertEveryCellEndsWithAParagraph($xpath, 2);

        $blocks = [];
        $children = $xpath->query('(//w:tc)[1]/*[not(self::w:tcPr)]');
        $this->assertNotFalse($children);
        foreach ($children as $child) {
            $blocks[] = $child->localName;
        }
        $this->assertSame(['p', 'tbl', 'p'], $blocks);
    }

    public function test_empty_cell_and_text_cell_keep_exactly_one_paragraph(): void
    {
        $table = new Table();
        $table->addRow($this->row($this->cell(), $this->cell('text')));

        $xpath = $this->documentXml($table);

        $this->assertEveryCellEndsWithAParagraph($xpath, 2);
        $this->assertSame(2, (int) $xpath->evaluate('count(//w:tc/w:p)'));
    }

    public function test_grid_has_one_column_per_grid_column_spanned(): void
    {
        $table = new Table();
        $table->addRow($this->row($this->cell('three', 3), $this->cell('one')));
        $table->addRow($this->row($this->cell('two', 2), $this->cell('two', 2)));

        $xpath = $this->documentXml($table);

        $this->assertSame([2340, 2340, 2340, 2340], $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w'));

        $rows = $xpath->query('//w:tr');
        $this->assertNotFalse($rows);
        $this->assertSame([7020, 2340], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(0)));
        $this->assertSame([4680, 4680], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(1)));
        $this->assertSame([3], $this->ints($xpath, 'w:tc/w:tcPr/w:gridSpan/@w:val', $rows->item(0)));
        $this->assertSame([2, 2], $this->ints($xpath, 'w:tc/w:tcPr/w:gridSpan/@w:val', $rows->item(1)));
    }

    public function test_span_reaching_past_the_last_column_does_not_widen_the_grid(): void
    {
        // <td colspan="100%"> (read as 100) is the usual way to write "the whole row".
        $table = new Table();
        $table->addRow($this->row($this->cell('a'), $this->cell('b'), $this->cell('c')));
        $table->addRow($this->row($this->cell('No result', 100)));
        $table->addRow($this->row($this->cell('Total'), $this->cell('9', 100)));

        $xpath = $this->documentXml($table);

        $this->assertSame([3120, 3120, 3120], $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w'));

        $rows = $xpath->query('//w:tr');
        $this->assertNotFalse($rows);
        $this->assertSame([3120, 3120, 3120], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(0)));
        $this->assertSame([9360], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(1)));
        $this->assertSame([3], $this->ints($xpath, 'w:tc/w:tcPr/w:gridSpan/@w:val', $rows->item(1)));
        $this->assertSame([3120, 6240], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(2)));
        $this->assertSame([2], $this->ints($xpath, 'w:tc/w:tcPr/w:gridSpan/@w:val', $rows->item(2)));
    }

    public function test_short_row_does_not_narrow_the_grid(): void
    {
        $table = new Table();
        $table->addRow($this->row($this->cell('alone')));
        $table->addRow($this->row($this->cell('two', 2), $this->cell('two', 2)));

        $xpath = $this->documentXml($table);

        $this->assertSame([2340, 2340, 2340, 2340], $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w'));
        $this->assertSame([2340, 4680, 4680], $this->ints($xpath, '//w:tc/w:tcPr/w:tcW/@w:w'));
    }

    public function test_group_title_beside_a_rowspan_keeps_its_colspan(): void
    {
        // <th rowspan="2">Name</th><th colspan="3">Scores</th>, then the
        // three columns of the group.
        $this->assertSame([4, [[1, 3], [1, 1, 1]]], $this->layout([
            [$this->cell('Name', 1, 2), $this->cell('Scores', 3)],
            [$this->cell('Math'), $this->cell('Phys'), $this->cell('Chem')],
        ]));
    }

    public function test_table_made_only_of_rowspan_groups_keeps_its_colspans(): void
    {
        $this->assertSame([3, [[1, 2], [1, 1], [1, 2], [1, 1]]], $this->layout([
            [$this->cell('Address', 1, 2), $this->cell('12 Main street', 2)],
            [$this->cell('Paris'), $this->cell('75001')],
            [$this->cell('Phone', 1, 2), $this->cell('Two numbers', 2)],
            [$this->cell('home'), $this->cell('01')],
        ]));
    }

    public function test_shorter_row_does_not_reduce_the_colspans_of_a_wider_one(): void
    {
        $this->assertSame([4, [[2, 2], [1, 1, 1]]], $this->layout([
            [$this->cell('A', 2), $this->cell('B', 2)],
            [$this->cell('a'), $this->cell('b'), $this->cell('c')],
        ]));
    }

    public function test_colspan_wider_than_the_rest_of_the_table_stops_at_its_edge(): void
    {
        $this->assertSame([5, [[1, 1, 1, 1, 1], [5], [1, 4]]], $this->layout([
            [$this->cell('a'), $this->cell('b'), $this->cell('c'), $this->cell('d'), $this->cell('e')],
            [$this->cell('No result', 10)],
            [$this->cell('Total'), $this->cell('9', 10)],
        ]));
    }

    public function test_colspan_over_the_columns_word_allows_adds_no_empty_column(): void
    {
        $this->assertSame([2, [[1, 1]]], $this->layout([[$this->cell('Label'), $this->cell('v', 100)]]));
        $this->assertSame([2, [[1, 1]]], $this->layout([[$this->cell('v', 100), $this->cell('Label')]]));
        $this->assertSame([3, [[1, 1, 1]]], $this->layout([
            [$this->cell('a', 100), $this->cell('b', 100), $this->cell('c', 100)],
        ]));
        $this->assertSame([3, [[1, 1, 1], [2, 1]]], $this->layout([
            [$this->cell('a'), $this->cell('b'), $this->cell('c')],
            [$this->cell('title', 100), $this->cell('last')],
        ]));
    }

    public function test_grid_never_exceeds_the_columns_word_allows(): void
    {
        // 60 columns asked for by two cells, and four cells after them.
        $cells = [$this->cell('a', 30), $this->cell('b', 30)];
        for ($i = 0; $i < 4; $i++) {
            $cells[] = $this->cell('c' . $i);
        }

        $this->assertSame([63, [[30, 29, 1, 1, 1, 1]]], $this->layout([$cells]));
    }

    public function test_absurd_colspan_does_not_exhaust_memory(): void
    {
        $table = new Table();
        $table->addRow($this->row($this->cell('first', 2_000_000_000), $this->cell('second', PHP_INT_MAX)));
        $table->addRow($this->row($this->cell('negative', -5), $this->cell('zero', 0)));

        $xpath = $this->documentXml($table);

        $grid = $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w');
        $this->assertLessThanOrEqual(63, count($grid));
        $this->assertSame(9360, array_sum($grid));

        foreach ($this->ints($xpath, '//w:gridSpan/@w:val') as $span) {
            $this->assertGreaterThan(1, $span);
            $this->assertLessThanOrEqual(count($grid), $span);
        }
    }

    public function test_title_row_spanning_a_wide_table_covers_all_its_columns(): void
    {
        $cells = [];
        for ($i = 0; $i < 80; $i++) {
            $cells[] = $this->cell('c' . $i);
        }

        $table = new Table();
        $table->addRow($this->row($this->cell('title', 80)));
        $table->addRow($this->row(...$cells));

        $xpath = $this->documentXml($table);

        $this->assertCount(80, $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w'));
        $this->assertSame([80], $this->ints($xpath, '//w:gridSpan/@w:val'));
        $this->assertSame(9360, $this->ints($xpath, '//w:tc/w:tcPr/w:tcW/@w:w')[0]);
    }

    public function test_column_widths_given_per_grid_column_are_honoured_with_colspan(): void
    {
        $table = (new Table())->setColumnWidths([100, 100, 200]);
        $table->addRow($this->row($this->cell('span', 2), $this->cell('c')));
        $table->addRow($this->row($this->cell('a'), $this->cell('b'), $this->cell('c')));

        $xpath = $this->documentXml($table);

        $this->assertSame([2340, 2340, 4680], $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w'));

        $rows = $xpath->query('//w:tr');
        $this->assertNotFalse($rows);
        $this->assertSame([4680, 4680], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(0)));
        $this->assertSame([2340, 2340, 4680], $this->ints($xpath, 'w:tc/w:tcPr/w:tcW/@w:w', $rows->item(1)));
    }

    public function test_fewer_column_widths_than_grid_columns_never_gives_a_zero_width_column(): void
    {
        // Two widths (one per cell of the longest row) for a grid of four.
        $table = (new Table())->setColumnWidths([300, 100]);
        $table->addRow($this->row($this->cell('three', 3), $this->cell('one')));

        $xpath = $this->documentXml($table);

        $this->assertSame([2340, 2340, 2340, 2340], $this->ints($xpath, '//w:tblGrid/w:gridCol/@w:w'));
        $this->assertSame([7020, 2340], $this->ints($xpath, '//w:tc/w:tcPr/w:tcW/@w:w'));
    }
}
