<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{Document, Table};
use Paperdoc\Parsers\MarkdownParser;
use Paperdoc\Renderers\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A table has one delimiter row, under its header: anywhere else, dashes
 * are what the cells hold.
 */
class MarkdownParserTableRowsTest extends TestCase
{
    private function parse(string $markdown): Document
    {
        $path = sys_get_temp_dir() . '/paperdoc_md_rows_' . uniqid() . '.md';
        file_put_contents($path, $markdown);

        try {
            $document = (new MarkdownParser())->parse($path);
        } finally {
            unlink($path);
        }

        $this->assertInstanceOf(Document::class, $document);

        return $document;
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function tables(): iterable
    {
        yield 'row without a value' => ["| a | b |\n| --- | --- |\n| 1 | 2 |\n| - | - |\n| 3 | -- |", ['a,b', '1,2', '-,-', '3,--']];
        yield 'last row' => ["| a |\n|:-:|\n| :-- |", ['a', ':--']];
        yield 'header made of dashes' => ["| - | - |\n| --- | --- |\n| 1 | 2 |", ['-,-', '1,2']];
        yield 'no header' => ["| --- |\n| 1 |\n| - |", ['1', '-']];
        yield 'no delimiter row' => ["| a |\n| b |\n| - |", ['a', 'b', '-']];
        yield 'usual table' => ["| a | b |\n|:--|--:|\n| 1 | 2 |", ['a,b', '1,2']];
    }

    /** @param list<string> $expected cells of each row */
    #[DataProvider('tables')]
    public function test_only_the_line_under_the_header_is_a_delimiter_row(string $markdown, array $expected): void
    {
        $table = $this->parse($markdown)->getSections()[0]->getElements()[0];
        $this->assertInstanceOf(Table::class, $table);

        $this->assertSame($expected, array_map(
            static fn ($row): string => implode(',', array_map(static fn ($cell): string => $cell->getPlainText(), $row->getCells())),
            $table->getRows(),
        ));
    }

    public function test_every_row_survives_a_round_trip(): void
    {
        $markdown = "| Item | Price |\n| --- | --- |\n| A | 3 |\n| - | - |\n| :-: | --- |";

        $this->assertSame($markdown, rtrim((new MarkdownRenderer())->render($this->parse($markdown)), "\n"));
    }
}
