<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Image, ListBlock, Paragraph};
use Paperdoc\Enum\Alignment;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\HtmlParser;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * Inline markup: nesting, text and links outside <p>, images in the middle
 * of a line.
 */
class HtmlParserInlineContentTest extends TestCase
{
    use ParsesHtml;

    /* -------------------------------------------------------------
     | Nested inline elements
     |------------------------------------------------------------- */

    public function test_text_before_a_nested_element_is_read_once_and_styles_add_up(): void
    {
        $this->assertSame(
            ['Important: {b}', 'read this{b,i}', ' carefully{b}', ' before use.'],
            $this->runsOf('<p><strong>Important: <em>read this</em> carefully</strong> before use.</p>'),
        );
    }

    public function test_deeply_nested_styles_are_all_kept(): void
    {
        $this->assertSame(
            ['a{b}', 'b{b,i}', 'c{b,i,u}', 'd{b,i}', 'e{b}'],
            $this->runsOf('<p><b>a<i>b<u>c</u>d</i>e</b></p>'),
        );
    }

    public function test_a_link_covers_everything_it_contains(): void
    {
        $this->assertSame(
            ['Visit {->https://e.com/}', 'our site{b,->https://e.com/}', ' now{->https://e.com/}'],
            $this->runsOf('<p><a href="https://e.com/">Visit <strong>our site</strong> now</a></p>'),
        );
    }

    public function test_css_of_an_enclosing_span_is_inherited(): void
    {
        $this->assertSame(
            ['red {#FF0000}', 'bold red{b,#FF0000}', ' red again{#FF0000}'],
            $this->runsOf('<p><span style="color:#FF0000">red <b>bold red</b> red again</span></p>'),
        );
    }

    public function test_an_inner_style_does_not_leak_into_what_follows(): void
    {
        $this->assertSame(
            ['a{#FF0000}', 'b{#00FF00}', 'c{#FF0000}'],
            $this->runsOf('<p><span style="color:#FF0000">a<span style="color:#00FF00">b</span>c</span></p>'),
        );
    }

    public function test_an_inner_style_can_cancel_an_inherited_one(): void
    {
        $this->assertSame(
            ['a{b,i}', 'b'],
            $this->runsOf('<p><b><i>a<span style="font-weight:400;font-style:normal">b</span></i></b></p>'),
        );
    }

    /**
     * Google Docs wraps what it puts on the clipboard in a <b> that is not
     * bold; inheriting from the tag alone would turn the document bold.
     */
    public function test_google_docs_wrapper_is_not_bold(): void
    {
        $elements = $this->elementsOf(
            '<b style="font-weight:normal;" id="docs-internal-guid-1">'
            . '<p><span style="font-weight:400">Plain</span> <span style="font-weight:700">Heavy</span></p></b>',
        );

        $this->assertCount(1, $elements);
        $this->assertSame(['Plain', ' ', 'Heavy{b}'], $this->describeRuns($elements[0]->getRuns()));
    }

    public function test_markup_inside_an_unstyled_inline_element_is_kept(): void
    {
        $this->assertSame(
            ['x ', 'y{b}', ' z{->https://e.com/}'],
            $this->runsOf('<p><label>x <b>y</b><a href="https://e.com/"> z</a></label></p>'),
        );
    }

    public function test_list_items_and_cells_follow_the_same_rules(): void
    {
        $list = $this->elementsOf('<ul><li><b>a <i>b</i> c</b></li></ul>')[0];
        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame(['a {b}', 'b{b,i}', ' c{b}'], $this->describeRuns($list->getItems()[0]->getRuns()));

        $cell = $this->onlyTable('<table><tr><td><b>a <i>b</i> c</b></td></tr></table>')->getRows()[0]->getCells()[0];
        $this->assertInstanceOf(Paragraph::class, $cell->getElements()[0]);
        $this->assertSame(['a {b}', 'b{b,i}', ' c{b}'], $this->describeRuns($cell->getElements()[0]->getRuns()));
    }

    /* -------------------------------------------------------------
     | Inline content that is not wrapped in <p>
     |------------------------------------------------------------- */

    public function test_loose_inline_content_makes_one_paragraph(): void
    {
        $this->assertSame(
            ['Contact ', 'support{b}', ' via ', 'the help page{->https://e.com/help}', '.'],
            $this->runsOf('<div>Contact <b>support</b> via <a href="https://e.com/help">the help page</a>.</div>'),
        );
    }

    public function test_loose_inline_content_directly_in_the_body(): void
    {
        $this->assertSame(
            ['Download{->https://e.com/dl}'],
            $this->runsOf('<a href="https://e.com/dl">Download</a>'),
        );
        $this->assertSame(['Hello ', 'John{b}', ','], $this->runsOf('Hello <b>John</b>,'));
    }

    public function test_a_block_ends_the_loose_line(): void
    {
        $this->assertSame(
            ['before b', 'Para', 'after i', 'Title', 'tail'],
            $this->describe($this->elementsOf('<div>before <b>b</b><p>Para</p>after <i>i</i><h2>Title</h2>tail</div>')),
        );
    }

    public function test_loose_content_around_a_section_keeps_its_place(): void
    {
        $sections = $this->parseHtml(
            '<html><body>Before <b>it</b><section id="s"><p>In</p>loose <i>in</i></section>After <u>it</u></body></html>',
        )->getSections();

        $this->assertSame(['main', 's', 'main'], array_map(fn ($s) => $s->getName(), $sections));
        $this->assertSame(['Before it'], $this->describe($sections[0]->getElements()));
        $this->assertSame(['In', 'loose in'], $this->describe($sections[1]->getElements()));
        $this->assertSame(['After it'], $this->describe($sections[2]->getElements()));
    }

    public function test_unknown_elements_are_inline(): void
    {
        $this->assertSame(
            ['Meet in Paris on Monday.'],
            $this->describe($this->elementsOf('<div>Meet in <st1:City>Paris</st1:City> on <x-day>Monday</x-day>.</div>')),
        );
    }

    public function test_each_term_and_definition_is_a_paragraph(): void
    {
        $this->assertSame(
            ['Term', 'Definition'],
            $this->describe($this->elementsOf('<dl><dt>Term</dt><dd>Definition</dd></dl>')),
        );
    }

    public function test_link_around_blocks_reaches_their_text(): void
    {
        $elements = $this->elementsOf('<a href="https://e.com/"><div>Card <b>title</b></div><p>Text</p></a>');

        $this->assertCount(2, $elements);
        $this->assertSame(
            ['Card {->https://e.com/}', 'title{b,->https://e.com/}'],
            $this->describeRuns($elements[0]->getRuns()),
        );
        $this->assertSame(['Text{->https://e.com/}'], $this->describeRuns($elements[1]->getRuns()));
    }

    public function test_paragraphs_of_a_list_item_stay_apart(): void
    {
        $this->assertSame(
            ['ul[First + Second + ul[Nested]]'],
            $this->describe($this->elementsOf('<ul><li><p>First</p><p>Second</p><ul><li>Nested</li></ul></li></ul>')),
        );
    }

    /* -------------------------------------------------------------
     | Images in inline context
     |------------------------------------------------------------- */

    public function test_image_alone_in_a_paragraph_or_a_link(): void
    {
        $this->assertSame(
            ['img:chart.png', 'img:banner.png'],
            $this->describe($this->elementsOf(
                '<p><img src="chart.png" alt="Chart"></p>'
                . '<p><a href="https://e.com/"><img src="banner.png"></a></p>',
            )),
        );
    }

    public function test_image_attributes_are_read(): void
    {
        $image = $this->elementsOf('<p><img src="chart.png" alt="Chart" width="200" height="100"></p>')[0];

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame('Chart', $image->getAlt());
        $this->assertSame(200, $image->getWidth());
        $this->assertSame(100, $image->getHeight());
    }

    public function test_text_around_an_image_is_kept_in_document_order(): void
    {
        $elements = $this->elementsOf('<p style="text-align:center"><b>See <img src="icon.png"> here</b> now.</p>');

        $this->assertSame(['See', 'img:icon.png', 'here now.'], $this->describe($elements));
        $this->assertSame(['here{b}', ' now.'], $this->describeRuns($elements[2]->getRuns()));

        foreach ([0, 2] as $i) {
            $this->assertInstanceOf(Paragraph::class, $elements[$i]);
            $this->assertSame(Alignment::CENTER, $elements[$i]->getStyle()?->getAlignment());
        }

        $this->assertNotSame($elements[0]->getStyle(), $elements[2]->getStyle());
    }

    public function test_images_of_list_items_and_cells(): void
    {
        $this->assertSame(
            ['ul[ + img:li.png, Text + img:b.png]'],
            $this->describe($this->elementsOf('<ul><li><img src="li.png"></li><li><p>Text <img src="b.png"></p></li></ul>')),
        );
        $this->assertSame(
            ['table[img:cell.png | a + img:in.png + b]'],
            $this->describe($this->elementsOf(
                '<table><tr><td><img src="cell.png"></td><td><span>a<img src="in.png">b</span></td></tr></table>',
            )),
        );
    }

    public function test_every_image_of_a_figure_and_its_caption(): void
    {
        $this->assertSame(
            ['img:a.png', 'img:b.png', 'Two views'],
            $this->describe($this->elementsOf(
                '<figure><img src="a.png"><img src="b.png"><figcaption>Two views</figcaption></figure>',
            )),
        );
    }

    public function test_logo_in_a_heading(): void
    {
        $elements = $this->elementsOf('<h1><img src="logo.png"> ACME</h1><h1><img src="only.png"></h1>');

        $this->assertSame(['img:logo.png', 'ACME', 'img:only.png'], $this->describe($elements));
        $this->assertSame(1, $elements[1]->getStyle()?->getHeadingLevel());
    }

    public function test_image_without_source_is_ignored(): void
    {
        $this->assertSame(['a b'], $this->describe($this->elementsOf('<p>a <img alt="x">b</p>')));
    }

    public function test_tag_with_thousands_of_attributes_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'paperdoc_html_');
        $this->assertIsString($path);
        file_put_contents($path, '<p ' . implode(' ', array_map(static fn (int $i): string => "a{$i}=\"\"", range(1, 3000))) . '>x</p>');

        try {
            $this->expectException(ParserException::class);

            (new HtmlParser())->parse($path);
        } finally {
            unlink($path);
        }
    }
}
