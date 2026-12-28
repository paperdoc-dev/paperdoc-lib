<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * Which substreams of a workbook are sheets, and what they are called.
 */
class XlsParserSheetNamesTest extends TestCase
{
    use BuildsBiffWorkbooks;

    public function test_sheet_names_are_read_from_the_workbook(): void
    {
        $document = $this->parseXlsBytes($this->biffWorkbook([
            'Sales' => $this->biffNumber(0, 0, 1.0),
            'Data' => $this->biffNumber(0, 0, 2.0),
            'Données' => $this->biffNumber(0, 0, 3.0),
            '売上レポート' => $this->biffNumber(0, 0, 4.0),
        ]));

        $this->assertSame(
            ['Sales' => [['1']], 'Data' => [['2']], 'Données' => [['3']], '売上レポート' => [['4']]],
            $this->sheetsOf($document),
        );
    }

    public function test_name_stored_with_8_bit_characters(): void
    {
        // "Données" as a compressed string: one byte per character.
        $name = pack('CC', 7, 0) . "Donn\xE9es";
        $stream = $this->biffBof(0x0005)
            . $this->biffRecord(0x0085, pack('VCC', 0, 0, 0) . $name)
            . $this->biffEof();
        $stream = substr_replace($stream, pack('V', strlen($stream)), strlen($this->biffBof(0x0005)) + 4, 4);
        $stream .= $this->biffBof(0x0010) . $this->biffNumber(0, 0, 1.0) . $this->biffEof();

        $xls = (new \Paperdoc\Support\Ole2\Ole2Writer())->addStream('Workbook', $stream)->build();

        $this->assertSame(['Données' => [['1']]], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_chart_embedded_in_a_sheet_is_not_a_sheet(): void
    {
        // A chart drawn on a worksheet is a substream nested in that of
        // the sheet, with the values it plots cached as cell records.
        $chart = $this->biffBof(0x0020) . $this->biffNumber(0, 0, 99.0) . $this->biffNumber(1, 0, 98.0) . $this->biffEof();

        $document = $this->parseXlsBytes($this->biffWorkbook([
            'First' => $this->biffNumber(0, 0, 1.0) . $chart . $this->biffNumber(1, 0, 11.0),
            'Second' => $this->biffNumber(0, 0, 2.0),
            'Third' => $this->biffNumber(0, 0, 3.0),
        ]));

        $this->assertSame(
            ['First' => [['1'], ['11']], 'Second' => [['2']], 'Third' => [['3']]],
            $this->sheetsOf($document),
        );
    }

    public function test_missing_end_of_substream_does_not_hide_the_next_sheets(): void
    {
        // Only charts are nested: a worksheet starting before the previous
        // substream was closed is the next sheet, not a part of it.
        $head = $this->biffBof(0x0005);
        foreach (['One', 'Two'] as $name) {
            $head .= $this->biffRecord(0x0085, pack('VCC', 0, 0, 0) . $this->biffShortString($name));
        }

        $stream = $head
            . $this->biffBof(0x0010) . $this->biffNumber(0, 0, 1.0)
            . $this->biffBof(0x0010) . $this->biffNumber(0, 0, 2.0) . $this->biffEof();

        $xls = (new \Paperdoc\Support\Ole2\Ole2Writer())->addStream('Workbook', $stream)->build();

        $this->assertSame(['One' => [['1']], 'Two' => [['2']]], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_sheet_without_a_name_record_gets_a_default_name(): void
    {
        $stream = $this->biffBof(0x0005) . $this->biffEof()
            . $this->biffBof(0x0010) . $this->biffNumber(0, 0, 5.0) . $this->biffEof();

        $xls = (new \Paperdoc\Support\Ole2\Ole2Writer())->addStream('Workbook', $stream)->build();

        $this->assertSame(['Sheet1' => [['5']]], $this->sheetsOf($this->parseXlsBytes($xls)));
    }
}
