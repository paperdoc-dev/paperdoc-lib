<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Document, Table};
use Paperdoc\Parsers\CsvParser;
use Paperdoc\Support\DocumentManager;

/**
 * A table takes far more memory than the file: only the first rows are
 * read, and a document that does not hold the whole file says so.
 */
class CsvParserRowLimitTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
    }

    public function test_file_cut_at_the_default_limit_is_flagged(): void
    {
        $document = (new CsvParser())->parse($this->csv(10_001));

        $this->assertSame(10_000, $this->rowCount($document));
        $this->assertSame(['csv_truncated' => true, 'csv_max_rows' => 10_000], $document->getMetadata());
    }

    public function test_file_that_fits_is_not_flagged(): void
    {
        $document = (new CsvParser())->parse($this->csv(10_000));

        $this->assertSame(10_000, $this->rowCount($document));
        $this->assertSame([], $document->getMetadata());
    }

    public function test_limit_can_be_changed(): void
    {
        $path = $this->csv(5);
        $parser = new CsvParser();

        $document = $parser->setMaxRows(4)->parse($path);
        $this->assertSame(4, $this->rowCount($document));
        $this->assertSame(['csv_truncated' => true, 'csv_max_rows' => 4], $document->getMetadata());

        $document = $parser->setMaxRows(5)->parse($path);
        $this->assertSame(5, $this->rowCount($document));
        $this->assertSame([], $document->getMetadata());
    }

    public function test_limit_can_be_removed(): void
    {
        $document = (new CsvParser())->setMaxRows(null)->parse($this->csv(10_050));

        $this->assertSame(10_050, $this->rowCount($document));
        $this->assertSame([], $document->getMetadata());
    }

    public function test_limit_below_one_row_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CsvParser())->setMaxRows(0);
    }

    public function test_flag_can_be_exported(): void
    {
        $document = (new CsvParser())->setMaxRows(2)->parse($this->csv(3));
        $this->assertInstanceOf(Document::class, $document);

        $this->assertStringContainsString("csv_truncated: true\ncsv_max_rows: 2\n", DocumentManager::renderAs($document, 'md'));
        $this->assertStringContainsString('"csv_truncated":true', json_encode($document, JSON_THROW_ON_ERROR));
    }

    private function csv(int $rows): string
    {
        $path = sys_get_temp_dir() . '/paperdoc_csv_rows_' . uniqid() . '.csv';
        file_put_contents($path, str_repeat("a,1\n", $rows));
        $this->files[] = $path;

        return $path;
    }

    private function rowCount(DocumentInterface $document): int
    {
        $table = $document->getSections()[0]->getElements()[0];
        self::assertInstanceOf(Table::class, $table);

        return count($table->getRows());
    }
}
