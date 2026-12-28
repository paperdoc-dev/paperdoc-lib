<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, Bookmark, Document, Heading, ListBlock, Paragraph, Section, TextRun};
use Paperdoc\Document\Style\ParagraphStyle;
use Paperdoc\Factory\ParserFactory;
use Paperdoc\Support\TocResolver;

/**
 * A heading is a Heading element, or a paragraph whose style carries a
 * heading level: what Section::addHeading() and the Markdown, HTML and
 * DOCX parsers create, and what the renderers print as a heading.
 */
class TocResolverTest extends TestCase
{
    public function test_headings_added_through_the_section_shortcut_are_listed(): void
    {
        $section = Section::make();
        $section->addTableOfContents();
        $introduction = $section->addHeading('Introduction', 1);
        $section->addText('Body text.');
        $details = $section->addHeading('Details', 2);

        $resolver = $this->resolve($section);

        $this->assertTrue($resolver->hasEntries());
        $this->assertSame([
            ['level' => 1, 'text' => 'Introduction', 'anchor' => 'paperdoc-h1', 'generated' => true],
            ['level' => 2, 'text' => 'Details', 'anchor' => 'paperdoc-h2', 'generated' => true],
        ], $resolver->entries());
        $this->assertSame('paperdoc-h1', $resolver->anchorFor($introduction));
        $this->assertSame('paperdoc-h2', $resolver->anchorFor($details));
    }

    /** @return iterable<string, array{string, string}> */
    public static function parsedSources(): iterable
    {
        yield 'markdown' => ['md', "# First\n\nText.\n\n## Second\n\nText.\n"];
        yield 'html' => ['html', '<html><body><h1>First</h1><p>Text.</p><h2>Second</h2><p>Text.</p></body></html>'];
    }

    #[DataProvider('parsedSources')]
    public function test_headings_of_a_parsed_document_are_listed(string $extension, string $content): void
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'paperdoc_toc_');
        $file = $base . '.' . $extension;

        try {
            file_put_contents($file, $content);
            $document = ParserFactory::getParser($file)->parse($file);
        } finally {
            @unlink($file);
            @unlink($base);
        }

        $entries = (new TocResolver($document))->entries();

        $this->assertSame([1, 2], array_column($entries, 'level'));
        $this->assertSame(['First', 'Second'], array_column($entries, 'text'));
    }

    public function test_both_kinds_of_headings_keep_the_document_order(): void
    {
        $quote = Blockquote::make()->addElement($this->headingParagraph('In a quotation', 3));
        $list = ListBlock::bullet();
        $list->addText('Item')->addBlock($this->headingParagraph('In a list item', 4));

        $section = Section::make()
            ->addElement(Heading::make('Element', 1))
            ->addElement($this->headingParagraph('Paragraph', 2))
            ->addElement($quote)
            ->addElement($list);

        $this->assertSame(
            ['Element', 'Paragraph', 'In a quotation', 'In a list item'],
            array_column($this->resolve($section)->entries(), 'text'),
        );
    }

    /**
     * The renderers print any other level as an ordinary paragraph.
     */
    public function test_only_levels_1_to_6_make_a_heading(): void
    {
        $body = Paragraph::make(ParagraphStyle::make())->addRun(TextRun::make('Body'));
        $section = Section::make()
            ->addElement($body)
            ->addElement($this->headingParagraph('Zero', 0))
            ->addElement($this->headingParagraph('Six', 6))
            ->addElement($this->headingParagraph('Seven', 7));

        $resolver = $this->resolve($section);

        $this->assertSame(['Six'], array_column($resolver->entries(), 'text'));
        $this->assertSame('', $resolver->anchorFor($body));
    }

    /**
     * Word documents are full of empty paragraphs left in a heading style:
     * they would be blank lines of the table of contents.
     */
    public function test_a_heading_paragraph_without_text_is_not_listed(): void
    {
        $section = Section::make()
            ->addElement($this->headingParagraph(" \u{00A0}", 1))
            ->addElement(Paragraph::make(ParagraphStyle::make()->setHeadingLevel(1)))
            ->addElement($this->headingParagraph('Chapter', 1));

        $this->assertSame(['Chapter'], array_column($this->resolve($section)->entries(), 'text'));
    }

    public function test_a_generated_anchor_never_takes_an_explicit_one(): void
    {
        $quote = Blockquote::make()->addElement(Bookmark::make('paperdoc-h2'));
        $section = Section::make()
            ->addElement(Heading::make('A', 1))
            ->addElement(Heading::make('B', 1, 'paperdoc-h1'))
            ->addElement($quote)
            ->addElement($this->headingParagraph('C', 1));

        $anchors = array_column($this->resolve($section)->entries(), 'anchor');

        $this->assertSame('paperdoc-h1', $anchors[1]);
        $this->assertCount(3, array_unique($anchors));
        $this->assertNotContains('paperdoc-h2', $anchors);
    }

    /**
     * The number of a generated anchor is the position of its heading, or
     * the next free one.
     */
    public function test_generated_anchors_are_numbered_by_position(): void
    {
        $section = Section::make()
            ->addElement(Bookmark::make('paperdoc-h1'))
            ->addElement(Bookmark::make('paperdoc-h2'))
            ->addElement(Heading::make('A', 1))
            ->addElement(Heading::make('B', 1))
            ->addElement(Heading::make('C', 1, 'c'))
            ->addElement(Heading::make('D', 1, 'd'))
            ->addElement(Heading::make('E', 1, 'e'))
            ->addElement($this->headingParagraph('F', 1))
            ->addElement(Bookmark::make('paperdoc-h7'))
            ->addElement(Heading::make('G', 1));

        $this->assertSame(
            ['paperdoc-h3', 'paperdoc-h4', 'c', 'd', 'e', 'paperdoc-h6', 'paperdoc-h8'],
            array_column($this->resolve($section)->entries(), 'anchor'),
        );
    }

    /**
     * Documents come from JSON payloads of unknown origin, and every HTML,
     * Markdown or PDF rendering resolves the headings. The bound is far above
     * the milliseconds needed, and far below the time of a search that starts
     * over for each heading (200 million steps here).
     */
    public function test_explicit_ids_that_look_generated_do_not_slow_the_search_down(): void
    {
        $count = 20000;
        $section = Section::make();

        for ($i = 1; $i <= $count; $i++) {
            $section->addElement(Bookmark::make('paperdoc-h' . $i));
        }

        for ($i = 1; $i <= $count; $i++) {
            $section->addElement(new Heading());
        }

        $start = hrtime(true);
        $entries = $this->resolve($section)->entries();
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertSame('paperdoc-h' . 2 * $count, $entries[$count - 1]['anchor']);
        $this->assertLessThan(2.0, $seconds);
    }

    /**
     * An element is printed with the anchor of its object, wherever it is
     * in the document.
     */
    public function test_every_entry_of_a_repeated_element_has_the_anchor_it_is_printed_with(): void
    {
        $paragraph = $this->headingParagraph('Paragraph', 1);
        $heading = Heading::make('Element', 1);
        $section = Section::make()
            ->addElement($paragraph)
            ->addElement($heading)
            ->addElement($paragraph)
            ->addElement($heading)
            ->addElement(Heading::make('Last', 1));

        $resolver = $this->resolve($section);

        $this->assertSame(
            ['paperdoc-h1', 'paperdoc-h2', 'paperdoc-h1', 'paperdoc-h2', 'paperdoc-h5'],
            array_column($resolver->entries(), 'anchor'),
        );
        $this->assertSame('paperdoc-h1', $resolver->anchorFor($paragraph));
        $this->assertSame('paperdoc-h2', $resolver->anchorFor($heading));
    }

    public function test_entries_deeper_than_the_maximum_level_are_left_out(): void
    {
        $section = Section::make();
        $section->addHeading('One', 1);
        $section->addHeading('Three', 3);

        $this->assertSame(['One'], array_column($this->resolve($section)->entries(2), 'text'));
    }

    private function headingParagraph(string $text, int $level): Paragraph
    {
        return Paragraph::make(ParagraphStyle::make()->setHeadingLevel($level))->addRun(TextRun::make($text));
    }

    private function resolve(Section $section): TocResolver
    {
        return new TocResolver((new Document('pdf'))->addSection($section));
    }
}
