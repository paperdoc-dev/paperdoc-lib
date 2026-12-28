<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Table, TableCell, TableRow};
use Paperdoc\Enum\Format;
use Paperdoc\Support\DocumentManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `format` option: files whose name does not say what they hold (uploads, storage objects).
 */
class DocumentManagerFormatOptionTest extends TestCase
{
    private string $upload;

    protected function setUp(): void
    {
        $this->upload = sys_get_temp_dir() . '/phpUpload' . bin2hex(random_bytes(6));
        file_put_contents($this->upload, "Name,Value\nAlice,100\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->upload);
        @unlink($this->upload . '.out');
    }

    public function test_open_reads_the_file_as_the_given_format(): void
    {
        $this->assertSame('csv', DocumentManager::open($this->upload, ['format' => 'csv'])->getFormat());
        $this->assertSame('csv', DocumentManager::open($this->upload, ['format' => Format::CSV])->getFormat());
        $this->assertSame('md', DocumentManager::open($this->upload, ['format' => 'MD'])->getFormat());
    }

    public function test_open_batch_reads_every_file_as_the_given_format(): void
    {
        $documents = DocumentManager::openBatch([$this->upload, $this->upload], ['format' => 'csv']);

        $this->assertSame(['csv', 'csv'], array_map(static fn ($document): string => $document->getFormat(), $documents));
    }

    public function test_convert_reads_the_source_as_the_given_format(): void
    {
        DocumentManager::convert($this->upload, $this->upload . '.out', 'html', ['format' => 'csv']);

        $this->assertStringContainsString('Alice', (string) file_get_contents($this->upload . '.out'));
    }

    /**
     * The commas belong to the cells: only the option says the tabs split them.
     */
    #[DataProvider('spellingsOfTsv')]
    public function test_a_tsv_file_is_split_by_its_tabs(string $format): void
    {
        file_put_contents($this->upload, "Name\tCity, country\nAda\tLondon, UK\n");
        $expected = [['Name', 'City, country'], ['Ada', 'London, UK']];

        $this->assertSame($expected, self::cells(DocumentManager::open($this->upload, ['format' => $format])));
        $this->assertSame($expected, self::cells(DocumentManager::openBatch([$this->upload], ['format' => $format])[0]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spellingsOfTsv(): iterable
    {
        yield 'lower case' => ['tsv'];
        yield 'upper case' => ['TSV'];
        yield 'with its dot' => ['.tsv'];
    }

    public function test_a_tsv_file_leaves_the_next_csv_file_its_own_delimiter(): void
    {
        DocumentManager::open($this->upload, ['format' => 'tsv']);
        file_put_contents($this->upload, "Name;Note\nAda;tab\there\n");

        $document = DocumentManager::open($this->upload, ['format' => 'csv']);

        $this->assertSame([['Name', 'Note'], ['Ada', "tab\there"]], self::cells($document));
    }

    public function test_a_csv_file_named_tsv_is_split_by_its_commas(): void
    {
        $path = $this->upload . '.tsv';
        file_put_contents($path, "Name,Note\nAda,\"tab\there\"\n");

        try {
            $asCsv = self::cells(DocumentManager::open($path, ['format' => 'csv']));
            $byName = self::cells(DocumentManager::open($path));
        } finally {
            unlink($path);
        }

        $this->assertSame([['Name', 'Note'], ['Ada', "tab\there"]], $asCsv);
        $this->assertSame('Name,Note', $byName[0][0]);
    }

    public function test_an_unknown_format_is_a_usage_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DocumentManager::open($this->upload, ['format' => 'odt']);
    }

    /**
     * @return list<list<string>>
     */
    private static function cells(DocumentInterface $document): array
    {
        $table = $document->getSections()[0]->getElements()[0];
        self::assertInstanceOf(Table::class, $table);

        return array_values(array_map(
            static fn (TableRow $row): array => array_values(array_map(
                static fn (TableCell $cell): string => $cell->getPlainText(),
                $row->getCells(),
            )),
            $table->getRows(),
        ));
    }
}
