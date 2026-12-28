<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table};
use Paperdoc\Renderers\XlsRenderer;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * Which texts are stored as numbers. A number cell holds a double: a text
 * that a double cannot give back (leading zero, "+", long identifier…)
 * has to stay a text.
 */
class XlsRendererCellTypesTest extends TestCase
{
    use BuildsBiffWorkbooks;

    private const NUMBER = 0x0203;

    private const LABELSST = 0x00FD;

    /**
     * @return iterable<string, array{string}>
     */
    public static function texts(): iterable
    {
        yield 'postal code' => ['01230'];
        yield 'zeros' => ['007'];
        yield 'international phone' => ['+33612345678'];
        yield 'national phone' => ['0612345678'];
        yield 'card number' => ['4111111111111111'];
        yield '19-digit identifier' => ['1234567890123456789'];
        yield 'exponent' => ['1e5'];
        yield 'overflowing exponent' => ['1e999'];
        yield 'hexadecimal' => ['0x1A'];
        yield 'no integer part' => ['.5'];
        yield 'no decimals' => ['5.'];
        yield 'leading space' => [' 42'];
        yield 'trailing space' => ['42 '];
        yield 'trailing line break' => ["42\n"];
        yield 'more digits than a double holds' => ['1234567890123456.5'];
        yield 'decimal comma' => ['29,99'];
        yield 'sign alone' => ['-'];
        yield 'empty' => [''];
    }

    #[DataProvider('texts')]
    public function test_text_a_number_would_alter_stays_a_text(string $text): void
    {
        $xls = $this->render($text);

        $this->assertSame([self::LABELSST], $this->cellTypesOf($xls));
        $this->assertSame([$text], $this->sharedStringsOf($this->biffRecordsOf($xls)));
        $this->assertSame(['S' => [[$text]]], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function numbers(): iterable
    {
        yield 'zero' => ['0'];
        yield 'integer' => ['42'];
        yield 'negative' => ['-5'];
        yield 'decimal' => ['3.14'];
        yield 'negative decimal' => ['-0.5'];
        yield 'small' => ['0.000025'];
        yield '15 digits' => ['999999999999999'];
        yield '15 significant digits' => ['1234567890.12345'];
    }

    #[DataProvider('numbers')]
    public function test_plain_number_is_a_number_cell(string $text): void
    {
        $xls = $this->render($text);

        $this->assertSame([self::NUMBER], $this->cellTypesOf($xls));
        $this->assertSame(['S' => [[$text]]], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_texts_and_numbers_mixed_keep_their_place(): void
    {
        $xls = $this->render('01230', '42', '4111111111111111', '01230', '7.5', 'label');

        // Four text cells, three distinct strings.
        $sst = array_values(array_filter($this->biffRecordsOf($xls), static fn (array $r): bool => $r['type'] === 0x00FC))[0];
        $this->assertSame(pack('VV', 4, 3), substr($sst['data'], 0, 8));
        $this->assertSame(
            ['S' => [['01230', '42', '4111111111111111', '01230', '7.5', 'label']]],
            $this->sheetsOf($this->parseXlsBytes($xls)),
        );
    }

    private function render(string ...$cells): string
    {
        $table = Table::make();
        $table->addRowFromArray($cells);

        $section = Section::make('S');
        $section->addElement($table);

        return (new XlsRenderer())->render(Document::make('xls')->addSection($section));
    }

    /**
     * @return list<int>
     */
    private function cellTypesOf(string $xls): array
    {
        $types = array_column($this->biffRecordsOf($xls), 'type');

        return array_values(array_filter($types, static fn (int $type): bool => in_array($type, [self::NUMBER, self::LABELSST], true)));
    }
}
