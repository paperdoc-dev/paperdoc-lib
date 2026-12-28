<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table};
use Paperdoc\Renderers\XlsxRenderer;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;

/**
 * What the text of a cell becomes in the sheet: a number when a
 * spreadsheet gives it back unchanged, an entry of the shared strings
 * otherwise.
 */
class XlsxRendererCellsTest extends TestCase
{
    use BuildsXlsxWorkbooks;

    /**
     * @return iterable<string, array{string}>
     */
    public static function numbers(): iterable
    {
        foreach (['0', '42', '-5', '3.14', '0.5', '-0.25', '29.90', '999999999999999', '0.000001', '123456789.012345', '4.3499999999999996', '1.5E-11'] as $value) {
            yield $value => [$value];
        }
    }

    #[DataProvider('numbers')]
    public function test_plain_number_is_a_number_cell(string $value): void
    {
        $this->assertSame([['', $value]], $this->writtenCells([[$value]]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsLookingLikeNumbers(): iterable
    {
        yield 'leading zero' => ['01230'];
        yield 'plus sign' => ['+33123456789'];
        yield 'exponent' => ['1e5'];
        yield 'overflowing exponent' => ['1e999'];
        yield 'more digits than a double holds' => ['12345678901234567890'];
        yield 'sixteen digits' => ['4111111111111111'];
        yield 'space before' => [' 42'];
        yield 'line feed after' => ["42\n"];
        yield 'no integer part' => ['.5'];
        yield 'no decimal' => ['5.'];
        yield 'empty' => [''];
    }

    #[DataProvider('textsLookingLikeNumbers')]
    public function test_text_a_spreadsheet_would_alter_stays_a_text(string $value): void
    {
        $this->assertSame([['s', $value]], $this->writtenCells([[$value]]));
    }

    public function test_every_text_cell_refers_to_its_own_string(): void
    {
        // Sixteen digits: a text, that PHP turns into an integer as soon
        // as it is used as the key of an array.
        $first = [['id', 'name', 'id'], ['4111111111111111', 'Alice', '04111111111111111']];
        $second = [['name', '4111111111111111', '7', 'Alice', '']];

        $parts = $this->render(['One' => $first, 'Two' => $second]);

        $this->assertSame(['id', 'name', '4111111111111111', 'Alice', '04111111111111111', ''], $this->sharedStrings($parts));
        $this->assertSame(array_merge(...$first), array_column($this->cells($parts, 1), 1));
        $this->assertSame($second[0], array_column($this->cells($parts, 2), 1));
    }

    public function test_white_space_around_a_text_is_marked_as_significant(): void
    {
        $xml = $this->render(['S' => [['  indented', 'trailing ', 'none']]])['xl/sharedStrings.xml'];

        $this->assertStringContainsString('<t xml:space="preserve">  indented</t>', $xml);
        $this->assertStringContainsString('<t xml:space="preserve">trailing </t>', $xml);
        $this->assertStringContainsString('<t>none</t>', $xml);
    }

    public function test_many_distinct_texts_do_not_slow_each_other_down(): void
    {
        $distinct = $same = [];
        for ($i = 0; $i < 10_000; $i++) {
            $distinct[] = ["a{$i}", "b{$i}", "c{$i}", "d{$i}"];
            $same[] = ['a', 'b', 'c', 'd'];
        }

        // Comparing with as many repeated texts, rather than with a
        // number of seconds, holds on a slow machine too. Looking every
        // text up in a list took forty times longer.
        $reference = $this->renderingTime($same);
        $this->assertLessThan(10 * $reference + 1.0, $this->renderingTime($distinct));
    }

    /**
     * @param list<list<string>> $rows
     */
    private function renderingTime(array $rows): float
    {
        $document = $this->document(['S' => $rows]);
        $start = hrtime(true);
        (new XlsxRenderer())->render($document);

        return (hrtime(true) - $start) / 1e9;
    }

    /**
     * @param array<string, list<list<string>>> $sheets
     */
    private function document(array $sheets): Document
    {
        $document = Document::make('xlsx');

        foreach ($sheets as $name => $rows) {
            $table = new Table();
            foreach ($rows as $row) {
                $table->addRowFromArray($row);
            }
            $document->addSection((new Section($name))->addElement($table));
        }

        return $document;
    }

    /**
     * @param  array<string, list<list<string>>> $sheets
     * @return array<string, string>
     */
    private function render(array $sheets): array
    {
        return $this->xlsxParts((new XlsxRenderer())->render($this->document($sheets)));
    }

    /**
     * @param  list<list<string>> $rows
     * @return list<array{string, string}>
     */
    private function writtenCells(array $rows): array
    {
        return $this->cells($this->render(['S' => $rows]), 1);
    }

    /**
     * Type (`t` attribute) and text of the cells of a sheet, the shared
     * strings being looked up.
     *
     * @param  array<string, string> $parts
     * @return list<array{string, string}>
     */
    private function cells(array $parts, int $sheet): array
    {
        $strings = $this->sharedStrings($parts);
        $xpath = $this->xlsxXPath($parts["xl/worksheets/sheet{$sheet}.xml"]);
        $cells = [];

        foreach ($xpath->query('//s:c') ?: [] as $cell) {
            $this->assertInstanceOf(\DOMElement::class, $cell);
            $type = $cell->getAttribute('t');
            $cells[] = [$type, $type === 's' ? $strings[(int) $cell->textContent] : $cell->textContent];
        }

        return $cells;
    }

    /**
     * @param  array<string, string> $parts
     * @return list<string>
     */
    private function sharedStrings(array $parts): array
    {
        $strings = [];

        foreach ($this->xlsxXPath($parts['xl/sharedStrings.xml'])->query('//s:si') ?: [] as $item) {
            $strings[] = $item->textContent;
        }

        return $strings;
    }
}
