<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Table;
use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rows that end with a figure: a table, or a table of contents?
 */
class PdfParserTableDetectionTest extends TestCase
{
    use BuildsPdfFiles;

    /**
     * @param non-empty-list<list<string>> $rows
     */
    #[DataProvider('tables')]
    public function test_table_whose_rows_end_with_a_figure(array $rows): void
    {
        $elements = $this->parsePdf($this->pdfOfTable($rows))->getSections()[0]->getElements();

        $this->assertCount(1, $elements);
        $this->assertInstanceOf(Table::class, $elements[0]);

        $read = [];
        $headers = [];

        foreach ($elements[0]->getRows() as $row) {
            $read[] = array_map(static fn ($cell): string => $cell->getPlainText(), array_values($row->getCells()));
            $headers[] = $row->isHeader();
        }

        $this->assertSame($rows, $read);
        $this->assertSame([true, ...array_fill(0, count($rows) - 1, false)], $headers);
    }

    /**
     * @return array<string, array{non-empty-list<list<string>>}>
     */
    public static function tables(): array
    {
        $body = [['Revenue', '1200', '1350'], ['Costs', '800', '900']];

        return [
            'years as headers' => [[['Year', '2023', '2024'], ...$body]],
            'last header is a year' => [[['Metric', 'Budget', '2024'], ...$body]],
            'very short headers' => [[['Item', 'Q3', 'Q4'], ...$body]],
            'short headers over words and page-like figures' => [[
                ['Item', 'Color', 'Qty'], ['Apple', 'Red', '1'], ['Pear', 'Green', '2'], ['Plum', 'Blue', '3'],
            ]],
            'ranking' => [[
                ['Rank', 'Name', 'Pts'], ['1', 'Alice', '12'], ['2', 'Bob', '15'], ['3', 'Carol', '20'],
            ]],
            'header of words' => [[['Metric', 'Budget', 'Actual'], ...$body]],
        ];
    }

    /**
     * @param list<list<string>> $rows
     */
    #[DataProvider('contents')]
    public function test_entries_of_a_table_of_contents_are_paragraphs(array $rows): void
    {
        $content = '';

        foreach ($rows as $r => $row) {
            foreach ($row as $c => $cell) {
                $content .= sprintf('BT /F1 11 Tf %d %d Td (%s) Tj ET ', [56, 130, 400][$c], 700 - 20 * $r, $cell);
            }
        }

        $this->assertSame(
            array_map(static fn (array $row): string => implode(' ', $row), $rows),
            $this->pdfLines($this->pdfPage($content)),
        );
    }

    /**
     * @return array<string, array{list<list<string>>}>
     */
    public static function contents(): array
    {
        return [
            'page numbers' => [[
                ['1', 'Introduction', '3'],
                ['1.1', 'History', '3'],
                ['1.2', 'Survival data', '11'],
                ['2', 'Methods', '24'],
            ]],
            'dot leaders' => [[
                ['1', 'Introduction . . . . ....', '3'],
                ['2', 'Methods . . . . ....', '2'],
            ]],
        ];
    }
}
