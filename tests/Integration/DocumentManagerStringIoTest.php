<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Table};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\DocumentManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * openString() / convertString(): the temporary file they go through is
 * nobody's business — not in the document, not on the disk afterwards.
 */
class DocumentManagerStringIoTest extends TestCase
{
    private const EXTENSION = 'paperdocstringfixture';

    /** The temporary files the fixture parser was given, with the permissions of their directory. */
    private static array $seen = [];

    private static bool $parserRegistered = false;

    protected function setUp(): void
    {
        self::$seen = [];

        if (! self::$parserRegistered) {
            DocumentManager::registerParser(self::fixtureParser());
            self::$parserRegistered = true;
        }
    }

    /* -------------------------------------------------------------
     | The document
     |------------------------------------------------------------- */

    /**
     * The parsers of these formats use the file name as title when the
     * content holds none.
     */
    #[DataProvider('formatsTitledAfterTheFile')]
    public function test_content_without_title_opens_without_title(string $format): void
    {
        $source = DocumentManager::create($format);
        $source->openSection()->addElement(Table::make()->setHeaders(['Name', 'Value']));
        $content = DocumentManager::renderAs($source, $format);

        $document = DocumentManager::openString($content, $format, ['ocr' => false]);

        $this->assertSame('', $document->getTitle());
        $this->assertArrayNotHasKey('source_file', $document->getMetadata());
        $this->assertStringNotContainsString('paperdoc_', DocumentManager::toJson($document));
        $this->assertStringNotContainsString(
            trim((string) json_encode(sys_get_temp_dir()), '"') . '\/',
            (string) json_encode($document),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formatsTitledAfterTheFile(): iterable
    {
        foreach (['md', 'csv', 'xls', 'doc', 'ppt'] as $format) {
            yield $format => [$format];
        }
    }

    public function test_the_same_content_always_converts_to_the_same_output(): void
    {
        $first = DocumentManager::convertString("# Titre\n\nCorps.", 'md', 'html');

        $this->assertSame($first, DocumentManager::convertString("# Titre\n\nCorps.", 'md', 'html'));
        $this->assertStringNotContainsString('paperdoc_', $first);
    }

    public function test_markdown_gets_no_front_matter_it_did_not_have(): void
    {
        $this->assertSame("# Titre\n\nCorps.", trim(DocumentManager::convertString("# Titre\n\nCorps.", 'md', 'md')));
    }

    public function test_a_title_found_in_the_content_is_kept(): void
    {
        $html = DocumentManager::openString('<html><head><title>Report</title></head><body><p>x</p></body></html>', 'html');
        $markdown = DocumentManager::openString("---\ntitle: Report\n---\n\nBody", 'md');

        $this->assertSame('Report', $html->getTitle());
        $this->assertSame('Report', $markdown->getTitle());
    }

    public function test_a_source_file_claimed_by_the_content_is_not_believed(): void
    {
        $document = DocumentManager::openString("---\nsource_file: /etc/hostname\n---\n\nBody", 'md');

        $this->assertSame('', $document->getMetadata()['source_file'] ?? '');
    }

    /* -------------------------------------------------------------
     | The temporary file
     |------------------------------------------------------------- */

    public function test_the_temporary_file_is_private_unpredictable_and_removed(): void
    {
        DocumentManager::openString('first', self::EXTENSION);
        DocumentManager::openString('second', self::EXTENSION);

        [[$first, $content, $mode], [$second]] = self::$seen;

        $this->assertSame('first', $content);
        $this->assertNotSame($first, $second);
        $this->assertMatchesRegularExpression('/[0-9a-f]{32}/', $first);
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0700, $mode);
        }
        $this->assertFileDoesNotExist($first);
        $this->assertDirectoryDoesNotExist(dirname($first));
    }

    public function test_the_temporary_file_is_removed_when_parsing_fails(): void
    {
        try {
            DocumentManager::openString('fail', self::EXTENSION);
            $this->fail('The parser was expected to fail.');
        } catch (ParserException) {
            $this->assertFileDoesNotExist(self::$seen[0][0]);
            $this->assertDirectoryDoesNotExist(dirname(self::$seen[0][0]));
        }
    }

    /**
     * @param string $ending what the parser runs into, `finally` blocks being skipped
     */
    #[DataProvider('abruptEndings')]
    public function test_the_temporary_file_is_removed_when_the_script_dies(string $ending, string $error): void
    {
        $directory = sys_get_temp_dir() . '/paperdoc_shutdown_test_' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $script = <<<'CODE'
            require $argv[1];
            ini_set('memory_limit', '32M');
            Paperdoc\Support\DocumentManager::registerParser(new class implements Paperdoc\Contracts\ParserInterface {
                public function supports(string $extension): bool
                {
                    return $extension === 'fatal';
                }

                public function parse(string $filename): Paperdoc\Contracts\DocumentInterface
                {
                    echo is_file($filename) ? 'written' : 'missing';
                    ENDING;
                }
            });
            // Two calls that end well first: the list must still hold the third.
            Paperdoc\Support\DocumentManager::openString('a', 'md');
            Paperdoc\Support\DocumentManager::openString('b', 'md');
            Paperdoc\Support\DocumentManager::openString('confidential', 'fatal');
            CODE;

        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r',
                    str_replace('ENDING', $ending, $script), '--', dirname(__DIR__, 2) . '/vendor/autoload.php'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['TMPDIR' => $directory, 'TMP' => $directory, 'TEMP' => $directory],
            );
            $this->assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            proc_close($process);

            $this->assertSame('written', $output);
            $this->assertStringContainsString($error, $errors);
            $this->assertSame([], array_diff(scandir($directory) ?: [], ['.', '..']));
        } finally {
            foreach (glob($directory . '/*') ?: [] as $leftover) {
                array_map('unlink', glob($leftover . '/*') ?: []);
                rmdir($leftover);
            }
            rmdir($directory);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function abruptEndings(): iterable
    {
        yield 'memory limit' => ['$rows = []; while (true) { $rows[] = str_repeat("x", 100); }', 'Allowed memory size'];
        yield 'execution time' => ['set_time_limit(1); while (true) { sqrt(2); }', 'Maximum execution time'];
        yield 'exit' => ['exit(3)', ''];
    }

    #[DataProvider('formatsThatAreNotOne')]
    public function test_a_format_cannot_carry_a_path(string $format): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DocumentManager::openString('content', $format);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formatsThatAreNotOne(): iterable
    {
        yield 'unknown' => ['xyz'];
        yield 'empty' => [''];
        yield 'relative path' => ['/../../tmp/x.md'];
        yield 'backslashes' => ['\\..\\x.md'];
        yield 'null byte' => ["md\0.md"];
        yield 'path a registered parser does not object to' => [self::EXTENSION . '/../../escaped'];
        yield 'null byte a registered parser does not object to' => [self::EXTENSION . "\0"];
    }

    public function test_a_temporary_directory_that_cannot_be_written_is_reported(): void
    {
        $script = <<<'CODE'
            require $argv[1];
            try {
                Paperdoc\Support\DocumentManager::openString('x', 'md');
                echo 'opened';
            } catch (Paperdoc\Exceptions\ParserException $e) {
                echo get_class($e);
            }
            CODE;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, '--', dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['TMPDIR' => '/nonexistent-' . bin2hex(random_bytes(6)), 'TMP' => '/nonexistent', 'TEMP' => '/nonexistent'],
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame([ParserException::class, ''], [$output, $errors]);
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    private static function fixtureParser(): ParserInterface
    {
        $record = static function (string $filename): string {
            $content = (string) file_get_contents($filename);
            self::$seen[] = [$filename, $content, fileperms(dirname($filename)) & 0777];

            return $content;
        };

        return new class (self::EXTENSION, $record) implements ParserInterface {
            public function __construct(private string $extension, private \Closure $record) {}

            public function supports(string $extension): bool
            {
                return str_starts_with($extension, $this->extension);
            }

            public function parse(string $filename): DocumentInterface
            {
                if (($this->record)($filename) === 'fail') {
                    throw new ParserException('Damaged content');
                }

                return Document::make('md');
            }
        };
    }
}
