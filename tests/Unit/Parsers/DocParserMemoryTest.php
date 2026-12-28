<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Table;
use Paperdoc\Parsers\DocParser;
use Paperdoc\Tests\Support\BuildsWordDocuments;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * One byte of text — a cell mark — becomes a TableCell, a Paragraph and a
 * TextRun, close to a kilobyte. Running out of memory is a fatal error no
 * caller can catch, so a document that cannot fit is refused beforehand.
 */
class DocParserMemoryTest extends TestCase
{
    use LimitsMemory;
    use BuildsWordDocuments;

    private const IN_TABLE = "\x16\x24\x01";
    private const ROW_END  = "\x16\x24\x01\x17\x24\x01";

    private string $path;
    private string $memoryLimit;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_doc_memory_' . uniqid() . '.doc';
        $this->memoryLimit = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);

        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /**
     * @return iterable<string, array{string, list<array{0: int, 1: string}>}>
     */
    public static function oversizedTexts(): iterable
    {
        yield 'one row of empty cells' => [
            str_repeat("\x07", 200_000) . "\x07End.\r",
            [[200_000, self::IN_TABLE], [1, self::ROW_END], [5, '']],
        ];
        yield 'paragraphs before a table' => [
            str_repeat("a\r", 200_000) . "x\x07\x07End.\r",
            [[400_002, self::IN_TABLE], [1, self::ROW_END], [5, '']],
        ];
        yield 'paragraphs without any table' => [str_repeat("a\r", 200_000), []];
        yield 'cells without paragraph properties' => [str_repeat("a\x07\x07", 200_000) . "\r", []];
    }

    /**
     * @param list<array{0: int, 1: string}> $paragraphs
     */
    #[DataProvider('oversizedTexts')]
    public function test_document_that_cannot_fit_in_memory_is_refused(string $text, array $paragraphs): void
    {
        file_put_contents($this->path, $this->buildWordDocument([[$text, true]], $paragraphs));

        // In a process of its own: a document that is not refused ends it.
        exec(sprintf(
            '%s -d memory_limit=64M -d display_errors=1 -r %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(<<<'PHP'
                require $argv[1];
                try {
                    (new Paperdoc\Parsers\DocParser())->parse($argv[2]);
                    echo 'parsed';
                } catch (Paperdoc\Exceptions\ParserException $e) {
                    echo $e->getMessage();
                }
                PHP),
            escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php'),
            escapeshellarg($this->path),
        ), $output, $code);

        $this->assertStringStartsWith('Document trop volumineux', implode("\n", $output));
        $this->assertSame(0, $code);
    }

    public function test_large_table_that_fits_is_built_in_full(): void
    {
        // 30 000 cells, about 25 MB, with 48 MB to spare.
        $cells = 30_000;
        file_put_contents($this->path, $this->buildWordDocument(
            [[str_repeat("a\x07", $cells) . "\x07End.\r", true]],
            [[2 * $cells, self::IN_TABLE], [1, self::ROW_END], [5, '']],
        ));

        $this->leaveMemory(48);

        $table = (new DocParser())->parse($this->path)->getSections()[0]->getElements()[0];

        $this->assertInstanceOf(Table::class, $table);
        $this->assertCount($cells, $table->getRows()[0]->getCells());
    }

    public function test_blank_paragraphs_are_not_counted_as_content(): void
    {
        // They are skipped, and cost nothing worth refusing the file for.
        file_put_contents($this->path, $this->buildWordDocument([[str_repeat("\r", 200_000) . "End.\r", true]]));

        $this->leaveMemory(32);

        $this->assertCount(1, (new DocParser())->parse($this->path)->getSections()[0]->getElements());
    }
}
