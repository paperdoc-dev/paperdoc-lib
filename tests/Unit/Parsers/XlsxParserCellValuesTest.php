<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Parsers\XlsxParser;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;

/**
 * The text of a cell, from what its markup holds.
 */
class XlsxParserCellValuesTest extends TestCase
{
    use BuildsXlsxWorkbooks;

    /* -------------------------------------------------------------
     | Strings
     | ------------------------------------------------------------- */

    public function test_phonetic_reading_of_a_shared_string_is_not_part_of_its_text(): void
    {
        $rows = $this->rowsWithSharedStrings(
            ['<t>東京</t><rPh sb="0" eb="2"><t>トウキョウ</t></rPh><phoneticPr fontId="1"/>'],
            '<row r="1"><c r="A1" t="s"><v>0</v></c></row>',
        );

        $this->assertSame([['東京']], $rows);
    }

    public function test_text_of_a_formatted_string_is_the_text_of_its_runs(): void
    {
        $runs = '<r><t xml:space="preserve">Total </t></r><r><rPr><b/></rPr><t>2026</t></r>';

        $rows = $this->rowsWithSharedStrings(
            [$runs],
            '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is>' . $runs . '</is></c><c r="C1" t="inlineStr"><is><t>plain</t></is></c></row>',
        );

        $this->assertSame([['Total 2026', 'Total 2026', 'plain']], $rows);
    }

    public function test_empty_shared_string_does_not_shift_the_next_ones(): void
    {
        $rows = $this->rowsWithSharedStrings(
            ['<t>first</t>', '', '<t></t>', '<t>last</t>'],
            '<row r="1"><c r="A1" t="s"><v>3</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>0</v></c></row>',
        );

        $this->assertSame([['last', '', '', 'first']], $rows);
    }

    public function test_shared_strings_take_the_memory_of_their_text(): void
    {
        // 200 000 strings in less than 10 kB of file.
        $path = tempnam(sys_get_temp_dir(), 'paperdoc_xlsx_');
        $this->assertIsString($path);

        try {
            $this->writeXlsx($path, ['S' => '<row r="1"><c r="A1" t="s"><v>199999</v></c></row>'], [
                'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst xmlns="' . self::XLSX_NS . '">'
                    . str_repeat('<si/>', 199_999) . '<si><t>end</t></si></sst>',
            ]);

            $before = memory_get_usage();
            memory_reset_peak_usage();
            $document = (new XlsxParser())->parse($path);
            $peak = memory_get_peak_usage() - $before;
        } finally {
            unlink($path);
        }

        $this->assertSame(['S' => [['end']]], $this->xlsxGrids($document));
        // The part is 1 MB of markup; one object per entry would take
        // more than 20 MB.
        $this->assertLessThan(6 * 1024 * 1024, $peak);
    }

    /* -------------------------------------------------------------
     | Numbers
     | ------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function storedNumbers(): iterable
    {
        // The 17 digits of a double, as Excel saves them.
        yield 'noise after 4.35' => ['4.3499999999999996', '4.35'];
        yield 'noise after 0.1 + 0.2' => ['0.30000000000000004', '0.3'];
        yield 'noise on a negative number' => ['-1234567.8899999999', '-1234567.89'];
        yield 'noise around an integer' => ['434.99999999999994', '435'];
        yield 'small number with an exponent' => ['8.0000000000000002E-2', '0.08'];
        yield 'exponent written by LibreOffice' => ['2.5E-005', '0.000025'];
        yield 'integer with an exponent' => ['1.2E3', '1200'];

        // Magnitudes that are shown with an exponent anyway.
        yield 'very large' => ['1E+20', '1E+20'];
        yield 'very large, with decimals' => ['1.2300000000000001E+20', '1.23E+20'];
        yield 'very small' => ['1.5000000000000001E-11', '1.5E-11'];

        // Everything else is returned as it is written.
        yield 'integer' => ['42', '42'];
        yield 'trailing zeros' => ['29.90', '29.90'];
        yield 'fifteen digits' => ['123456789.012345', '123456789.012345'];
        yield 'identifier longer than a double holds' => ['1234567890123456789', '1234567890123456789'];
        yield 'leading zeros' => ['01230', '01230'];
        yield 'plus sign' => ['+33123456789', '+33123456789'];
        yield 'beyond the range of a double' => ['1E999', '1E999'];
        yield 'not a number' => ['n/a', 'n/a'];
    }

    #[DataProvider('storedNumbers')]
    public function test_number_reads_as_a_spreadsheet_shows_it(string $stored, string $expected): void
    {
        $this->assertSame([[$expected, $expected]], $this->parseXlsxRows(
            "<row r=\"1\"><c r=\"A1\"><v>{$stored}</v></c><c r=\"B1\" t=\"n\"><v>{$stored}</v></c></row>",
        ));
    }

    public function test_text_that_looks_like_a_number_is_left_alone(): void
    {
        $rows = $this->rowsWithSharedStrings(
            ['<t>4.3499999999999996</t>'],
            '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="str"><v>8.0000000000000002E-2</v></c><c r="C1" t="inlineStr"><is><t>1e5</t></is></c></row>',
        );

        $this->assertSame([['4.3499999999999996', '8.0000000000000002E-2', '1e5']], $rows);
    }

    public function test_booleans_and_errors(): void
    {
        $this->assertSame([['TRUE', 'FALSE', '#DIV/0!']], $this->parseXlsxRows(
            '<row r="1"><c r="A1" t="b"><v>1</v></c><c r="B1" t="b"><v>0</v></c><c r="C1" t="e"><v>#DIV/0!</v></c></row>',
        ));
    }

    /**
     * @param  list<string> $items content of each `<si>`
     * @return list<list<string>>
     */
    private function rowsWithSharedStrings(array $items, string $rows): array
    {
        $markup = implode('', array_map(static fn (string $item): string => "<si>{$item}</si>", $items));

        return $this->parseXlsxRows($rows, [
            'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst xmlns="' . self::XLSX_NS . '">' . $markup . '</sst>',
        ]);
    }
}
