<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\{DataProvider, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Document, Section, Table, TableRow};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\XlsxParser;
use Paperdoc\Renderers\XlsxRenderer;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * How the cells of a sheet, which are written one by one with an
 * optional reference, become the rectangular rows of a table — without
 * letting the references decide how much memory that takes.
 */
class XlsxParserSheetLayoutTest extends TestCase
{
    use LimitsMemory;
    use BuildsXlsxWorkbooks;

    /* -------------------------------------------------------------
     | Position of a cell
     | ------------------------------------------------------------- */

    public function test_cells_without_a_reference_follow_one_another(): void
    {
        $rows = $this->parseXlsxRows(
            '<row><c t="str"><v>id</v></c><c t="str"><v>name</v></c><c t="str"><v>amount</v></c></row>'
            . '<row><c><v>1</v></c><c t="str"><v>Alice</v></c><c><v>10.5</v></c></row>',
        );

        $this->assertSame([['id', 'name', 'amount'], ['1', 'Alice', '10.5']], $rows);
    }

    public function test_cell_without_a_reference_comes_after_the_previous_cell_even_a_blank_one(): void
    {
        $rows = $this->parseXlsxRows(
            '<row r="1"><c r="B1"><v>1</v></c><c><v>2</v></c><c s="3"/><c><v>4</v></c></row>',
        );

        $this->assertSame([['', '1', '2', '', '4']], $rows);
    }

    public function test_every_row_has_the_width_of_the_widest_one(): void
    {
        $rows = $this->parseXlsxRows(
            '<row r="1"><c r="A1" t="str"><v>Title</v></c></row>'
            . '<row r="2"><c r="A2"><v>1</v></c><c r="C2"><v>3</v></c></row>'
            . '<row r="3"/>'
            . '<row r="4"><c r="B4"><v>2</v></c></row>',
        );

        $this->assertSame([['Title', '', ''], ['1', '', '3'], ['', '', ''], ['', '2', '']], $rows);
    }

    public function test_cell_that_only_carries_a_format_does_not_widen_the_table(): void
    {
        $rows = $this->parseXlsxRows(
            '<row r="1"><c r="A1"><v>1</v></c><c r="B1"><v>2</v></c><c r="XFD1" s="4"/></row>',
        );

        $this->assertSame([['1', '2']], $rows);
    }

    public function test_column_of_empty_texts_is_kept(): void
    {
        $document = Document::make('xlsx');
        $table = new Table();
        $table->addRowFromArray(['a', 'b', '']);
        $table->addRowFromArray(['c', 'd', '']);
        $document->addSection((new Section('S'))->addElement($table));

        $rows = $this->parseXlsxRows('', $this->xlsxParts((new XlsxRenderer())->render($document)));

        $this->assertSame([['a', 'b', ''], ['c', 'd', '']], $rows);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function referencesOutsideOfASheet(): iterable
    {
        yield 'the column after XFD' => ['XFE1'];
        yield 'three letters' => ['ZZZ1'];
        yield 'five letters' => ['ZZZZZ1'];
        yield 'more letters than an integer holds' => ['AAAAAAAAAAAAAAAA1'];
    }

    #[DataProvider('referencesOutsideOfASheet')]
    public function test_cell_beyond_the_last_column_is_ignored(string $reference): void
    {
        $rows = $this->parseXlsxRows(
            '<row r="1"><c r="A1"><v>1</v></c><c r="' . $reference . '"><v>9</v></c></row>'
            . '<row r="2"><c r="A2"><v>2</v></c></row>',
        );

        $this->assertSame([['1'], ['2']], $rows);
    }

    public function test_last_column_of_a_sheet_is_read(): void
    {
        $rows = $this->parseXlsxRows('<row r="1"><c r="A1"><v>1</v></c><c r="XFD1"><v>9</v></c></row>');

        $this->assertCount(16384, $rows[0]);
        $this->assertSame('9', $rows[0][16383]);
    }

    /* -------------------------------------------------------------
     | Memory
     | ------------------------------------------------------------- */

    public function test_small_sparse_sheet_keeps_its_layout(): void
    {
        $markup = '';
        for ($r = 1; $r <= 10; $r++) {
            $markup .= "<row r=\"{$r}\"><c r=\"A{$r}\"><v>{$r}</v></c>" . ($r === 5 ? '<c r="Z5"><v>9</v></c>' : '') . '</row>';
        }

        $rows = $this->parseXlsxRows($markup);

        $this->assertSame(array_fill(0, 10, 26), array_map('count', $rows));
        $this->assertSame('9', $rows[4][25]);
    }

    public function test_lone_far_cell_does_not_widen_every_row(): void
    {
        $markup = '';
        for ($r = 1; $r <= 400; $r++) {
            $markup .= "<row r=\"{$r}\"><c r=\"A{$r}\"><v>{$r}</v></c>" . ($r === 200 ? '<c r="XFD200"><v>9</v></c>' : '') . '</row>';
        }

        $rows = $this->parseXlsxRows($markup);

        // 400 rows of 16 384 cells for 401 values: the blank columns go,
        // the values and their order stay.
        $this->assertCount(400, $rows);
        $this->assertSame(['1', ''], $rows[0]);
        $this->assertSame(['200', '9'], $rows[199]);
    }

    #[RunInSeparateProcess]
    public function test_room_for_blank_cells_follows_the_values_even_without_a_memory_limit(): void
    {
        // Two values in each of five sheets: 245 000 cells and 200 MB if
        // the sheets were laid out in full, for a file of 2 kB.
        $sheets = array_fill_keys(['A', 'B', 'C', 'D', 'E'], '<row r="1"><c r="A1"><v>1</v></c><c r="XFD1"><v>9</v></c></row><row r="2"/><row r="3"/>');

        $grids = $this->withMemoryLeft(null, fn (): array => $this->xlsxGrids($this->parseXlsx($sheets)));

        $this->assertSame(array_fill_keys(['A', 'B', 'C', 'D', 'E'], [['1', '9']]), $grids);
    }

    public function test_sheets_of_a_workbook_share_the_room_given_to_blank_cells(): void
    {
        // Each sheet alone is small enough to be laid out in full (three
        // rows of 16 384 cells, about 40 MB); thirty of them take a file
        // of a few kilobytes.
        $markup = '<row r="1"><c r="A1"><v>1</v></c><c r="XFD1"><v>9</v></c></row>'
            . '<row r="2"><c r="A2"><v>2</v></c></row><row r="3"><c r="A3"><v>3</v></c></row>';
        $sheets = [];
        for ($i = 1; $i <= 30; $i++) {
            $sheets["S{$i}"] = $markup;
        }

        $grids = $this->xlsxGrids($this->parseXlsx($sheets));

        $this->assertCount(30, $grids);
        $this->assertLessThan(60_000, array_sum(array_map(
            static fn (array $rows): int => array_sum(array_map('count', $rows)),
            $grids,
        )));

        foreach ($grids as $rows) {
            $values = array_map(static fn (array $row): array => array_values(array_filter($row, 'strlen')), $rows);
            $this->assertSame([['1', '9'], ['2'], ['3']], $values);
        }
    }

    /**
     * @return iterable<string, array{int|null, bool}>
     */
    public static function memoryLimits(): iterable
    {
        yield 'no limit' => [null, true];
        yield 'enough for every blank cell' => [512, true];
        yield 'not enough for every blank cell' => [64, false];
    }

    #[DataProvider('memoryLimits')]
    #[RunInSeparateProcess]
    public function test_sheets_built_alike_get_the_same_layout(?int $megabytes, bool $isExact): void
    {
        // An amount in column D of every row and one stray cell in column
        // AX: 20 000 positions for 402 values, four times.
        $markup = '';
        for ($r = 1; $r <= 400; $r++) {
            $markup .= "<row r=\"{$r}\"><c r=\"D{$r}\"><v>{$r}</v></c>" . ($r === 3 ? '<c r="AX3"><v>9</v></c>' : '') . '</row>';
        }

        $grids = $this->withMemoryLeft(
            $megabytes,
            fn (): array => $this->xlsxGrids($this->parseXlsx(array_fill_keys(['Jan', 'Feb', 'Mar', 'Apr'], $markup))),
        );

        $this->assertCount(4, $grids);
        $this->assertSame($grids['Jan'], $grids['Feb']);
        $this->assertSame($grids['Jan'], $grids['Mar']);
        $this->assertSame($grids['Jan'], $grids['Apr']);

        $this->assertCount(400, $grids['Jan']);
        $this->assertSame($isExact ? array_merge(array_fill(0, 3, ''), ['3'], array_fill(0, 45, ''), ['9']) : ['3', '9'], $grids['Jan'][2]);
    }

    public function test_very_sparse_sheet_does_not_cost_the_others_their_layout(): void
    {
        $far = '';
        for ($r = 1; $r <= 100; $r++) {
            $far .= "<row r=\"{$r}\"><c r=\"A{$r}\"><v>{$r}</v></c>" . ($r === 50 ? '<c r="XFD50"><v>9</v></c>' : '') . '</row>';
        }

        $grids = $this->xlsxGrids($this->parseXlsx([
            'Far' => $far,
            'Cover' => '<row r="1"/><row r="2"><c r="D2" t="str"><v>Title</v></c></row>',
        ]));

        $this->assertSame([2, 2], [count($grids['Far'][0]), count($grids['Far'][49])]);
        $this->assertSame([['', '', '', ''], ['', '', '', 'Title']], $grids['Cover']);
    }

    public function test_small_sheet_keeps_its_layout_among_many_sparse_ones(): void
    {
        $markup = '<row r="1"><c r="A1"><v>1</v></c><c r="XFD1"><v>9</v></c></row>'
            . '<row r="2"><c r="A2"><v>2</v></c></row><row r="3"><c r="A3"><v>3</v></c></row>';

        $grids = $this->xlsxGrids($this->parseXlsx(
            array_fill_keys(array_map(static fn (int $i): string => "S{$i}", range(1, 20)), $markup)
            + ['Cover' => '<row r="1"/><row r="2"><c r="D2" t="str"><v>Title</v></c></row>'],
        ));

        $this->assertSame([['1', '9'], ['2', ''], ['3', '']], $grids['S1']);
        $this->assertSame([['', '', '', ''], ['', '', '', 'Title']], $grids['Cover']);
    }

    public function test_blank_rows_cost_nothing_while_they_are_read(): void
    {
        $markup = '<row r="1"><c r="A1"><v>1</v></c></row>' . str_repeat('<row/>', 300_000);
        $path = tempnam(sys_get_temp_dir(), 'paperdoc_xlsx_');
        $this->assertIsString($path);

        try {
            $this->writeXlsx($path, ['S' => $markup]);
            unset($markup);

            $before = memory_get_usage();
            memory_reset_peak_usage();
            $document = (new XlsxParser())->parse($path);
            $peak = memory_get_peak_usage() - $before;
        } finally {
            unlink($path);
        }

        $this->assertSame(['S' => [['1']]], $this->xlsxGrids($document));
        // The part itself is 1.8 MB of markup; one object per row would
        // take 40 MB.
        $this->assertLessThan(8 * 1024 * 1024, $peak);
    }

    /**
     * @return iterable<string, array{string, int, 2?: int}>
     */
    public static function sheetsTooLargeForTheMemoryLeft(): iterable
    {
        // One value per row, each in another column: no column is blank,
        // and the table needs a cell for every crossing.
        $scattered = '';
        for ($r = 1; $r <= 1_500; $r++) {
            $scattered .= "<row r=\"{$r}\"><c r=\"" . self::columnName($r) . $r . '"><v>1</v></c></row>';
        }
        yield 'scattered values' => [$scattered, 1];

        // Nothing blank at all: a sheet that is simply too large.
        $dense = '<row>' . str_repeat('<c><v>1</v></c>', 50) . '</row>';
        yield 'dense sheet' => [$dense, 4_000];

        // A row of a table takes memory of its own, which counts when it
        // has a single cell: less than 64 MB of cells, more with the rows.
        yield 'one column' => ['<row><c><v>1</v></c></row>', 80_000];

        // The values alone, before any table is built, take more than
        // what is left.
        yield 'more rows than can be read' => ['<row><c r="F"><v>1</v></c></row>', 500_000];

        // Each sheet would fit on its own.
        yield 'dense sheets' => [$dense, 500, 4];
    }

    /**
     * In a process of its own, which starts with a known amount of memory
     * and is the only one to end if the limit is reached after all.
     */
    #[DataProvider('sheetsTooLargeForTheMemoryLeft')]
    #[RunInSeparateProcess]
    public function test_sheet_that_cannot_fit_in_memory_is_refused(string $rows, int $times, int $count = 1): void
    {
        $sheets = [];
        for ($i = 1; $i <= $count; $i++) {
            $sheets["Ledger {$i}"] = str_repeat($rows, $times);
        }

        try {
            $this->withMemoryLeft(64, fn (): DocumentInterface => $this->parseXlsx($sheets));
            $this->fail('A ParserException was expected.');
        } catch (ParserException $e) {
            $this->assertStringContainsString('Ledger', $e->getMessage());
            $this->assertStringContainsString('memory_limit', $e->getMessage());
        }
    }

    #[RunInSeparateProcess]
    public function test_dense_sheet_may_take_most_of_the_memory_left(): void
    {
        // 65 000 cells, about 53 MB of the 64.
        $markup = str_repeat('<row>' . str_repeat('<c><v>1</v></c>', 50) . '</row>', 1_300);

        $counts = $this->withMemoryLeft(64, function () use ($markup): array {
            $table = $this->parseXlsx(['S' => $markup])->getSections()[0]->getElements()[0];
            $this->assertInstanceOf(Table::class, $table);

            return array_map(static fn (TableRow $row): int => count($row->getCells()), $table->getRows());
        });

        $this->assertSame(array_fill(0, 1_300, 50), $counts);
    }

    /**
     * Runs something with a memory limit that leaves that many megabytes,
     * null for no limit.
     *
     * @template T
     * @param  callable(): T $run
     * @return T
     */
    private function withMemoryLeft(?int $megabytes, callable $run): mixed
    {
        $limit = (string) ini_get('memory_limit');
        $megabytes === null ? ini_set('memory_limit', '-1') : $this->leaveMemory($megabytes);

        try {
            return $run();
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /**
     * Name of the n-th column, counted from 1.
     */
    private static function columnName(int $n): string
    {
        $name = '';

        for (; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26) . $name;
        }

        return $name;
    }
}
