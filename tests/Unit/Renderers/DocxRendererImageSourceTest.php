<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image};
use Paperdoc\Renderers\DocxRenderer;
use Paperdoc\Support\ImageSource;

/**
 * An image source is a string that may come from a parsed Markdown, HTML
 * or JSON document: only a local file that really is an image is ever
 * copied into the package.
 */
class DocxRendererImageSourceTest extends TestCase
{
    private const FIXTURE_PNG = __DIR__ . '/../../Fixtures/Images/paperdoc-logo.png';
    private const FIXTURE_GIF = __DIR__ . '/../../Fixtures/Images/dot.gif';

    private const SECRET = "APP_KEY=base64:c2VjcmV0LXNlY3JldC1zZWNyZXQ=\nDB_PASSWORD=hunter2-not-an-image\n";

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/pdoc_docx_img_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        ImageSource::confineTo(null);

        foreach (glob($this->tmpDir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $entry) {
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
        @rmdir($this->tmpDir);
    }

    /** @return array<string, string> part name => content */
    private function parts(Image ...$images): array
    {
        $doc = Document::make('docx', 'Images');
        $section = $doc->openSection();
        $section->addParagraph('before');
        foreach ($images as $image) {
            $section->addElement($image);
        }
        $section->addParagraph('after');

        $tmp = $this->tmpDir . '/out.docx';
        (new DocxRenderer())->save($doc, $tmp);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp) === true);

        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parts[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $parts;
    }

    /** @param array<string, string> $parts */
    private function assertNothingEmbedded(array $parts): void
    {
        foreach ($parts as $name => $content) {
            $this->assertStringStartsNotWith('word/media/', $name, 'no media part may be written');
            $this->assertStringNotContainsString('hunter2-not-an-image', $content, "the file leaked into {$name}");
        }

        $this->assertStringNotContainsString('<w:drawing>', $parts['word/document.xml']);
        $this->assertStringContainsString('before', $parts['word/document.xml']);
        $this->assertStringContainsString('after', $parts['word/document.xml']);
    }

    public function test_local_file_that_is_not_an_image_is_not_embedded(): void
    {
        $secret = $this->tmpDir . '/.env';
        file_put_contents($secret, self::SECRET);

        $this->assertNothingEmbedded($this->parts(Image::make($secret)));
    }

    public function test_image_extension_does_not_make_a_text_file_an_image(): void
    {
        $secret = $this->tmpDir . '/credentials.png';
        file_put_contents($secret, self::SECRET);

        $this->assertNothingEmbedded($this->parts(Image::make($secret, 120, 80, 'logo')));
    }

    public function test_file_scheme_pointing_at_a_non_image_is_not_embedded(): void
    {
        $secret = $this->tmpDir . '/.env';
        file_put_contents($secret, self::SECRET);

        $this->assertNothingEmbedded($this->parts(Image::make('file://' . $secret)));
    }

    public function test_remote_stream_wrapper_is_never_opened(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped('Cannot listen on the loopback interface: ' . $errstr);
        }

        $address = (string) stream_socket_get_name($server, false);
        $timeout = ini_set('default_socket_timeout', '1');

        try {
            $parts = $this->parts(Image::make('ftp://' . $address . '/logo.png'));
            $connection = @stream_socket_accept($server, 0);
        } finally {
            if ($timeout !== false) {
                ini_set('default_socket_timeout', $timeout);
            }
            fclose($server);
        }

        $this->assertFalse($connection, 'the renderer connected to the host named by the image source');
        $this->assertStringNotContainsString('<w:drawing>', $parts['word/document.xml']);
    }

    public function test_local_image_file_is_embedded(): void
    {
        $parts = $this->parts(Image::make(self::FIXTURE_PNG, 64, 32, 'Logo'));

        $this->assertSame((string) file_get_contents(self::FIXTURE_PNG), $parts['word/media/image1.png'] ?? null);
        $this->assertStringContainsString('<w:drawing>', $parts['word/document.xml']);
        $this->assertStringContainsString('Target="media/image1.png"', $parts['word/_rels/document.xml.rels']);
        $this->assertStringContainsString('<Default Extension="png" ContentType="image/png"/>', $parts['[Content_Types].xml']);
    }

    public function test_local_image_through_the_file_scheme_is_embedded(): void
    {
        $path = (string) realpath(self::FIXTURE_PNG);
        $parts = $this->parts(Image::make('file://' . $path));

        $this->assertSame((string) file_get_contents($path), $parts['word/media/image1.png'] ?? null);
    }

    public function test_media_type_of_a_file_comes_from_its_bytes_not_from_its_name(): void
    {
        // A GIF saved under a .png name.
        $misnamed = $this->tmpDir . '/photo.png';
        copy(self::FIXTURE_GIF, $misnamed);

        $parts = $this->parts(Image::make($misnamed));

        $this->assertArrayHasKey('word/media/image1.gif', $parts);
        $this->assertArrayNotHasKey('word/media/image1.png', $parts);
        $this->assertStringContainsString('Target="media/image1.gif"', $parts['word/_rels/document.xml.rels']);
        $this->assertStringContainsString('<Default Extension="gif" ContentType="image/gif"/>', $parts['[Content_Types].xml']);
    }

    public function test_media_type_of_embedded_data_comes_from_its_bytes(): void
    {
        $gif = (string) file_get_contents(self::FIXTURE_GIF);

        $parts = $this->parts(Image::fromData($gif, 'image/png'));

        $this->assertSame($gif, $parts['word/media/image1.gif'] ?? null);
        $this->assertStringContainsString('<Default Extension="gif" ContentType="image/gif"/>', $parts['[Content_Types].xml']);
        $this->assertStringNotContainsString('Extension="png"', $parts['[Content_Types].xml']);
    }

    public function test_svg_file_is_recognised_by_content(): void
    {
        $svg = $this->tmpDir . '/drawing.svg';
        file_put_contents($svg, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');

        $parts = $this->parts(Image::make($svg, 10, 10));

        $this->assertArrayHasKey('word/media/image1.svg', $parts);
        $this->assertStringContainsString('<Default Extension="svg" ContentType="image/svg+xml"/>', $parts['[Content_Types].xml']);
    }

    public function test_image_outside_the_confined_directory_is_not_embedded(): void
    {
        $inside = $this->tmpDir . '/inside.png';
        copy(self::FIXTURE_PNG, $inside);
        ImageSource::confineTo($this->tmpDir);

        $parts = $this->parts(Image::make(self::FIXTURE_PNG), Image::make($inside));

        $this->assertArrayHasKey('word/media/image1.png', $parts);
        $this->assertArrayNotHasKey('word/media/image2.png', $parts);
        $this->assertSame(1, substr_count($parts['word/document.xml'], '<w:drawing>'));
    }

    /**
     * Guard: a declared type that is not a known one counts as PNG, so its
     * text never reaches the part. It must not start to.
     */
    public function test_content_types_part_stays_well_formed_whatever_type_is_declared(): void
    {
        $parts = $this->parts(Image::fromData('not an image at all', 'image/bmp" /><Default Extension="x'));

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($parts['[Content_Types].xml']));
        $this->assertStringNotContainsString('Extension="x"', $parts['[Content_Types].xml']);
    }
}
