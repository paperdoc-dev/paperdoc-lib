<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section};
use Paperdoc\Renderers\XlsxRenderer;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;

/**
 * A workbook is only valid when each of its sheets has a name of 1 to 31
 * characters, without \ / ? * [ ] :, that no other sheet has; a section
 * of a document may be called anything.
 */
class XlsxRendererSheetNamesTest extends TestCase
{
    use BuildsXlsxWorkbooks;

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function sectionNames(): iterable
    {
        yield 'valid names are kept' => [['Sales', 'Notes 2026'], ['Sales', 'Notes 2026']];
        yield '18 characters taking 54 bytes' => [['売上レポート二千二十六年度第一四半期'], ['売上レポート二千二十六年度第一四半期']];
        yield '28 characters taking 51 bytes' => [['Отчёт о продажах за 2026 год'], ['Отчёт о продажах за 2026 год']];
        yield 'cut at 31 characters' => [[str_repeat('é', 40)], [str_repeat('é', 31)]];
        // A workbook counts UTF-16 units: an emoji is two of them.
        yield 'an emoji counts for two' => [[str_repeat('📈', 20)], [str_repeat('📈', 15)]];

        yield 'same name twice' => [['Data', 'Data', 'Data'], ['Data', 'Data (2)', 'Data (3)']];
        yield 'names differing by their case only' => [['Data', 'DATA', 'Été', 'ÉTÉ'], ['Data', 'DATA (2)', 'Été', 'ÉTÉ (2)']];
        yield 'name already looking like a renamed one' => [['Data', 'Data (2)', 'Data'], ['Data', 'Data (2)', 'Data (3)']];
        yield 'names that are the same once cut' => [
            ['Quarterly sales report 2026 region North', 'Quarterly sales report 2026 region South'],
            ['Quarterly sales report 2026 reg', 'Quarterly sales report 2026 (2)'],
        ];
        yield 'suffix of two digits on a name of 31 characters' => [
            array_fill(0, 10, str_repeat('n', 31)),
            [str_repeat('n', 31), ...array_map(static fn (int $i): string => str_repeat('n', 27) . " ({$i})", range(2, 9)), str_repeat('n', 26) . ' (10)'],
        ];
        yield 'names made of digits' => [['2026', '2026'], ['2026', '2026 (2)']];

        yield 'forbidden characters' => [['a/b\\c?d*e[f]g:h'], ['a_b_c_d_e_f_g_h']];
        yield 'apostrophes at both ends' => [["'Q1 '26'"], ["Q1 '26"]];
        yield 'names equal but for a line break' => [["Sales\n2026", 'Sales 2026'], ['Sales 2026', 'Sales 2026 (2)']];
        yield 'control character' => [["Sa\x00les\x0B"], ['Sales']];
        yield 'invalid UTF-8' => [["Donn\xE9es"], ["Donn\u{FFFD}es"]];

        yield 'nothing left' => [['', "''"], ['Sheet1', 'Sheet2']];
        yield 'default name already taken' => [['Sheet2', ''], ['Sheet2', 'Sheet2 (2)']];
    }

    /**
     * @param list<string> $names
     * @param list<string> $expected
     */
    #[DataProvider('sectionNames')]
    public function test_sheet_names_are_valid_and_unique(array $names, array $expected): void
    {
        $xpath = $this->xlsxXPath($this->xlsxParts($this->render($names))['xl/workbook.xml']);
        $written = [];

        foreach ($xpath->query('//s:sheet/@name') ?: [] as $attribute) {
            $written[] = $attribute->nodeValue;
        }

        $this->assertSame($expected, $written);
    }

    /**
     * @return iterable<string, array{callable(int): string}>
     */
    public static function repeatedNames(): iterable
    {
        yield 'one name for every section' => [static fn (int $i): string => 'main'];
        // Different names, each given twice, that all become the same one
        // once cut to make room for a number.
        yield 'long names with the same start' => [static fn (int $i): string => str_repeat('x', 27) . sprintf('%04d', intdiv($i, 2))];
    }

    /**
     * @param callable(int): string $name
     */
    #[DataProvider('repeatedNames')]
    public function test_repeated_names_do_not_slow_each_other_down(callable $name): void
    {
        $time = function (callable $name): float {
            $names = array_map($name, range(0, 3_999));
            $start = hrtime(true);
            $this->render($names);

            return (hrtime(true) - $start) / 1e9;
        };

        // Compared with as many distinct names rather than with a number
        // of seconds, which holds on a slow machine too. Counting from 2
        // for each repeated name took forty times longer.
        $reference = $time(static fn (int $i): string => "name {$i}");
        $this->assertLessThan(8 * $reference + 0.5, $time($name));
    }

    public function test_very_long_name_takes_no_more_than_its_own_memory(): void
    {
        $name = str_repeat('a', 2_000_000);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $xlsx = $this->render([$name]);

        // One entry per character would take 32 MB.
        $this->assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertStringContainsString('name="' . str_repeat('a', 31) . '"', $this->xlsxParts($xlsx)['xl/workbook.xml']);
    }

    /**
     * @param list<string> $names
     */
    private function render(array $names): string
    {
        $document = Document::make('xlsx');

        foreach ($names as $name) {
            $section = new Section($name);
            $section->addText('content');
            $document->addSection($section);
        }

        return (new XlsxRenderer())->render($document);
    }
}
