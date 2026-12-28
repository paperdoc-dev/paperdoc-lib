<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{Image, Paragraph, Section, Table};
use Paperdoc\Parsers\MarkdownParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Inline content: emphasis, links, images, escapes.
 */
class MarkdownParserInlineTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_md_inline_' . uniqid() . '.md';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    private function parse(string $markdown): Section
    {
        file_put_contents($this->path, $markdown);

        return (new MarkdownParser())->parse($this->path)->getSections()[0];
    }

    /**
     * One string per run: its text, then its look in angle brackets
     * (B, I, S, C for code) and its link in braces.
     *
     * @return list<string>
     */
    private function runs(string $markdown): array
    {
        $runs = [];

        foreach ($this->parse($markdown)->getElements() as $element) {
            $this->assertInstanceOf(Paragraph::class, $element);

            foreach ($element->getRuns() as $run) {
                $style = $run->getStyle();
                $look = ($style?->isBold() ? 'B' : '') . ($style?->isItalic() ? 'I' : '')
                    . ($style?->isStrikethrough() ? 'S' : '') . ($style?->getFontFamily() === 'Courier' ? 'C' : '');
                $link = $run->getLink();
                $runs[] = $run->getText()
                    . ($look !== '' ? "<{$look}>" : '')
                    . ($link !== null ? '{' . rtrim($link->getHref() . ' ' . $link->getTitle()) . '}' : '');
            }
        }

        return $runs;
    }

    /** @return list<string> paragraph texts and image sources, in order */
    private function outline(string $markdown): array
    {
        $outline = [];

        foreach ($this->parse($markdown)->getElements() as $element) {
            $outline[] = match (true) {
                $element instanceof Paragraph => $element->getPlainText(),
                $element instanceof Image => "IMG {$element->getSrc()} ({$element->getAlt()})",
                default => $element::class,
            };
        }

        return $outline;
    }

    /* ------------------------------------------------------------- */

    /** @return iterable<string, array{string}> */
    public static function literalText(): iterable
    {
        yield 'function name' => ['Call my_function_name() then open file_name_here.txt.'];
        yield 'environment variables' => ['Set APP_ENV and APP_DEBUG_MODE before DB_HOST.'];
        yield 'URL' => ['See https://example.com/a_b_c/d_e for details.'];
        yield 'arithmetic' => ['Compute 2 * 3 * 4 first.'];
        yield 'double underscores in a word' => ['Then my__private__name.'];
        yield 'accented word' => ['Le mot été_français_ça reste entier.'];
        yield 'bracketed text' => ['See [1] and [a][b].'];
        yield 'backslash in a path' => ['Open C:\Users\me.'];
        yield 'ampersand' => ['R&D at AT&T; ok'];
        yield 'link without its end' => ['[a](b'];
    }

    #[DataProvider('literalText')]
    public function test_text_without_markup_is_kept_verbatim(string $text): void
    {
        $this->assertSame([$text], $this->runs($text));
        $this->assertSame([$text], $this->outline("# {$text}"));
        $this->assertSame(["« {$text} »"], $this->outline("> {$text}"));
        $this->assertSame(["• {$text}"], $this->outline("- {$text}"));

        $table = $this->parse("| {$text} |\n| --- |")->getElements()[0];
        $this->assertInstanceOf(Table::class, $table);
        $this->assertSame($text, $table->getRows()[0]->getCells()[0]->getPlainText());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function markup(): iterable
    {
        yield 'asterisks and underscores' => ['*a* _b_ **c** __d__', ['a<I>', ' ', 'b<I>', ' ', 'c<B>', ' ', 'd<B>']];
        yield 'both at once' => ['***a***', ['a<BI>']];
        yield 'emphasis inside a word' => ['un*frigging*believable', ['un', 'frigging<I>', 'believable']];
        yield 'nested emphasis' => ['**a *b* c**', ['a <B>', 'b<BI>', ' c<B>']];
        yield 'strikethrough is not italic' => ['~~49 EUR~~ 39 EUR', ['49 EUR<S>', ' 39 EUR']];
        yield 'bold strikethrough' => ['**~~a~~**', ['a<BS>']];
        yield 'code keeps its characters' => ['`a*b*_c_ \\* &amp;`', ['a*b*_c_ \\* &amp;<C>']];
        yield 'code holding a backtick' => ['`` `a` ``', ['`a`<C>']];
        yield 'escapes' => ['\\*a\\* 1\\. \\[b\\](c) \\\\', ['*a* 1. [b](c) \\']];
        yield 'character references' => ['&copy; &#8364; &amp;amp; &unknown;', ['© € &amp; &unknown;']];

        yield 'plain link' => ['[site](https://example.com)', ['site{https://example.com}']];
        yield 'link with a title' => ['[site](https://example.com "The Title")', ['site{https://example.com The Title}']];
        yield 'title in single quotes' => ["[site](/a 'T')", ['site{/a T}']];
        yield 'angle brackets' => ['[doc](<https://example.com/my file.pdf>)', ['doc{https://example.com/my file.pdf}']];
        yield 'balanced parentheses' => ['[PHP](https://e.org/PHP_(language)).', ['PHP{https://e.org/PHP_(language)}', '.']];
        yield 'spaces without angle brackets' => ['[doc](my file (1).pdf "T")', ['doc{my file (1).pdf T}']];
        yield 'formatted label' => ['[**a** `b`](u)', ['a<B>{u}', ' {u}', 'b<C>{u}']];
        yield 'formatted link' => ['**[a](u)**', ['a<B>{u}']];
        yield 'brackets in the label' => ['[a [b] \\] c](u)', ['a [b] ] c{u}']];
        yield 'escaped parenthesis' => ['[a](u\\)v)', ['a{u)v}']];
        yield 'autolinks' => ['<https://e.org/a_b> <me@e.org>', ['https://e.org/a_b{https://e.org/a_b}', ' ', 'me@e.org{mailto:me@e.org}']];
    }

    /** @param list<string> $expected */
    #[DataProvider('markup')]
    public function test_inline_markup(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->runs($markdown));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function images(): iterable
    {
        yield 'alone' => ['![Logo](/logo.png "T")', ['IMG /logo.png (Logo)']];
        yield 'inside a sentence' => ['See the ![logo](logo.png) for details.', ['See the for details.', 'IMG logo.png (logo)']];
        yield 'before a caption' => ['![fig](fig1.png) Figure 1 - revenue', ['IMG fig1.png (fig)', 'Figure 1 - revenue']];
        yield 'with spaces, followed by text' => ['![x](y z.png) trailing words', ['IMG y z.png (x)', 'trailing words']];
        yield 'two on a line' => ['![a](a.png) ![b](b.png)', ['IMG a.png (a)', 'IMG b.png (b)']];
        yield 'badge' => ['[![Build](https://ci/badge.svg)](https://ci/build) Project', ['IMG https://ci/badge.svg (Build)', 'Project']];
        yield 'angle brackets' => ['![Chart](<reports/Q3 results (1).png>)', ['IMG reports/Q3 results (1).png (Chart)']];
        yield 'formatted alternative text' => ['![a *b* [c](d)](e.png)', ['IMG e.png (a b c)']];
        yield 'in a heading' => ['# ![Logo](logo.png) Project', ['Project', 'IMG logo.png (Logo)']];
        yield 'as a heading' => ['# ![Paperdoc](logo.png)', ['Paperdoc', 'IMG logo.png (Paperdoc)']];
        yield 'in a list item' => ['- a ![b](c.png)', ['• a ', 'IMG c.png (b)']];
        yield 'in a quotation' => ['> a ![b](c.png)', ['« a »', 'IMG c.png (b)']];
    }

    /** @param list<string> $expected */
    #[DataProvider('images')]
    public function test_every_image_is_kept_and_so_is_the_text_around_it(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->outline($markdown));
    }

    public function test_image_in_a_table_cell(): void
    {
        $table = $this->parse("| a | b |\n| --- | --- |\n| ![x](y.png) | see ![z](z.png) |")->getElements()[0];
        $this->assertInstanceOf(Table::class, $table);
        [$first, $second] = $table->getRows()[1]->getCells();

        $this->assertCount(1, $first->getElements());
        $this->assertInstanceOf(Image::class, $first->getElements()[0]);
        $this->assertSame('y.png', $first->getElements()[0]->getSrc());
        $this->assertCount(2, $second->getElements());
        $this->assertInstanceOf(Image::class, $second->getElements()[1]);
    }
}
