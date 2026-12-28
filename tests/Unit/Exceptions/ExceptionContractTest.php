<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Exceptions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Contracts\ParserInterface;
use Paperdoc\Document\Document;
use Paperdoc\Exceptions\InvalidDocumentException;
use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Parsers\AbstractParser;
use Paperdoc\Parsers\CsvParser;
use Paperdoc\Parsers\DocParser;
use Paperdoc\Parsers\DocxParser;
use Paperdoc\Parsers\HtmlParser;
use Paperdoc\Parsers\MarkdownParser;
use Paperdoc\Parsers\PdfParser;
use Paperdoc\Parsers\PptParser;
use Paperdoc\Parsers\PptxParser;
use Paperdoc\Parsers\XlsParser;
use Paperdoc\Parsers\XlsxParser;
use Paperdoc\Renderers\HtmlRenderer;

/**
 * What callers may rely on: a file Paperdoc cannot read is reported with a
 * Paperdoc exception, never with a native PHP error.
 */
class ExceptionContractTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_contract_tests_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*');
        if ($files) {
            array_map('unlink', $files);
        }
        @rmdir($this->tmpDir);
    }

    /**
     * @return iterable<string, array{ParserInterface, string}>
     */
    public static function parsers(): iterable
    {
        yield 'csv' => [new CsvParser(), 'csv'];
        yield 'doc' => [new DocParser(), 'doc'];
        yield 'docx' => [new DocxParser(), 'docx'];
        yield 'html' => [new HtmlParser(), 'html'];
        yield 'md' => [new MarkdownParser(), 'md'];
        yield 'pdf' => [new PdfParser(), 'pdf'];
        yield 'ppt' => [new PptParser(), 'ppt'];
        yield 'pptx' => [new PptxParser(), 'pptx'];
        yield 'xls' => [new XlsParser(), 'xls'];
        yield 'xlsx' => [new XlsxParser(), 'xlsx'];
    }

    #[DataProvider('parsers')]
    public function test_missing_file_is_a_parser_exception(ParserInterface $parser, string $extension): void
    {
        $this->expectException(ParserException::class);

        $parser->parse($this->tmpDir . '/does-not-exist.' . $extension);
    }

    /**
     * @return iterable<string, array{ParserInterface, string, string}>
     */
    public static function damagedFiles(): iterable
    {
        $ole2 = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
        $zip = "PK\x03\x04";

        // A well-formed header (512-byte sectors, 64-byte mini-sectors)
        // announcing 2^32 − 1 DIFAT sectors, the first of which is its own
        // successor.
        $ole2Loop = str_pad($ole2 . str_repeat("\x00", 16) . "\x3E\x00\x03\x00\xFE\xFF\x09\x00\x06\x00", 44, "\x00")
            . pack('V', 0xFFFFFFFF)          // FAT sectors
            . pack('V', 0)                   // first directory sector
            . pack('V', 0)                   // transaction signature
            . pack('V', 4096)                // mini stream cutoff
            . pack('V', 0xFFFFFFFE)          // first mini FAT sector
            . pack('V', 0)                   // mini FAT sectors
            . pack('V', 0)                   // first DIFAT sector
            . pack('V', 0xFFFFFFFF)          // DIFAT sectors
            . str_repeat(pack('V', 0), 109)  // header DIFAT: FAT in sector 0
            . str_repeat(pack('V', 0), 128); // sector 0 points to itself

        $contents = [
            'empty' => '',
            'binary noise' => str_repeat("\x00\xFF\xFE\x01\x80<\xC3(", 200),
            'pdf header only' => "%PDF-1.7\n",
            'pdf cut inside an object' => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
                . "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
                . "3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n"
                . "4 0 obj\n<< /Length 999 /Filter /FlateDecode >>\nstream\n\x78\x9C\x01\x02",
            'pdf with reference loops' => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
                . "2 0 obj\n<< /Type /Pages /Kids [2 0 R 3 0 R] /Parent 2 0 R /Count -5 >>\nendobj\n"
                . "3 0 obj\n<< /Type /Page /Parent 3 0 R /Contents [4 0 R 4 0 R 99 0 R] /Resources 3 0 R >>\nendobj\n"
                . "4 0 obj\n<< /Length 4 0 R >>\nstream\nBT /F1 0 Tf (x) Tj [ ( <\nendstream\nendobj\n",
            'ole2 header only' => $ole2 . str_repeat("\x00", 16),
            'ole2 header and noise' => $ole2 . str_repeat("\xFF\xFE\x7F\x00\x09\x08", 400),
            'ole2 chains looping on themselves' => $ole2Loop,
            'zip signature only' => $zip,
            'zip signature and noise' => $zip . str_repeat("\x14\x00\x00\x00\x08\x00\xFF", 300),
            'markup cut short' => '<html><body><table><tr><td colspan="-3" rowspan="x"><p><b>text',
        ];

        foreach (self::parsers() as $name => [$parser, $extension]) {
            foreach ($contents as $label => $content) {
                yield "{$name}: {$label}" => [$parser, $extension, $content];
            }
        }
    }

    #[DataProvider('damagedFiles')]
    public function test_damaged_file_never_escapes_as_a_native_error(
        ParserInterface $parser,
        string $extension,
        string $content,
    ): void {
        $path = $this->tmpDir . '/damaged.' . $extension;
        file_put_contents($path, $content);

        try {
            $result = $parser->parse($path);
        } catch (PaperdocException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }

        $this->assertInstanceOf(DocumentInterface::class, $result);
    }

    public function test_native_error_inside_a_parser_is_reported_with_its_cause(): void
    {
        $parser = new class () extends AbstractParser {
            public function parse(string $filename): DocumentInterface
            {
                return $this->guard($filename, static function (): DocumentInterface {
                    // What issue #12 was: PHP turning a numeric string key
                    // into an int behind the parser's back.
                    /** @var array<array-key, string> $map */
                    $map = ['0041' => 'A', '12' => 'B'];

                    return new Document(str_repeat('x', strlen(array_key_last($map))));
                });
            }
        };

        try {
            $parser->parse('/tmp/broken.pdf');
            $this->fail('A ParserException was expected.');
        } catch (ParserException $e) {
            $this->assertStringContainsString('/tmp/broken.pdf', $e->getMessage());
            $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    public function test_paperdoc_exceptions_pass_through_unchanged(): void
    {
        $original = new InvalidDocumentException('already typed');

        $parser = new class ($original) extends AbstractParser {
            public function __construct(private readonly PaperdocException $error) {}

            public function parse(string $filename): DocumentInterface
            {
                return $this->guard($filename, fn (): DocumentInterface => throw $this->error);
            }
        };

        try {
            $parser->parse('/tmp/any.pdf');
            $this->fail('The original exception was expected.');
        } catch (PaperdocException $e) {
            $this->assertSame($original, $e);
        }
    }

    public function test_unwritable_destination_is_a_renderer_exception(): void
    {
        // A regular file where a directory is needed.
        $blocker = $this->tmpDir . '/not-a-directory';
        file_put_contents($blocker, 'x');

        $this->expectException(RendererException::class);

        (new HtmlRenderer())->save(new Document('html'), $blocker . '/sub/out.html');
    }

    public function test_save_that_cannot_write_is_a_renderer_exception(): void
    {
        // The destination exists and is a directory: nothing can be
        // written there, and save() must not return as if it had been.
        $target = $this->tmpDir . '/out.html';
        mkdir($target);

        try {
            (new HtmlRenderer())->save(new Document('html'), $target);
            $this->fail('A RendererException was expected.');
        } catch (RendererException $e) {
            $this->assertStringContainsString($target, $e->getMessage());
        } finally {
            rmdir($target);
        }
    }
}
