<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Bookmark, Document, Heading, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\ParagraphStyle;
use Paperdoc\Renderers\HtmlRenderer;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * Section::addHeading() and the parsers write a heading as a paragraph with a
 * heading level: the table of contents links to it as to a Heading.
 */
class HtmlRendererHeadingAnchorsTest extends TestCase
{
    use ParsesHtml;

    private function render(Section $section): string
    {
        return (new HtmlRenderer())->render(Document::make('html')->addSection($section));
    }

    /**
     * Every link of the table of contents leads to one element.
     *
     * @param list<string> $texts
     */
    private function assertTocLeadsTo(array $texts, string $html): void
    {
        preg_match_all('~<li class="toc-level-\d"[^>]*><a href="#([^"]+)">([^<]*)</a>~', $html, $links);

        $this->assertSame($texts, $links[2]);

        foreach ($links[1] as $i => $anchor) {
            $this->assertSame(1, substr_count($html, " id=\"{$anchor}\""), $anchor);
            $this->assertMatchesRegularExpression("~<h[1-6] id=\"{$anchor}\"[^>]*>.*{$texts[$i]}~", $html);
        }
    }

    public function test_heading_paragraphs_carry_the_anchor_of_the_table_of_contents(): void
    {
        $section = Section::make('s');
        $section->addTableOfContents();
        $section->addHeading('Introduction', 1);
        $section->addElement(Heading::make('Details', 2));
        $section->addHeading('Conclusion', 1);

        $this->assertTocLeadsTo(['Introduction', 'Details', 'Conclusion'], $this->render($section));
    }

    public function test_headings_of_a_parsed_file(): void
    {
        $section = $this->parseHtml('<h1>One</h1><p>text</p><h2>Two</h2>')->getSections()[0];
        $section->addTableOfContents();

        $this->assertTocLeadsTo(['One', 'Two'], $this->render($section));
    }

    public function test_heading_paragraph_without_table_of_contents_has_no_id(): void
    {
        $section = Section::make('s');
        $section->addHeading('Introduction', 1);

        $this->assertDoesNotMatchRegularExpression('/<h1[^>]* id=/', $this->render($section));
    }

    public function test_heading_in_a_cell_is_neither_listed_nor_anchored(): void
    {
        $heading = (new Paragraph(ParagraphStyle::make()->setHeadingLevel(2)))->addRun(new TextRun('In a cell'));
        $cell    = (new TableCell())->addElement($heading)->addElement((new Paragraph())->addRun(new TextRun('text')));

        $section = Section::make('s');
        $section->addTableOfContents();
        $section->addHeading('Listed', 1);
        $section->addElement(Table::make()->addRow((new TableRow())->addCell($cell)));

        $html = $this->render($section);

        $this->assertTocLeadsTo(['Listed'], $html);
        $this->assertDoesNotMatchRegularExpression('/<h2[^>]* id=/', $html);
    }

    public function test_an_element_added_twice_gives_its_id_once(): void
    {
        $generated = Heading::make('Twice', 2);
        $named = Heading::make('Named', 2, 'named');
        $bookmark = new Bookmark('mark');
        $section = Section::make('s');
        $section->addTableOfContents();

        foreach ([$generated, $named, $bookmark, $generated, $named, $bookmark] as $element) {
            $section->addElement($element);
        }

        $document = Document::make('html')->addSection($section);
        $renderer = new HtmlRenderer();
        $html = $renderer->render($document);

        preg_match_all('~<(?:h2|a) id="([^"]+)"~', $html, $ids);
        $this->assertCount(3, $ids[1]);
        $this->assertSame($ids[1], array_unique($ids[1]));
        $this->assertSame(4, substr_count($html, '</h2>'));
        $this->assertSame($html, $renderer->render($document), 'the next page starts afresh');
    }
}
