<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\XlsParser;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * What the blank cells of a workbook may cost, all its sheets together,
 * and what happens when a sheet does not fit in memory: running out of it
 * is a fatal error the caller cannot catch.
 *
 * Each test has a process of its own: what the others left in a shared one
 * would decide how much memory is really left, and a fatal error would
 * take the whole run down.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class XlsParserGridMemoryTest extends TestCase
{
    use BuildsBiffWorkbooks;

    private string $memoryLimit;

    protected function setUp(): void
    {
        $this->memoryLimit = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
    }

    public function test_blank_columns_are_counted_over_the_whole_workbook(): void
    {
        // Each sheet alone is small enough to keep its 256 columns.
        $shapes = $this->shapesOf($this->sheetsWithAFarCell(3, 120));

        $this->assertSame(['120x256', '120x2', '120x2'], $shapes);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function workbooks(): iterable
    {
        yield '4 sheets, 13 kB' => [4];
        yield '13 sheets, 38 kB' => [13];
    }

    #[DataProvider('workbooks')]
    public function test_small_file_with_many_far_cells_fits_in_memory(int $sheets): void
    {
        $xls = $this->sheetsWithAFarCell($sheets, 195);
        $this->leaveMemory(64);

        $shapes = $this->shapesOf($xls);

        $this->assertSame(['195x256', ...array_fill(0, $sheets - 1, '195x2')], $shapes);
    }

    public function test_blank_columns_are_left_out_when_they_do_not_fit(): void
    {
        // 16 values in every row, the last one in column IV: few enough
        // blank cells per value, but 130 MB of them.
        $body = '';
        for ($row = 0; $row < 600; $row++) {
            for ($col = 0; $col < 15; $col++) {
                $body .= $this->biffNumber($row, $col, 1.0);
            }
            $body .= $this->biffNumber($row, 255, 2.0);
        }
        $xls = $this->biffWorkbook(['S' => $body]);
        $this->leaveMemory(64);

        $this->assertSame(['600x16'], $this->shapesOf($xls));
    }

    public function test_blank_columns_of_a_sheet_do_not_take_the_room_of_the_next_ones(): void
    {
        // The first sheet with its 256 columns leaves too little for the
        // others, which all fit without theirs.
        $xls = $this->sheetsWithAFarCell(60, 195);
        $this->leaveMemory(56);

        $this->assertSame(array_fill(0, 60, '195x2'), $this->shapesOf($xls));
    }

    public function test_dense_sheet_that_cannot_fit_is_refused(): void
    {
        // MULRK: 256 integers a row, no blank cell at all.
        $values = str_repeat(pack('vV', 0, (1 << 2) | 0x02), 256);
        $body = '';
        for ($row = 0; $row < 400; $row++) {
            $body .= $this->biffRecord(0x00BD, pack('vv', $row, 0) . $values . pack('v', 255));
        }
        $xls = $this->biffWorkbook(['Dense' => $body]);
        $this->leaveMemory(48);

        try {
            $this->parseXlsBytes($xls);
            $this->fail('100 000 cells were built in 48 MB');
        } catch (ParserException $e) {
            $this->assertStringContainsString('Dense', $e->getMessage());
        }
    }

    public function test_blank_columns_of_an_ordinary_sheet_are_kept(): void
    {
        // A list of 2,600 names and one note in column T.
        $body = '';
        for ($row = 0; $row < 2600; $row++) {
            $body .= $this->biffNumber($row, 0, (float) $row);
        }
        $body .= $this->biffNumber(0, 19, 7.0);

        $rows = array_values($this->sheetsOf($this->parseXlsBytes($this->biffWorkbook(['S' => $body]))))[0];

        $this->assertCount(2600, $rows);
        $this->assertCount(20, $rows[2599]);
        $this->assertSame('7', $rows[0][19]);
    }

    public function test_each_file_has_its_own_allowance(): void
    {
        // ParserFactory keeps one parser for the whole process.
        $path = tempnam(sys_get_temp_dir(), 'paperdoc_biff_');
        self::assertIsString($path);
        file_put_contents($path, $this->sheetsWithAFarCell(2, 120));
        $parser = new XlsParser();

        try {
            foreach (['first', 'second'] as $time) {
                $sheets = array_values($this->sheetsOf($parser->parse($path)));

                $this->assertCount(256, $sheets[0][0], $time);
                $this->assertCount(2, $sheets[1][0], $time);
            }
        } finally {
            unlink($path);
        }
    }

    /**
     * Sheets holding a column of numbers and one cell in column IV.
     */
    private function sheetsWithAFarCell(int $sheets, int $rows): string
    {
        $bodies = [];

        for ($sheet = 1; $sheet <= $sheets; $sheet++) {
            $body = '';
            for ($row = 0; $row < $rows; $row++) {
                $body .= $this->biffNumber($row, 0, (float) $row);
            }
            $bodies["S{$sheet}"] = $body . $this->biffNumber(0, 255, 9.0);
        }

        return $this->biffWorkbook($bodies);
    }

    /**
     * @return list<string> rows x columns of each sheet
     */
    private function shapesOf(string $xls): array
    {
        return array_map(
            static fn (array $rows): string => count($rows) . 'x' . count($rows[0]),
            array_values($this->sheetsOf($this->parseXlsBytes($xls))),
        );
    }

    /**
     * Lowers the memory limit to what is in use plus some megabytes.
     */
    private function leaveMemory(int $megabytes): void
    {
        ini_set('memory_limit', (string) (memory_get_usage(true) + $megabytes * 1024 * 1024));
    }
}
