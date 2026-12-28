<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{PageBreak, Paragraph, Table};
use Paperdoc\Parsers\MarkdownParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Block structure: fences, setext headings, heading levels.
 */
class MarkdownParserBlocksTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_md_blocks_' . uniqid() . '.md';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /**
     * @return list<string> 'H2 text', 'CODE text', 'P text', 'TABLE', 'BREAK'
     */
    private function blocks(string $markdown): array
    {
        file_put_contents($this->path, $markdown);
        $blocks = [];

        foreach ((new MarkdownParser())->parse($this->path)->getSections()[0]->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $level = $element->getStyle()?->getHeadingLevel();
                $isCode = $element->getRuns()[0]->getStyle()?->getFontFamily() === 'Courier';
                $blocks[] = ($level !== null ? 'H' . $level : ($isCode ? 'CODE' : 'P')) . ' ' . $element->getPlainText();
            } else {
                $blocks[] = match (true) {
                    $element instanceof Table => 'TABLE',
                    $element instanceof PageBreak => 'BREAK',
                    default => $element::class,
                };
            }
        }

        return $blocks;
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function fences(): iterable
    {
        yield 'front matter example' => [
            "```yaml\n---\ntitle: x\n---\n```\n\nAfter the block.\n",
            ["CODE ---\ntitle: x\n---", 'P After the block.'],
        ];
        yield 'code starting with an equals line' => ["```\n===\n```\n\nEnd", ['CODE ===', 'P End']];
        yield 'tilde fence starting with dashes' => ["~~~diff\n---\n+++\n~~~\n\nEnd", ["CODE ---\n+++", 'P End']];
        yield 'longer fence quoting a shorter one' => [
            "````markdown\n```js\nalert(1)\n```\n````\n\nEnd",
            ["CODE ```js\nalert(1)\n```", 'P End'],
        ];
        yield 'closing fence may be longer' => ["```\na\n`````\nEnd", ['CODE a', 'P End']];
        yield 'a fence with an info string does not close' => ["```\na\n```php\nb\n```\nEnd", ["CODE a\n```php\nb", 'P End']];
        yield 'the other character does not close' => ["~~~\n```\n~~~\nEnd", ['CODE ```', 'P End']];
        yield 'unclosed fence runs to the end' => ["```\na\n\nb", ["CODE a\n\nb"]];
        yield 'code span written with three backticks' => ["```echo 1``` prints 1\n\nEnd", ['CODE echo 1 prints 1', 'P End']];
    }

    /** @param list<string> $expected */
    #[DataProvider('fences')]
    public function test_fenced_code_block(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->blocks($markdown));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function linesBeforeDashes(): iterable
    {
        yield 'text' => ["Title\n---\nBody", ['H2 Title', 'P Body']];
        yield 'text before equals signs' => ["Title\n===\nBody", ['H1 Title', 'P Body']];
        yield 'list item' => ["- item\n---\nBody", ['P • item', 'BREAK', 'P Body']];
        yield 'numbered item' => ["1. item\n---\nBody", ['P 1. item', 'BREAK', 'P Body']];
        yield 'quotation' => ["> quoted\n---\nBody", ['P « quoted »', 'BREAK', 'P Body']];
        yield 'table row' => ["| a | b |\n---\nBody", ['TABLE', 'BREAK', 'P Body']];
    }

    /** @param list<string> $expected */
    #[DataProvider('linesBeforeDashes')]
    public function test_only_a_paragraph_line_can_be_a_setext_heading(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->blocks($markdown));
    }

    /** @return iterable<string, array{string, string}> */
    public static function thematicBreaks(): iterable
    {
        yield 'dashes' => ['---', 'BREAK'];
        yield 'asterisks' => ['****', 'BREAK'];
        yield 'underscores' => ['___', 'BREAK'];
        yield 'bold dashes' => ['**---**', 'P ---'];
        yield 'mixed characters' => ['-*-', 'P -*-'];
    }

    #[DataProvider('thematicBreaks')]
    public function test_a_thematic_break_repeats_one_character(string $markdown, string $expected): void
    {
        $this->assertSame(['P Before', $expected, 'P After'], $this->blocks("Before\n\n{$markdown}\n\nAfter"));
    }

    public function test_six_heading_levels(): void
    {
        $this->assertSame(
            ['H1 a', 'H2 b', 'H3 c', 'H4 d', 'H5 e', 'H6 f'],
            $this->blocks("# a\n## b\n### c\n#### d\n##### e\n###### f\n"),
        );
    }

    /** Closing hashes are decoration, unless they belong to a word or are escaped. */
    public function test_closing_hashes_of_a_heading(): void
    {
        $this->assertSame(
            ['H2 Title', 'H2 About C#', 'H2 Number #'],
            $this->blocks("## Title ##\n\n## About C#\n\n## Number \\#\n"),
        );
    }
}
