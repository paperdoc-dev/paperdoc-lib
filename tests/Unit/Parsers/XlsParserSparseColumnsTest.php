<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * A sheet is turned into a table with one cell object per position: a
 * few-kilobyte file must not be able to ask for millions of them.
 */
class XlsParserSparseColumnsTest extends TestCase
{
    use LimitsMemory;
    use BuildsBiffWorkbooks;

    public function test_cell_beyond_the_last_column_of_the_format_is_ignored(): void
    {
        // BIFF8 sheets have 256 columns; the field is 16 bits wide.
        $body = $this->biffNumber(0, 0, 1.0) . $this->biffNumber(0, 1, 2.0)
            . $this->biffNumber(1, 0, 3.0) . $this->biffNumber(1, 1, 4.0)
            . $this->biffNumber(1, 300, 5.0)
            . $this->biffNumber(2, 65535, 6.0);

        $rows = $this->rowsOf($body);

        $this->assertSame([['1', '2'], ['3', '4']], $rows);
    }

    public function test_run_of_numbers_stops_at_the_last_column(): void
    {
        // MULRK: four integers from column 254 on, i.e. two too many.
        $values = '';
        foreach ([7, 8, 9, 10] as $value) {
            $values .= pack('vV', 0, ($value << 2) | 0x02);
        }

        $body = $this->biffNumber(0, 0, 1.0)
            . $this->biffRecord(0x00BD, pack('vv', 0, 254) . $values . pack('v', 257));

        $rows = $this->rowsOf($body);

        $this->assertCount(256, $rows[0]);
        $this->assertSame(['7', '8'], array_slice($rows[0], 254));
    }

    public function test_lone_far_cell_does_not_widen_every_row(): void
    {
        $body = '';
        for ($row = 0; $row < 300; $row++) {
            $body .= $this->biffNumber($row, 0, (float) $row);
        }
        $body .= $this->biffNumber(0, 255, 9.0);

        $rows = $this->rowsOf($body);

        // 300 rows of 256 cells for 301 values: the blank columns go.
        $this->assertCount(300, $rows);
        $this->assertSame(['0', '9'], $rows[0]);
        $this->assertSame(['1', ''], $rows[1]);
        $this->assertSame(['299', ''], $rows[299]);
    }

    public function test_scattered_sheet_that_cannot_fit_is_refused(): void
    {
        // One value per row, each time in another column: no column is
        // blank, and the table would have 256 cells for every value.
        $body = '';
        for ($row = 0; $row < 4096; $row++) {
            $body .= $this->biffRecord(0x027E, pack('vvvV', $row, $row % 256, 0, (1 << 2) | 0x02));
        }
        $xls = $this->biffWorkbook(['Scattered' => $body]);

        // A million cells: about 1 GiB, whatever the limit of this run is.
        $limit = ini_get('memory_limit');
        $this->leaveMemory(64);

        try {
            $this->parseXlsBytes($xls);
            $this->fail('The sheet was laid out as a table');
        } catch (ParserException $e) {
            $this->assertStringContainsString('Scattered', $e->getMessage());
        } finally {
            ini_set('memory_limit', (string) $limit);
        }
    }

    public function test_small_sparse_sheet_stays_rectangular(): void
    {
        $body = '';
        for ($row = 0; $row < 10; $row++) {
            $body .= $this->biffNumber($row, 0, (float) $row);
        }
        $body .= $this->biffNumber(4, 20, 9.0);

        $rows = $this->rowsOf($body);

        $this->assertSame(array_fill(0, 10, 21), array_map('count', $rows));
        $this->assertSame('9', $rows[4][20]);
        $this->assertSame('', $rows[0][20]);
    }

    /**
     * @return list<list<string>>
     */
    private function rowsOf(string $sheetBody): array
    {
        return array_values($this->sheetsOf($this->parseXlsBytes($this->biffWorkbook(['S' => $sheetBody]))))[0] ?? [];
    }
}
