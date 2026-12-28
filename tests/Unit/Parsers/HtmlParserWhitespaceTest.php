<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Paragraph;
use Paperdoc\Renderers\MarkdownRenderer;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * HTML white-space processing: layout of the source is not text, a space
 * between two inline elements is.
 */
class HtmlParserWhitespaceTest extends TestCase
{
    use ParsesHtml;

    public function test_space_between_inline_elements_is_kept(): void
    {
        $this->assertSame(
            ['Total:{b}', ' ', '42 items{i}', ' ', 'details{->https://e.com/}'],
            $this->runsOf("<p><b>Total:</b> <i>42 items</i>\n   <a href=\"https://e.com/\">details</a></p>"),
        );
    }

    public function test_layout_of_the_source_is_not_part_of_the_text(): void
    {
        $html = "<html>\n<head>\n<title>\n    Annual\n    Report\n</title>\n</head>\n<body>\n"
            . "    <h1>\n        Annual Report\n    </h1>\n"
            . "    <p>\n        First sentence of the paragraph,\r\n\t\twrapped by the editor.\n    </p>\n"
            . "    <ul>\n        <li>\n            One\n            item\n        </li>\n    </ul>\n"
            . "    <table>\n        <tr>\n            <td>\n                A\n                cell\n            </td>\n        </tr>\n    </table>\n"
            . "</body>\n</html>\n";

        $document = $this->parseHtml($html);

        $this->assertSame('Annual Report', $document->getTitle());
        $this->assertSame(
            ['Annual Report', 'First sentence of the paragraph, wrapped by the editor.', 'ul[One item]', 'table[A cell]'],
            $this->describe($document->getSections()[0]->getElements()),
        );
    }

    public function test_indented_source_does_not_become_a_markdown_code_block(): void
    {
        $markdown = (new MarkdownRenderer())->render($this->parseHtml(
            "<html><body>\n    <h1>\n        Annual Report\n    </h1>\n    <p>\n        Text.\n    </p>\n</body></html>",
        ));

        $this->assertStringContainsString('# Annual Report', $markdown);
        $this->assertDoesNotMatchRegularExpression('/^ {4}/m', $markdown);
    }

    public function test_spaces_collapse_across_elements(): void
    {
        $this->assertSame(['a ', 'b {b}', 'c'], $this->runsOf('<p>  a  <b>  b  </b>  c  </p>'));
        $this->assertSame(['a', 'b{b}'], $this->runsOf('<p>a<b>b</b></p>'));
    }

    public function test_no_break_space_is_text(): void
    {
        $this->assertSame(["10\u{A0}000\u{A0}€ net"], $this->runsOf('<p>10&nbsp;000&nbsp;€ net</p>'));
        $this->assertSame(["\u{A0}"], $this->runsOf('<p>&nbsp;</p>'));
    }

    public function test_only_br_breaks_a_line(): void
    {
        $this->assertSame(
            ['12 Main Street', "\n", '75001 Paris', "\n", 'France'],
            $this->runsOf("<p>\n    12 Main Street <br>\n    75001\n    Paris<br/>\n    France\n</p>"),
        );
        $this->assertSame(['a{b}', "\n", 'b'], $this->runsOf('<div><b>a </b><br>b<br></div>'));
    }

    public function test_line_breaks_between_blocks_are_not_paragraphs(): void
    {
        $this->assertSame(
            ['a', 'b', 'c'],
            $this->describe($this->elementsOf("<div>a</div><br>\n<br><div>b</div><br>c<br>")),
        );
    }

    public function test_empty_line_typed_in_an_editor_stays_a_paragraph(): void
    {
        $this->assertSame(['a', "\n", 'b'], $this->describe($this->elementsOf('<p>a</p><p><br></p><p>b</p><p> </p>')));
    }

    public function test_words_of_a_heading_are_not_glued(): void
    {
        $elements = $this->elementsOf("<h2>Annual<br>report <em>for\n  2026</em></h2><h3> </h3>");

        $this->assertSame(['Annual report for 2026'], $this->describe($elements));
        $this->assertCount(1, $elements[0]->getRuns());
        $this->assertSame(2, $elements[0]->getStyle()?->getHeadingLevel());
        $this->assertSame(20.0, $elements[0]->getRuns()[0]->getStyle()?->getFontSize());
    }

    public function test_preformatted_text_is_kept_as_it_is(): void
    {
        $this->assertSame(
            ["    if (a) {\n\treturn  1;\n    }"],
            $this->runsOf("<pre><code class=\"language-c\">\n    if (a) {\n\treturn  1;\n    }\n</code></pre>"),
        );
        $this->assertSame(['x  y'], $this->runsOf('<pre><span class="k">x</span>  <span class="v">y</span></pre>'));
    }

    public function test_css_white_space_is_honoured(): void
    {
        $this->assertSame(
            ["if (a) {\n    b;\n}", ' c'],
            $this->runsOf("<p><span style=\"white-space:pre-wrap\">if (a) {\n    b;\n}</span>\n   c</p>"),
        );
        $this->assertSame(
            ['a b'],
            $this->runsOf("<pre><span style=\"white-space: normal\">a\n   b</span></pre>"),
        );
    }

    public function test_paragraph_of_blanks_is_dropped(): void
    {
        $this->assertSame([], $this->elementsOf("<p> \n </p><div>\n</div><span> </span>"));
    }

    public function test_paragraph_style_is_still_read(): void
    {
        $paragraph = $this->elementsOf('<p style="margin-top:6pt"> a </p>')[0];

        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame(6.0, $paragraph->getStyle()?->getSpaceBefore());
    }
}
