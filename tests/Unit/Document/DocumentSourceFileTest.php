<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image};

/**
 * getThumbnail() draws the file named by the `source_file` metadata. In a
 * JSON payload that path was chosen by whoever wrote the JSON: following it
 * would show them any picture, PDF or office file of the server.
 */
#[RequiresPhpExtension('gd')]
class DocumentSourceFileTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'paperdoc_source_');
        rename($this->file, $this->file . '.png');
        $this->file .= '.png';
        file_put_contents($this->file, self::png(80, 20));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function test_the_source_file_of_a_json_payload_is_not_opened(): void
    {
        $document = Document::fromJson($this->payload());

        $this->assertNull($document->getThumbnail());
        $this->assertNull($document->getThumbnailDataUri());
        $this->assertNull($document->getThumbnailBase64());
    }

    public function test_the_path_stays_in_the_metadata(): void
    {
        $document = Document::fromJson($this->payload());

        $this->assertSame($this->file, $document->getMetadata()['source_file']);
        $this->assertSame($this->file, ((array) json_decode((string) json_encode($document->getMetadata()), true))['source_file']);
    }

    public function test_the_first_image_of_the_document_is_used_instead(): void
    {
        $document = Document::fromJson($this->payload());
        $document->openSection()->addElement(Image::fromData(self::png(20, 80), 'image/png', 20, 80));

        $thumbnail = $document->getThumbnail();

        $this->assertNotNull($thumbnail);
        $this->assertGreaterThan($thumbnail['width'], $thumbnail['height']);
    }

    public function test_a_source_file_set_by_the_application_is_opened(): void
    {
        $document = new Document('pdf');
        $document->setMetadata('source_file', $this->file);
        $this->assertNotNull($document->getThumbnail());

        $reopened = Document::fromJson($this->payload());
        $reopened->setMetadata('source_file', $this->file);
        $this->assertNotNull($reopened->getThumbnail());
    }

    private function payload(): string
    {
        return json_encode(['metadata' => ['source_file' => $this->file]], JSON_THROW_ON_ERROR);
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
