<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image};
use Paperdoc\Enum\Format;
use Paperdoc\Support\DocumentManager;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * thumbnail() renders the file a document was read from. Which file that is
 * is what open() knows, not what the document says.
 */
#[RequiresPhpExtension('gd')]
class DocumentManagerSourceFileTest extends TestCase
{
    private static bool $parserRegistered = false;

    private string $file = '';

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/paperdoc_source_test_' . bin2hex(random_bytes(6)) . '.png';
        copy(dirname(__DIR__) . '/Fixtures/Images/paperdoc-logo.png', $this->file);

        if (! self::$parserRegistered) {
            DocumentManager::registerParser(self::pngParser());
            self::$parserRegistered = true;
        }
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function test_the_thumbnail_of_an_opened_file_shows_that_file(): void
    {
        $document = DocumentManager::open($this->file, ['ocr' => false]);
        [$other] = DocumentManager::openBatch([$this->file], ['ocr' => false]);

        $this->assertNotNull(DocumentManager::thumbnail($document));
        $this->assertStringStartsWith('data:image/', (string) DocumentManager::thumbnailDataUri($document));
        $this->assertNotSame('', (string) DocumentManager::thumbnailBase64($other));
        $this->assertSame(realpath($this->file), $document->getMetadata()['source_file']);
    }

    public function test_a_source_file_claimed_by_json_is_not_read(): void
    {
        $document = DocumentManager::openJson((string) json_encode([
            'format' => 'pdf',
            'metadata' => ['source_file' => $this->file],
        ]));

        $this->assertNull(DocumentManager::thumbnail($document));
        $this->assertNull(DocumentManager::thumbnailDataUri($document));
        $this->assertNull(DocumentManager::thumbnailBase64($document));
        $this->assertSame($this->file, $document->getMetadata()['source_file']);
    }

    public function test_a_source_file_claimed_by_front_matter_is_not_read(): void
    {
        $document = DocumentManager::openString("---\nsource_file: {$this->file}\n---\n\nBody", 'md', ['ocr' => false]);

        $this->assertNull(DocumentManager::thumbnail($document));
    }

    public function test_a_document_without_file_shows_its_first_picture(): void
    {
        $document = DocumentManager::create('pdf');
        $document->openSection()->addElement(
            Image::fromData((string) file_get_contents($this->file), 'image/png'),
        );

        $thumbnail = DocumentManager::thumbnail($document, 40, 40);

        $this->assertNotNull($thumbnail);
        $this->assertLessThanOrEqual(40, max($thumbnail['width'], $thumbnail['height']));
        $this->assertSame(
            'data:' . $thumbnail['mimeType'] . ';base64,' . base64_encode($thumbnail['data']),
            DocumentManager::thumbnailDataUri($document, 40, 40),
        );
        $this->assertSame(base64_encode($thumbnail['data']), DocumentManager::thumbnailBase64($document, 40, 40));
    }

    /**
     * Thumbnails of pictures need no external program, those of office files do.
     */
    private static function pngParser(): ParserInterface
    {
        return new class implements ParserInterface {
            public function supports(string $extension): bool
            {
                return $extension === 'png';
            }

            public function parse(string $filename): DocumentInterface
            {
                return Document::make('pdf');
            }
        };
    }

    public function test_the_thumbnail_follows_the_format_the_file_was_opened_as(): void
    {
        $upload = tempnam(sys_get_temp_dir(), 'paperdoc_upload_');
        $this->assertIsString($upload);
        file_put_contents($upload, "Name,City\nAda,London\n");

        try {
            $document = DocumentManager::open($upload, ['format' => 'csv']);
            [$fromBatch] = DocumentManager::openBatch([$upload], ['format' => Format::CSV]);

            $this->assertNotNull(DocumentManager::thumbnail($document));
            $this->assertNotNull(DocumentManager::thumbnail($fromBatch));

            // Another file, whose format is again the one of its extension.
            $document->setMetadata('source_file', $upload);
            $this->assertNull(DocumentManager::thumbnail($document));
        } finally {
            unlink($upload);
        }
    }
}
