<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Renderers\HtmlRenderer;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * A row of column headings may have cells without one.
 */
class HtmlParserHeaderRowTest extends TestCase
{
    use ParsesHtml;

    private const MATRIX = '<table><tr><td></td><th>Q1</th><th>Q2</th></tr>'
        . '<tr><th>North</th><td>10</td><td>12</td></tr><tr><th>South</th><td></td><td></td></tr></table>';

    public function test_headings_of_a_matrix_with_an_empty_corner(): void
    {
        $rows = $this->onlyTable(self::MATRIX)->getRows();

        $this->assertSame([true, false, false], array_map(fn ($r) => $r->isHeader(), $rows));
        $this->assertSame(['North{b}'], $this->describeRuns($rows[1]->getCells()[0]->getElements()[0]->getRuns()));

        $html = (new HtmlRenderer())->render($this->parseHtml('<html><body>' . self::MATRIX . '</body></html>'));
        $this->assertStringContainsString("<thead>\n<tr><th></th><th>Q1</th><th>Q2</th></tr>\n</thead>", $html);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function rows(): iterable
    {
        yield 'corner with a no-break space' => ['<td>&nbsp;</td><th>Q1</th>', true];
        yield 'corner with an empty line' => ['<td><p><br></p></td><th>Q1</th>', true];
        yield 'column without a heading' => ['<th>Name</th><th>Mail</th><td> </td>', true];
        yield 'corner that says something' => ['<td>Region</td><th>Q1</th>', false];
        yield 'corner that shows something' => ['<td><img src="logo.png"></td><th>Q1</th>', false];
        yield 'line with its value' => ['<th>Phone</th><td>555</td>', false];
        yield 'line whose value is missing' => ['<th>Phone</th><td></td>', false];
        yield 'line whose values are missing' => ['<th>Phone</th><td></td><td></td>', false];
        yield 'a heading alone' => ['<th>Phone</th>', true];
        yield 'empty line' => ['<td></td><td></td>', false];
    }

    #[DataProvider('rows')]
    public function test_blank_cells_do_not_decide(string $cells, bool $isHeader): void
    {
        $this->assertSame($isHeader, $this->onlyTable("<table><tr>{$cells}</tr></table>")->getRows()[0]->isHeader());
    }
}
