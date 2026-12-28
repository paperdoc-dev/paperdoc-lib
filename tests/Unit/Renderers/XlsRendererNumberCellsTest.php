<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table};
use Paperdoc\Renderers\XlsRenderer;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * Columns of computed values stay columns of numbers: a sum skips the
 * cells stored as texts.
 */
class XlsRendererNumberCellsTest extends TestCase
{
    use BuildsBiffWorkbooks;

    private const NUMBER = 0x0203;

    private const LABELSST = 0x00FD;

    /**
     * @return iterable<string, array{string}>
     */
    public static function computedValues(): iterable
    {
        yield 'Python float' => ['13.436424411240122'];
        yield 'negative' => ['-13.436424411240122'];
        yield 'binary noise' => ['0.30000000000000004'];
        yield 'below one' => ['0.12345678901234567'];
        yield 'PostgreSQL average' => ['2.3333333333333333'];
        yield 'PostgreSQL average, whole' => ['4.5000000000000000'];
        yield 'PostgreSQL division' => ['0.66666666666666666667'];
        yield '15-digit integer part' => ['123456789012345.6789'];
        yield 'small Python float' => ['1.5e-07'];
        yield 'small spreadsheet number' => ['1.5E-11'];
        yield 'large spreadsheet number' => ['-6.02E+23'];
    }

    #[DataProvider('computedValues')]
    public function test_computed_value_is_a_number_cell(string $text): void
    {
        $cells = $this->cellsOf($this->render($text));

        $this->assertSame([self::NUMBER], array_column($cells, 'type'));
        $this->assertSame(pack('e', (float) $text), substr($cells[0]['data'], 6));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codes(): iterable
    {
        yield 'no decimals' => ['1e-05'];
        yield 'no sign' => ['1.5e5'];
        yield 'mantissa of several digits' => ['12.5E+3'];
        yield 'too large for a number cell' => ['1.5E+999'];
        yield '16-digit integer part' => ['1234567890123456.5'];
        yield '16 digits, last one zero' => ['4111111111111110'];
    }

    #[DataProvider('codes')]
    public function test_code_with_digits_stays_a_text(string $text): void
    {
        $xls = $this->render($text);

        $this->assertSame([self::LABELSST], array_column($this->cellsOf($xls), 'type'));
        $this->assertSame(['S' => [[$text]]], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_number_cells_of_a_workbook_saved_again(): void
    {
        $numbers = [42.0, -7.0, 0.1 + 0.2, 1234567.89, 13.436424411240122, 999999999999999.0,
            1.0e-10, 1.5e-11, 1.0e21, 6.02e23, -1.0e300];

        $body = '';
        foreach ($numbers as $row => $number) {
            $body .= $this->biffNumber($row, 0, $number);
        }

        $read = $this->parseXlsBytes($this->biffWorkbook(['S' => $body]));
        $xls = (new XlsRenderer())->render($read);

        $this->assertSame(
            array_fill(0, count($numbers), self::NUMBER),
            array_column($this->cellsOf($xls), 'type'),
        );
        $this->assertSame($this->sheetsOf($read), $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_long_integers_of_a_workbook_saved_again_keep_their_digits(): void
    {
        // From 16 digits on nothing tells them from a card number or an
        // identifier once they are text: they are saved as one.
        $body = $this->biffNumber(0, 0, 1.0e15)
            . $this->biffNumber(1, 0, 12345678901234500.0)
            . $this->biffNumber(2, 0, 1.23456789012345e17);

        $xls = (new XlsRenderer())->render($this->parseXlsBytes($this->biffWorkbook(['S' => $body])));

        $this->assertSame(array_fill(0, 3, self::LABELSST), array_column($this->cellsOf($xls), 'type'));
        $this->assertSame(
            ['S' => [['1000000000000000'], ['12345678901234500'], ['123456789012345000']]],
            $this->sheetsOf($this->parseXlsBytes($xls)),
        );
    }

    private function render(string $cell): string
    {
        $table = Table::make();
        $table->addRowFromArray([$cell]);

        $section = Section::make('S');
        $section->addElement($table);

        return (new XlsRenderer())->render(Document::make('xls')->addSection($section));
    }

    /**
     * The cell records of a workbook.
     *
     * @return list<array{type: int, data: string}>
     */
    private function cellsOf(string $xls): array
    {
        return array_values(array_filter(
            $this->biffRecordsOf($xls),
            static fn (array $record): bool => in_array($record['type'], [self::NUMBER, self::LABELSST], true),
        ));
    }
}
