<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table};
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\XlsRenderer;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * What a BIFF8 sheet cannot hold is refused: its row, column and length
 * fields would wrap around, and the file would hold other data than the
 * document without anything saying so.
 */
class XlsRendererLimitsTest extends TestCase
{
    use BuildsBiffWorkbooks;

    private const MAX_ROWS = 65536;

    private const MAX_COLUMNS = 256;

    private const MAX_CELL_LENGTH = 32767;

    public function test_last_row_of_the_format_is_written(): void
    {
        $records = $this->biffRecordsOf((new XlsRenderer())->render($this->documentOf($this->tableOfRows(self::MAX_ROWS))));
        $cells = array_values(array_filter($records, static fn (array $r): bool => $r['type'] === 0x0203));

        $this->assertCount(self::MAX_ROWS, $cells);
        $this->assertSame(pack('v', 65535), substr($cells[self::MAX_ROWS - 1]['data'], 0, 2));
    }

    public function test_more_rows_than_the_format_holds_are_refused(): void
    {
        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('65537 rows');

        (new XlsRenderer())->render($this->documentOf($this->tableOfRows(self::MAX_ROWS + 1)));
    }

    public function test_rows_are_counted_over_the_whole_section(): void
    {
        // A section is one sheet: its tables and paragraphs follow each
        // other in the same rows.
        $section = Section::make('S');
        $section->addText('Title');
        $section->addElement($this->tableOfRows(self::MAX_ROWS));

        $this->expectException(RendererException::class);

        (new XlsRenderer())->render(Document::make('xls')->addSection($section));
    }

    public function test_last_column_of_the_format_is_written(): void
    {
        $row = array_map(static fn (int $i): string => "c{$i}", range(1, self::MAX_COLUMNS));
        $table = Table::make();
        $table->addRowFromArray($row);

        $sheets = $this->sheetsOf($this->parseXlsBytes((new XlsRenderer())->render($this->documentOf($table))));

        $this->assertSame(['S' => [$row]], $sheets);
    }

    public function test_more_columns_than_the_format_holds_are_refused(): void
    {
        $table = Table::make();
        $table->addRowFromArray(['short']);
        $table->addRowFromArray(array_fill(0, self::MAX_COLUMNS + 1, 'x'));

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('row 2 of sheet "S" has 257 cells');

        (new XlsRenderer())->render($this->documentOf($table));
    }

    public function test_longest_cell_of_the_format_is_written(): void
    {
        // An emoji takes two of the 32 767 characters.
        $text = str_repeat('a', self::MAX_CELL_LENGTH - 2) . '😀';
        $table = Table::make();
        $table->addRowFromArray([$text, 'next']);

        $sheets = $this->sheetsOf($this->parseXlsBytes((new XlsRenderer())->render($this->documentOf($table))));

        $this->assertSame(['S' => [[$text, 'next']]], $sheets);
    }

    public function test_longer_cell_than_the_format_holds_is_refused(): void
    {
        $table = Table::make();
        $table->addRowFromArray([str_repeat('a', self::MAX_CELL_LENGTH - 1) . '😀']);

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('32768 characters');

        (new XlsRenderer())->render($this->documentOf($table));
    }

    public function test_failed_write_is_reported(): void
    {
        $table = Table::make();
        $table->addRowFromArray(['x']);

        // The target is an existing directory: nothing can be written there.
        $target = sys_get_temp_dir() . '/paperdoc_xls_target_' . uniqid();
        mkdir($target);

        try {
            (new XlsRenderer())->save($this->documentOf($table), $target);
            $this->fail('save() returned without having written the file');
        } catch (RendererException $e) {
            $this->assertStringContainsString($target, $e->getMessage());
        } finally {
            rmdir($target);
        }
    }

    public function test_saved_file_is_the_rendered_one(): void
    {
        $table = Table::make();
        $table->addRowFromArray(['x', '1']);
        $document = $this->documentOf($table);
        $target = sys_get_temp_dir() . '/paperdoc_xls_' . uniqid() . '.xls';

        try {
            (new XlsRenderer())->save($document, $target);

            $this->assertSame((new XlsRenderer())->render($document), file_get_contents($target));
        } finally {
            @unlink($target);
        }
    }

    /** A table of N rows sharing one row object, so that it stays small. */
    private function tableOfRows(int $count): Table
    {
        $row = Table::make()->addRowFromArray(['1']);
        $table = Table::make();

        for ($i = 0; $i < $count; $i++) {
            $table->addRow($row);
        }

        return $table;
    }

    private function documentOf(Table $table): Document
    {
        $section = Section::make('S');
        $section->addElement($table);

        return Document::make('xls')->addSection($section);
    }
}
