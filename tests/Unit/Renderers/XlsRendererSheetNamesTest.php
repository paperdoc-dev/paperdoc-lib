<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section};
use Paperdoc\Renderers\XlsRenderer;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * Names given to the sheets: 1 to 31 characters, without \ / ? * [ ] :,
 * and all different whatever the case.
 */
class XlsRendererSheetNamesTest extends TestCase
{
    use BuildsBiffWorkbooks;

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function names(): iterable
    {
        yield 'valid names are kept' => [
            ['Sales', '売上レポート二千二十六年度第一四半期', 'Отчёт о продажах за 2026 год'],
            ['Sales', '売上レポート二千二十六年度第一四半期', 'Отчёт о продажах за 2026 год'],
        ];
        yield 'same name' => [['Data', 'Data', 'Data'], ['Data', 'Data (2)', 'Data (3)']];
        yield 'case differs' => [['Été', 'ÉTÉ'], ['Été', 'ÉTÉ (2)']];
        yield 'number as a name' => [['2026', '2026'], ['2026', '2026 (2)']];
        yield 'same first 31 characters' => [
            ['Quarterly sales report 2026 region North', 'Quarterly sales report 2026 region South'],
            ['Quarterly sales report 2026 reg', 'Quarterly sales report 2026 (2)'],
        ];
        yield 'emoji at the limit' => [
            [str_repeat('a', 30) . '😀', str_repeat('b', 29) . '😀'],
            [str_repeat('a', 30), str_repeat('b', 29) . '😀'],
        ];
        yield 'forbidden characters' => [['Q1/Q2: [draft]?'], ['Q1_Q2_ _draft_']];
        yield 'apostrophes around the name' => [["'quoted'"], ['quoted']];
        yield 'nothing left' => [['', "''"], ['Sheet1', 'Sheet2']];
        yield 'default name already taken' => [['Sheet2', ''], ['Sheet2', 'Sheet2 (2)']];
        yield 'not UTF-8' => [["Donn\xE9es"], ["Donn\u{FFFD}es"]];
    }

    /**
     * @param list<string> $sections
     * @param list<string> $expected
     */
    #[DataProvider('names')]
    public function test_sheet_names(array $sections, array $expected): void
    {
        $document = Document::make('xls');

        foreach ($sections as $name) {
            $section = Section::make($name);
            $section->addText('content');
            $document->addSection($section);
        }

        $xls = (new XlsRenderer())->render($document);
        $names = [];

        foreach ($this->biffRecordsOf($xls) as $record) {
            if ($record['type'] === 0x0085) {
                $length = ord($record['data'][6]);
                $wide = ord($record['data'][7]) === 1;
                $raw = substr($record['data'], 8);

                $this->assertSame($length * ($wide ? 2 : 1), strlen($raw), 'Length of the name');
                $this->assertLessThanOrEqual(31, $length);
                $names[] = $wide ? mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : $raw;
            }
        }

        $this->assertSame($expected, $names);
        $this->assertSame($expected, array_map(
            static fn ($section): string => $section->getName(),
            array_values($this->parseXlsBytes($xls)->getSections()),
        ));
    }
}
