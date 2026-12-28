<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * Text given to numeric cells: what a spreadsheet shows for the value
 * (15 significant digits), not the binary expansion of the double.
 */
class XlsParserNumberFormatTest extends TestCase
{
    use BuildsBiffWorkbooks;

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function numbers(): iterable
    {
        yield 'zero' => [0.0, '0'];
        yield 'negative zero' => [-0.0, '0'];
        yield 'integer' => [42.0, '42'];
        yield 'negative integer' => [-7.0, '-7'];
        yield 'two decimals' => [1234567.89, '1234567.89'];
        yield 'product of decimals' => [19.99 * 3, '59.97'];
        yield 'sum of decimals' => [0.1 + 0.2, '0.3'];
        yield 'negative decimal' => [-1234.5, '-1234.5'];
        yield 'small, plain notation' => [0.000025, '0.000025'];
        yield 'small with 12 digits' => [0.000123456789012, '0.000123456789012'];
        yield 'ten decimals' => [1.0e-10, '0.0000000001'];
        yield 'more than ten decimals' => [1.5e-11, '1.5E-11'];
        yield '15-digit integer' => [999999999999999.0, '999999999999999'];
        yield '16-digit integer' => [1234567890123456.0, '1234567890123456'];
        yield 'largest exact integer' => [9007199254740991.0, '9007199254740991'];
        yield 'first inexact integer' => [9007199254740992.0, '9007199254740992'];
        yield '17 digits typed in a spreadsheet' => [12345678901234500.0, '12345678901234500'];
        yield '18 digits typed in a spreadsheet' => [1.23456789012345e17, '123456789012345000'];
        yield '20 digits typed in a spreadsheet' => [-1.23456789012345e19, '-12345678901234500000'];
        yield 'beyond exact integers' => [1.2345678901234567e19, '12345678901234567000'];
        yield 'power of ten' => [1.0e20, '100000000000000000000'];
        yield 'fraction of a large number' => [1000000000000000.5, '1000000000000000.5'];
        yield '22 digits' => [1.0e21, '1.0E+21'];
        yield 'huge' => [1.0e300, '1.0E+300'];
        yield 'huge negative' => [-1.0e300, '-1.0E+300'];
        yield 'not a number' => [NAN, 'NaN'];
        yield 'infinity' => [INF, 'INF'];
        yield 'negative infinity' => [-INF, '-INF'];
    }

    #[DataProvider('numbers')]
    public function test_number_cell_text(float $stored, string $expected): void
    {
        $document = $this->parseXlsBytes($this->biffWorkbook(['S' => $this->biffNumber(0, 0, $stored)]));

        $this->assertSame([[$expected]], array_values($this->sheetsOf($document))[0]);
    }

    public function test_large_integers_give_the_stored_number_back(): void
    {
        $numbers = [9007199254740994.0, 1.2345678901234567e16, 9.9999999999999998e16, 1.0e17,
            8.7654321098765432e17, 9223372036854775807.0, 1.8446744073709552e19, 9.9999999999999987e20];

        $body = '';
        foreach ($numbers as $row => $number) {
            $body .= $this->biffNumber($row, 0, $number);
        }

        $texts = array_column(array_values($this->sheetsOf($this->parseXlsBytes($this->biffWorkbook(['S' => $body]))))[0], 0);

        foreach ($numbers as $row => $number) {
            $this->assertMatchesRegularExpression('/^\d{16,21}$/', $texts[$row]);
            $this->assertSame($number, (float) $texts[$row]);
        }
    }

    public function test_text_does_not_depend_on_the_locale(): void
    {
        $locale = setlocale(LC_NUMERIC, '0');

        if (setlocale(LC_NUMERIC, 'fr_FR.UTF-8', 'de_DE.UTF-8', 'fr_FR', 'de_DE') === false) {
            $this->markTestSkipped('No locale with a decimal comma on this system.');
        }

        try {
            $body = $this->biffNumber(0, 0, 1.5e-11) . $this->biffNumber(1, 0, 1000000000000000.5) . $this->biffNumber(2, 0, 0.5);
            $sheets = $this->sheetsOf($this->parseXlsBytes($this->biffWorkbook(['S' => $body])));
        } finally {
            setlocale(LC_NUMERIC, (string) $locale);
        }

        $this->assertSame(['S' => [['1.5E-11'], ['1000000000000000.5'], ['0.5']]], $sheets);
    }

    public function test_compact_number_records(): void
    {
        // RK values: a 30-bit integer or the high 30 bits of a double,
        // either of them optionally divided by 100.
        $rk = fn (int $row, int $value): string => $this->biffRecord(0x027E, pack('vvvV', $row, 0, 0, $value));

        $document = $this->parseXlsBytes($this->biffWorkbook(['S' => $rk(0, (12345 << 2) | 0x02)
            . $rk(1, (12345 << 2) | 0x03)
            . $rk(2, ((-5 << 2) & 0xFFFFFFFC) | 0x02)
            . $rk(3, 0x3FE00000)            // 0.5
            . $rk(4, 0x40040000 | 0x01),    // 2.5 / 100
        ]));

        $this->assertSame(
            ['12345', '123.45', '-5', '0.5', '0.025'],
            array_column(array_values($this->sheetsOf($document))[0], 0),
        );
    }
}
