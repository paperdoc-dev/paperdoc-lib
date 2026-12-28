<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Contracts\DocumentElementInterface;
use Paperdoc\Document\{Blockquote, Document, ListBlock, ListItem, Paragraph, Table, TextRun};
use Paperdoc\Document\Style\ParagraphStyle;
use Paperdoc\Renderers\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lines of a text: whatever ends them, and whatever they start with, they
 * are text and not blocks.
 */
class MarkdownRendererLineTest extends TestCase
{
    private function render(DocumentElementInterface $element, string $format = 'docx'): string
    {
        $document = Document::make($format);
        $document->openSection()->addElement($element);

        return rtrim((new MarkdownRenderer())->render($document), "\n");
    }

    private static function paragraph(string $text): Paragraph
    {
        return (new Paragraph())->addRun(new TextRun($text));
    }

    private static function list(string $text): ListBlock
    {
        return ListBlock::bullet()->addItem(ListItem::make($text));
    }

    private static function listWithParagraph(string $text): ListBlock
    {
        return ListBlock::bullet()->addItem(ListItem::make('item')->addBlock(self::paragraph($text)));
    }

    private static function quote(string $text): Blockquote
    {
        $quote = new Blockquote();
        $quote->addElement(self::paragraph($text));

        return $quote;
    }

    private static function table(string ...$cells): Table
    {
        $table = new Table();
        $table->addRowFromArray(array_values($cells));

        return $table;
    }

    /* ------------------------- Line ends ------------------------- */

    /** @return iterable<string, array{string}> */
    public static function lineEnds(): iterable
    {
        yield 'Windows' => ["\r\n"];
        yield 'old Macintosh' => ["\r"];
        yield 'Unix' => ["\n"];
    }

    #[DataProvider('lineEnds')]
    public function test_every_line_end_starts_a_line_that_stays_text(string $end): void
    {
        $text = implode($end, ['Dear all', '# not a title', '---', '| a |', '- b', '===', '2) c']);

        $this->assertSame("Dear all\n\\# not a title\n\\---\n\\| a |\n\\- b\n\\===\n2\\) c", $this->render(self::paragraph($text)));
    }

    #[DataProvider('lineEnds')]
    public function test_every_line_end_is_a_line_break_in_a_cell(string $end): void
    {
        $this->assertSame("| a<br># b<br><br>c |\n| --- |", $this->render(self::table('a' . $end . '# b' . $end . $end . 'c')));
    }

    #[DataProvider('lineEnds')]
    public function test_no_line_end_cuts_a_heading(string $end): void
    {
        $heading = (new Paragraph(ParagraphStyle::make()->setHeadingLevel(2)))->addRun(new TextRun('a' . $end . 'b'));

        $this->assertSame('## a b', $this->render($heading));
    }

    /** @return iterable<string, array{string, string}> */
    public static function cellsWithDelimitersAtALineBreak(): iterable
    {
        yield 'asterisk before' => ["a *\nb* c", 'a * <br>b\* c'];
        yield 'asterisk after' => ["a\n* b", 'a<br> * b'];
        yield 'backslash before' => ["a\\\nb", 'a\\\\<br>b'];
        yield 'at the end' => ["a\n", 'a'];
    }

    #[DataProvider('cellsWithDelimitersAtALineBreak')]
    public function test_line_break_of_a_cell_means_nothing_to_its_neighbours(string $text, string $expected): void
    {
        $this->assertSame("| {$expected} |\n| --- |", $this->render(self::table($text)));
    }

    /* ------------------------- Nested paragraphs ------------------------- */

    /** @return iterable<string, array{string, string}> */
    public static function numberedLines(): iterable
    {
        yield 'full stop' => ['1. Introduction', '1\. Introduction'];
        yield 'parenthesis' => ['1) Introduction', '1\) Introduction'];
        yield 'number alone' => ['1.', '1\.'];
        yield 'second line' => ["See\n2. Scope", "See\n2\\. Scope"];
        yield 'decimal number' => ['1.5 m', '1.5 m'];
        yield 'year' => ['2024. A year', '2024\. A year'];
    }

    #[DataProvider('numberedLines')]
    public function test_number_at_the_start_of_a_nested_line_is_not_a_list(string $text, string $expected): void
    {
        $this->assertSame('> ' . str_replace("\n", "\n> ", $expected), $this->render(self::quote($text)));
        $this->assertSame('- ' . str_replace("\n", "\n  ", $expected), $this->render(self::list($text)));
        $this->assertStringEndsWith("\n  " . str_replace("\n", "\n  ", $expected), $this->render(self::listWithParagraph($text)));
    }

    public function test_nested_content_does_not_start_with_a_blank_line_or_an_indentation(): void
    {
        // "-" and a blank line make an empty item, four spaces an indented code block.
        $this->assertSame('- a', $this->render(self::list("\n\n a")));
        $this->assertSame('> a', $this->render(self::quote('      a')));
    }

    /* ------------------------- Link definitions ------------------------- */

    /** @return iterable<string, array{string, string}> */
    public static function definitions(): iterable
    {
        yield 'reference of a bibliography' => ['[1]: https://a.b/c', '\[1]: https://a.b/c'];
        yield 'with a title' => ['[a b]: u "T"', '\[a b]: u "T"'];
        yield 'address on the next line' => ["[1]:\nu", "\\[1]:\nu"];
        yield 'text' => ['[1]: see the page', '[1]: see the page'];
        yield 'not at the start' => ['See [1]: u', 'See [1]: u'];
        yield 'reference' => ['[1]', '[1]'];
    }

    #[DataProvider('definitions')]
    public function test_text_that_defines_a_link_stays_visible(string $text, string $expected): void
    {
        $this->assertSame($expected, $this->render(self::paragraph($text)));
        $this->assertSame('> ' . str_replace("\n", "\n> ", $expected), $this->render(self::quote($text), 'md'));
    }

    public function test_definitions_of_a_markdown_document_are_kept(): void
    {
        // MarkdownParser stores them as text: escaped, they would no longer
        // define the "[text][1]" of the same document.
        $this->assertSame('[1]: https://a.b/c', $this->render(self::paragraph('[1]: https://a.b/c'), 'md'));
        $this->assertSame('[1]: https://a.b/c', $this->render(self::paragraph('[1]: https://a.b/c'), 'markdown'));
    }
}
