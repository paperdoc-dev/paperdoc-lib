<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{ListBlock, Paragraph};
use Paperdoc\Renderers\CsvRenderer;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * What a list holds besides its <li>: elements around the items, content
 * between them, rules.
 */
class HtmlParserListMarkupTest extends TestCase
{
    use ParsesHtml;

    /**
     * The same markup, as a block of the page and as the content of a cell.
     *
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function lists(): iterable
    {
        yield 'introduction in a paragraph' => [
            '<ul><p>Introduction</p><li>alpha</li></ul>',
            ['Introduction', 'ul[alpha]'],
            'Introduction + • alpha',
        ];
        yield 'loose text ahead of the items' => [
            '<ul>loose <b>text</b><li>alpha</li></ul>',
            ['loose text', 'ul[alpha]'],
            'loose text + • alpha',
        ];
        yield 'an introduction takes no number' => [
            '<ol start="3"><p>Steps</p><li>a</li><li>b</li></ol>',
            ['Steps', 'ol[a, b]'],
            'Steps + 3. a + 4. b',
        ];
        yield 'items in a div' => [
            '<ul><div><li>one</li><li>two</li></div><li>three</li></ul>',
            ['ul[one, two, three]'],
            '• one + • two + • three',
        ];
        yield 'items in a paragraph, as groff writes them' => [
            '<ul><p><font color="#000000"><li>Colours</li></font></p><p>See below.</p></ul>',
            ['ul[Colours + See below.]'],
            '• Colours + See below.',
        ];
        yield 'text between two items' => [
            '<ul><li>a</li>more <i>on a</i><li>b</li></ul>',
            ['ul[a + more on a, b]'],
            '• a + more on a + • b',
        ];
        yield 'image between two items' => [
            '<ul><li>a</li><center><img src="a.png"></center><li>b</li></ul>',
            ['ul[a + img:a.png, b]'],
            '• a + img:a.png + • b',
        ];
        yield 'list in a div of the list' => [
            '<ul><div class="columns"><ul><li>ALTER TABLE</li><li>ANALYZE</li></ul></div></ul>',
            ['ul[ALTER TABLE, ANALYZE]'],
            '• ALTER TABLE + • ANALYZE',
        ];
        yield 'nested list in a div after an item' => [
            '<ul><li>a</li><div><ol><li>b</li></ol></div></ul>',
            ['ul[a + ol[b]]'],
            '• a +   1. b',
        ];
        yield 'item in a cell of a table of the list' => [
            '<ul><li>a</li><table><tr><td><li>b</li></td></tr></table></ul>',
            ['ul[a + table[b]]'],
            '• a + b',
        ];
        yield 'nothing but text' => ['<ul>just text</ul>', ['just text'], 'just text'];
        yield 'nothing' => ["<ul>\n<!-- x --><script>x()</script>\n</ul>", [], ''];
        yield 'blanks between the items' => ["<ul>\n<li>a</li>\n<br>\n<li>b</li> </ul>", ['ul[a, b]'], '• a + • b'];
    }

    /**
     * @param list<string> $blocks
     */
    #[DataProvider('lists')]
    public function test_nothing_in_a_list_is_lost(string $html, array $blocks, string $cell): void
    {
        $this->assertSame($blocks, $this->describe($this->elementsOf($html)));
        $this->assertSame(
            ["table[{$cell}]"],
            $this->describe($this->elementsOf("<table><tr><td>{$html}</td></tr></table>")),
        );
    }

    public function test_items_take_the_style_and_link_of_what_wraps_them(): void
    {
        $list = $this->elementsOf('<ul><li>a</li><a href="#x"><b><li>b <i>c</i></li></b></a><li>d</li></ul>')[0];

        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame(
            [['a'], ['b {b,->#x}', 'c{b,i,->#x}'], ['d']],
            array_map(fn ($item) => $this->describeRuns($item->getRuns()), $list->getItems()),
        );
    }

    public function test_paragraph_of_a_list_keeps_its_style(): void
    {
        $paragraph = $this->elementsOf('<ul><p style="margin-top:6pt">Intro</p><li>a</li></ul>')[0];

        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame(6.0, $paragraph->getStyle()?->getSpaceBefore());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function rules(): iterable
    {
        yield 'in an item' => ['<ul><li>One<hr>details</li><li>Two</li></ul>', ['ul[One + details, Two]']];
        yield 'deeper in an item' => ['<ul><li><div>One<hr></div></li></ul>', ['ul[One]']];
        yield 'between two items' => ['<ul><li>One</li><hr><li>Two</li></ul>', ['ul[One, Two]']];
        yield 'ahead of the items' => ['<ul><hr><li>One</li></ul>', ['ul[One]']];
        yield 'in a cell' => ['<table><tr><td>above<hr>below</td><td><hr></td></tr></table>', ['table[above + below | ]']];
        yield 'in a list or a table of a cell' => [
            '<table><tr><td><ul><li>a<hr>b</li></ul><table><tr><td>c<hr>d</td></tr></table></td></tr></table>',
            ['table[• a + b + c + d]'],
        ];
        yield 'in a heading' => ['<h1>Title<hr></h1><p>Text</p>', ['Title', 'Text']];
        yield 'between two blocks' => ['<div><p>a</p><hr><p>b</p></div><hr><p>c</p>', ['a', '---', 'b', '---', 'c']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('rules')]
    public function test_a_rule_breaks_the_page_between_blocks_only(string $html, array $expected): void
    {
        $this->assertSame($expected, $this->describe($this->elementsOf($html)));
    }

    public function test_text_of_a_list_in_a_cell_reaches_a_spreadsheet(): void
    {
        $csv = (new CsvRenderer())->render($this->parseHtml(
            '<html><body><table><tr><td><ul><p>Introduction</p><div><li>one</li></div>tail</ul></td></tr></table></body></html>',
        ));

        $this->assertStringContainsString('Introduction • one tail', $csv);
    }
}
