<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Renderers\{CsvRenderer, HtmlRenderer};
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * Which rows belong to a table, what a cell contains, which row is a header.
 */
class HtmlParserTableTest extends TestCase
{
    use ParsesHtml;

    private const INVOICE = '<table>'
        . '<tr><td>Invoice</td><td><table><tr><td>Net</td><td>100</td></tr><tr><td>VAT</td><td>20</td></tr></table></td></tr>'
        . '<tr><td>Total</td><td>120</td></tr>'
        . '</table>';

    public function test_rows_of_a_nested_table_stay_in_their_cell(): void
    {
        $this->assertSame(
            ['table[Invoice | Net | 100 + VAT | 20 / Total | 120]'],
            $this->describe($this->elementsOf(self::INVOICE)),
        );

        $rows = $this->onlyTable(self::INVOICE)->getRows();
        $this->assertCount(2, $rows);
        $this->assertCount(2, $rows[0]->getCells());
        $this->assertSame(['Net | 100', 'VAT | 20'], $this->describe($rows[0]->getCells()[1]->getElements()));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function wrappedRows(): iterable
    {
        yield 'thead, tbody, tfoot' => ['<table><thead><tr><th>a</th></tr></thead><tbody><tr><td>b</td></tr></tbody><tfoot><tr><td>c</td></tr></tfoot></table>', 3];
        yield 'form around the rows' => ['<table><form><tr><td>a</td></tr><tr><td>b</td></tr></form></table>', 2];
        yield 'div around the rows' => ['<table><div><tr><td>a</td></tr></div></table>', 1];
        yield 'form, nested table' => ['<table><form><tr><td><table><tr><td>a</td></tr><tr><td>b</td></tr></table></td></tr></form></table>', 1];
        yield 'cells left open' => ['<table><tr><td>a<tr><td>b</table>', 2];
        yield 'no row' => ['<table></table>', 0];
    }

    #[DataProvider('wrappedRows')]
    public function test_own_rows_are_found_wherever_the_markup_puts_them(string $html, int $rows): void
    {
        $this->assertCount($rows, $this->onlyTable($html)->getRows());
    }

    public function test_layout_table_of_an_email(): void
    {
        $this->assertSame(
            ['table[Hello Ann, + img:hero.png + Your order has shipped. + img:pin.png + 12 Main Street]'],
            $this->describe($this->elementsOf(
                '<table><tr><td>'
                . '<table><tr><td><table><tr><td><p>Hello <b>Ann</b>,</p></td></tr></table></td></tr>'
                . '<tr><td><img src="hero.png"></td></tr>'
                . '<tr><td>&#32;</td><td>Your order has shipped.</td></tr>'
                . '<tr><td><img src="pin.png"></td><td>12 Main Street</td></tr></table>'
                . '</td></tr></table>',
            )),
        );
    }

    public function test_links_survive_in_a_nested_table(): void
    {
        $cell = $this->onlyTable(
            '<table><tr><td><table><tr><td><b>Net</b></td><td><a href="https://e.com/">100</a></td></tr></table></td></tr></table>',
        )->getRows()[0]->getCells()[0];

        $this->assertSame(['Net{b}', ' | ', '100{->https://e.com/}'], $this->describeRuns($cell->getElements()[0]->getRuns()));
    }

    public function test_blocks_of_a_cell_are_not_glued(): void
    {
        $this->assertSame(
            ["table[First paragraph. + Second paragraph. | line one\nline two | Title + text]"],
            $this->describe($this->elementsOf(
                '<table><tr><td><p>First paragraph.</p><p>Second paragraph.</p></td>'
                . '<td>line one<br>line two</td><td><h3>Title</h3>text</td></tr></table>',
            )),
        );
    }

    public function test_items_of_a_list_in_a_cell_are_separate_paragraphs(): void
    {
        $this->assertSame(
            ['table[Intro + • alpha +   3. deep + • beta]'],
            $this->describe($this->elementsOf(
                '<table><tr><td>Intro<ul><li>alpha<ol start="3"><li>deep</li></ol></li><li>beta</li></ul></td></tr></table>',
            )),
        );
    }

    /**
     * Spreadsheets are written from TableCell::getPlainText().
     */
    public function test_the_text_of_every_block_reaches_formats_that_only_read_text(): void
    {
        $csv = (new CsvRenderer())->render($this->parseHtml(
            '<html><body><table><tr><td><ul><li>alpha</li><li>beta</li></ul></td>'
            . '<td><table><tr><td>Net</td><td>100</td></tr></table></td><td><p>a</p><p>b</p></td></tr></table></body></html>',
        ));

        $this->assertStringContainsString('• alpha • beta', $csv);
        $this->assertStringContainsString('Net | 100', $csv);
        $this->assertStringContainsString('a b', $csv);
    }

    public function test_empty_cell_keeps_its_place(): void
    {
        $cells = $this->onlyTable("<table><tr><td>\n </td><td><br></td><td>x</td></tr></table>")->getRows()[0]->getCells();

        $this->assertCount(3, $cells);
        $this->assertSame(['', '', 'x'], array_map(fn ($c) => $c->getPlainText(), $cells));
        $this->assertCount(1, $cells[0]->getElements());
    }

    /**
     * An empty cell is <td><p><br></p></td> in most rich-text editors.
     */
    public function test_empty_line_of_an_editor_is_not_cell_text(): void
    {
        $cells = $this->onlyTable(
            '<table><tr><td><p><br></p></td><td><p>a</p><p><br></p></td><td><p>a</p><p><br></p><p>b</p></td></tr></table>',
        )->getRows()[0]->getCells();

        $this->assertSame(['', 'a', 'a b'], array_map(fn ($c) => $c->getPlainText(), $cells));
    }

    public function test_a_th_next_to_a_td_heads_its_line_only(): void
    {
        $body  = '<table><tr><th>Name</th><td>Alice</td></tr><tr><th>Age</th><td>30</td></tr></table>';
        $table = $this->onlyTable($body);

        $this->assertSame([false, false], array_map(fn ($r) => $r->isHeader(), $table->getRows()));
        $this->assertSame(['Name{b}'], $this->describeRuns($table->getRows()[0]->getCells()[0]->getElements()[0]->getRuns()));
        $this->assertSame(['Alice'], $this->describeRuns($table->getRows()[0]->getCells()[1]->getElements()[0]->getRuns()));

        $html = (new HtmlRenderer())->render($this->parseHtml("<html><body>{$body}</body></html>"));
        $this->assertStringContainsString('<td>Alice</td>', $html);
        $this->assertStringNotContainsString('<thead>', $html);
    }

    public function test_header_rows(): void
    {
        $rows = $this->onlyTable(
            '<table><thead><tr><td>2025</td></tr><tr><td>Q1</td></tr></thead>'
            . '<tbody><tr><td>10</td></tr><tr><th>Region</th></tr></tbody></table>',
        )->getRows();

        $this->assertSame([true, true, false, true], array_map(fn ($r) => $r->isHeader(), $rows));
        $this->assertNull($rows[3]->getCells()[0]->getElements()[0]->getRuns()[0]->getStyle());
    }
}
