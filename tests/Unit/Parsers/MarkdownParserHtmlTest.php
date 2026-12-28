<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{Bookmark, Document, Image, PageBreak, Paragraph, Section, Table};
use Paperdoc\Parsers\MarkdownParser;
use Paperdoc\Renderers\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The HTML a Markdown file may hold: comments are not text, "<br>" and the
 * anchors MarkdownRenderer writes have a meaning, any other tag is text.
 */
class MarkdownParserHtmlTest extends TestCase
{
    private function parse(string $markdown): Document
    {
        $path = sys_get_temp_dir() . '/paperdoc_md_html_' . uniqid() . '.md';
        file_put_contents($path, $markdown);

        try {
            $document = (new MarkdownParser())->parse($path);
        } finally {
            unlink($path);
        }

        $this->assertInstanceOf(Document::class, $document);

        return $document;
    }

    /** @return list<string> one entry per element */
    private function blocks(string $markdown): array
    {
        return array_map(static fn (object $element): string => match (true) {
            $element instanceof Paragraph => $element->getPlainText(),
            $element instanceof Bookmark => 'BOOKMARK ' . $element->getId(),
            $element instanceof Image => 'IMAGE',
            $element instanceof PageBreak => 'BREAK',
            $element instanceof Table => 'TABLE ' . implode(';', array_map(
                static fn ($row): string => implode(',', array_map(static fn ($cell): string => $cell->getPlainText(), $row->getCells())),
                $element->getRows(),
            )),
            default => $element::class,
        }, array_values(array_merge(...array_map(static fn (Section $section): array => $section->getElements(), $this->parse($markdown)->getSections()))));
    }

    private function roundTrip(string $markdown): string
    {
        return rtrim((new MarkdownRenderer())->render($this->parse($markdown)), "\n");
    }

    /* ------------------------- Comments ------------------------- */

    /** @return iterable<string, array{string, list<string>}> */
    public static function comments(): iterable
    {
        yield 'on its line' => ["a\n\n<!-- toc -->\n\nb", ['a', 'b']];
        yield 'over several blocks' => ["<!-- a\n\n# not a title\n\n- b -->\n\nc", ['c']];
        yield 'end of the line that closes it' => ["<!-- a\nb --> c\nd", ['c d']];
        yield 'two on a line' => ['<!-- a --> <!-- b --> c', ['c']];
        yield 'the shortest ones' => ["<!-->\n\n<!--->\n\n<!---->a", ['a']];
        yield 'it ends a paragraph' => ["a\n<!-- b -->\nc", ['a', 'c']];
        yield 'it ends a table' => ["| a |\n| --- |\n| b |\n<!-- | c | -->\nd", ['TABLE a;b', 'd']];
        yield 'inside a sentence' => ['a <!-- b --> c', ['a c']];
        yield 'inside a word' => ['a<!-- b -->c', ['ac']];
        yield 'after a heading' => ['# a <!-- omit in toc -->', ['a']];
        yield 'in a cell' => ["| <!-- a --> | b <!-- c --> |\n| --- | --- |", ['TABLE ,b']];
        yield 'in code' => ["`<!-- a -->`\n\n```\n<!-- b -->\n```", ['<!-- a -->', '<!-- b -->']];
        yield 'escaped' => ['\<!-- a -->', ['<!-- a -->']];
        yield 'never closed' => ["a\n\n<!-- b\n\nc", ['a', '<!-- b', 'c']];
        yield 'alone and never closed' => ['<!--', ['<!--']];
        yield 'never closed in a sentence' => ['a <!-- b', ['a <!-- b']];
    }

    /** @param list<string> $expected */
    #[DataProvider('comments')]
    public function test_comment_is_not_text(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->blocks($markdown));
    }

    /* ------------------------- Line breaks ------------------------- */

    /** @return iterable<string, array{string, string}> */
    public static function cells(): iterable
    {
        yield 'break' => ['a<br>b', "a\nb"];
        yield 'other spellings' => ['a <br/> b<BR />c', "a\nb\nc"];
        yield 'two breaks' => ['a<br><br>b', "a\n\nb"];
        yield 'nothing to break' => ['<br>a<br>', 'a'];
        yield 'alone' => ['<br>', ''];
        yield 'in code' => ['`<br>`', '<br>'];
        yield 'escaped' => ['a\<br>b', 'a<br>b'];
        yield 'never closed' => ['a<br', 'a<br'];
        yield 'another tag' => ['a<b>b</b>', 'a<b>b</b>'];
    }

    #[DataProvider('cells')]
    public function test_break_in_a_cell_is_a_line_break(string $cell, string $expected): void
    {
        $this->assertSame(['TABLE ' . $expected], $this->blocks("| {$cell} |\n| --- |"));
    }

    public function test_break_outside_a_table_is_not_lost(): void
    {
        $this->assertSame(['a<br>b'], $this->blocks('a<br>b'));
    }

    public function test_line_breaks_of_a_cell_survive_a_round_trip(): void
    {
        $markdown = "| Step | Notes |\n| --- | --- |\n| 1 | first<br>**second**<br><br>last |";

        $this->assertSame($markdown, $this->roundTrip($markdown));
    }

    /* ------------------------- Anchors ------------------------- */

    /** @return iterable<string, array{string, list<string>}> */
    public static function anchors(): iterable
    {
        yield 'as MarkdownRenderer writes it' => ["<a id=\"top\"></a>\n\n# Title", ['BOOKMARK top', 'Title']];
        yield 'the older attribute' => ["<a name='top'></a>\n# Title", ['BOOKMARK top', 'Title']];
        yield 'entities' => ['<a id="a&amp;b"></a>', ['BOOKMARK a&b']];
        yield 'after a paragraph' => ["a\n<a id=\"x\"></a>\nb", ['a', 'BOOKMARK x', 'b']];
        yield 'before a rule' => ["<a id=\"x\"></a>\n---", ['BOOKMARK x', 'BREAK']];
        yield 'without a name' => ['<a id=""></a>', ['<a id=""></a>']];
        yield 'with a blank name' => ['<a id="&#32;"></a>', ['<a id=" "></a>']];
        yield 'with a text' => ['<a id="x">y</a>', ['<a id="x">y</a>']];
        yield 'inside a sentence' => ['a <a id="x"></a> b', ['a <a id="x"></a> b']];
    }

    /** @param list<string> $expected */
    #[DataProvider('anchors')]
    public function test_anchor_alone_on_its_line_is_a_bookmark(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->blocks($markdown));
    }

    public function test_bookmark_survives_a_round_trip(): void
    {
        $markdown = "<a id=\"a&amp;b\"></a>\n\n# Title\n\nSee [the top](#a&b)";

        $this->assertSame($markdown, $this->roundTrip($markdown));
    }

    /* ------------------------- Cost ------------------------- */

    /** @return iterable<string, array{string}> */
    public static function costlyInputs(): iterable
    {
        yield 'comments on one line' => [str_repeat('<!---->', 100000)];
        yield 'comments in a sentence' => ['a' . str_repeat('<!---->', 100000)];
        yield 'lines that open a comment' => [str_repeat("<!--\n", 30000)];
        yield 'opened comments in a sentence' => ['a' . str_repeat('<!--', 50000)];
        yield 'breaks in a cell' => ['| ' . str_repeat('a<br>', 60000) . ' |'];
        yield 'unfinished breaks in a cell' => ['| ' . str_repeat('<br ', 60000) . ' |'];
        yield 'unfinished anchor' => ['<a id="' . str_repeat('x', 200000)];
    }

    #[DataProvider('costlyInputs')]
    public function test_cost_grows_with_the_size_of_the_file(string $markdown): void
    {
        $start = microtime(true);
        $this->parse($markdown);

        $this->assertLessThan(10.0, microtime(true) - $start);
    }
}
