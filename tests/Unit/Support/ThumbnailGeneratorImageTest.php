<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Document\Image;
use Paperdoc\Support\ImageSource;
use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * Which images are read and decoded for a thumbnail.
 */
class ThumbnailGeneratorImageTest extends TestCase
{
    use LimitsMemory;
    use StubsThumbnailConverters;

    private string $memoryLimit;

    protected function setUp(): void
    {
        $this->memoryLimit = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
        ImageSource::confineTo(null);
        ImageSource::setMaxBytes(ImageSource::DEFAULT_MAX_BYTES);
        ImageSource::setMaxPixels(ImageSource::DEFAULT_MAX_PIXELS);
    }

    /* ---------------------------------------------------------------
     | Canvas size
     |--------------------------------------------------------------- */

    #[RequiresPhpExtension('gd')]
    public function test_a_canvas_that_does_not_fit_in_memory_is_not_decoded(): void
    {
        $bomb = $this->bilevelPng(7200, 5000);
        file_put_contents($this->dir . '/bomb.png', $bomb);
        $this->assertLessThan(10_000, strlen($bomb));

        ini_set('memory_limit', '-1');
        $this->assertSame(208, ThumbnailGenerator::resize($bomb)['height'] ?? null, 'A valid image, given enough memory.');

        $this->leaveMemory(100);
        $this->assertNull(ThumbnailGenerator::resize($bomb));
        $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/bomb.png'));
        $this->assertNull(Image::fromData($bomb, 'image/png')->getThumbnail());
    }

    /** The memory left says nothing on the command line, where there is no limit. */
    #[RequiresPhpExtension('gd')]
    public function test_a_canvas_is_bounded_without_a_memory_limit(): void
    {
        ini_set('memory_limit', '-1');
        $image = $this->png(20, 10);
        $this->assertNotNull(ThumbnailGenerator::resize($image));

        ImageSource::setMaxPixels(199);

        $this->assertNull(ThumbnailGenerator::resize($image));
    }

    #[RequiresPhpExtension('gd')]
    public function test_an_image_of_a_pdf_that_does_not_fit_in_memory_is_passed_over(): void
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(400, 300));
        $photo = (string) ob_get_clean();
        // The same photo, whose frame header declares 7200 × 5000 pixels.
        $bomb = (string) preg_replace('/(\xFF\xC0..\x08)..../s', "\${1}\x13\x88\x1C\x20", $photo, 1);
        $this->assertSame(7200, getimagesizefromstring($bomb)[0] ?? null);
        file_put_contents($this->dir . '/scan.pdf', $this->pdf($photo, '/Filter /DCTDecode') . $bomb);

        $this->leaveMemory(100);
        $this->assertSame(225, ThumbnailGenerator::fromFile($this->dir . '/scan.pdf')['height'] ?? null);
    }

    /* ---------------------------------------------------------------
     | TIFF
     |--------------------------------------------------------------- */

    #[RequiresPhpExtension('imagick')]
    public function test_a_tiff_is_converted_to_png(): void
    {
        $tiff = $this->bilevelTiff(800, 600);
        file_put_contents($this->dir . '/scan.tiff', $tiff);
        file_put_contents($this->dir . '/scan.TIF', $tiff);

        foreach ([
            ThumbnailGenerator::fromFile($this->dir . '/scan.tiff'),
            ThumbnailGenerator::fromFile($this->dir . '/scan.TIF'),
            ThumbnailGenerator::resize($tiff),
            Image::fromData($tiff, 'image/tiff')->getThumbnail(),
        ] as $result) {
            $this->assertNotNull($result);
            $this->assertSame(['image/png', 300, 225], [$result['mimeType'], $result['width'], $result['height']]);
            $this->assertStringStartsWith("\x89PNG", $result['data']);
        }

        // Browsers do not display TIFF: it is converted even when it is small enough.
        $this->assertSame('image/png', ThumbnailGenerator::resize($tiff, 1000, 1000)['mimeType'] ?? null);
    }

    #[RequiresPhpExtension('imagick')]
    public function test_a_tiff_thumbnail_shows_the_first_frame(): void
    {
        $frames = new \Imagick();
        $frames->newImage(200, 100, 'red', 'tiff');
        $frames->newImage(100, 200, 'blue', 'tiff');

        $result = ThumbnailGenerator::resize($frames->getImagesBlob());

        $this->assertSame([200, 100], [$result['width'] ?? null, $result['height'] ?? null]);
    }

    /** A scan of several pages. */
    #[RequiresPhpExtension('imagick')]
    public function test_the_page_of_a_tiff_file_can_be_chosen(): void
    {
        $frames = new \Imagick();

        foreach ([200, 210, 220] as $width) {
            $frames->newImage($width, 100, 'red', 'tiff');
        }

        file_put_contents($this->dir . '/scan.tiff', $frames->getImagesBlob());

        $widths = array_map(
            fn (int $page): ?int => ThumbnailGenerator::fromFile($this->dir . '/scan.tiff', page: $page)['width'] ?? null,
            [0, 1, 2, 3],
        );

        $this->assertSame([200, 210, 220, null], $widths);
    }

    #[RequiresPhpExtension('imagick')]
    public function test_a_tiff_that_does_not_fit_in_memory_is_not_decoded(): void
    {
        $bomb = $this->bilevelTiff(7200, 5000);
        // Read by PHP as 8 × 8: the size that counts is the one the decoder sees.
        $disguised = $this->bilevelTiff(7200, 5000, [[256, 8], [257, 8]]);
        $this->assertSame(8, getimagesizefromstring($disguised)[0] ?? null);

        ini_set('memory_limit', '-1');
        $this->assertSame(208, ThumbnailGenerator::resize($bomb)['height'] ?? null, 'A valid image, given enough memory.');

        $this->leaveMemory(100);
        $this->assertNull(ThumbnailGenerator::resize($bomb));
        $this->assertNull(ThumbnailGenerator::resize($disguised));
    }

    #[RequiresPhpExtension('imagick')]
    public function test_a_tiff_leaves_no_temporary_file(): void
    {
        mkdir($this->dir . '/tmp');
        file_put_contents($this->dir . '/scan.tiff', $this->bilevelTiff(800, 600));
        file_put_contents($this->dir . '/broken.tiff', substr($this->bilevelTiff(800, 600), 0, 8));

        $this->assertSame('[300,null]', $this->runPhp(
            'echo json_encode([ThumbnailGenerator::fromFile("$dir/scan.tiff")["width"] ?? null, ThumbnailGenerator::fromFile("$dir/broken.tiff")]);',
            ['sys_temp_dir' => $this->dir . '/tmp'],
        ));
        $this->assertSame(['.', '..'], scandir($this->dir . '/tmp'));
    }

    /* ---------------------------------------------------------------
     | Source
     |--------------------------------------------------------------- */

    public function test_a_remote_source_is_never_contacted(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $url = 'ftp://' . stream_socket_get_name($server, false) . '/image.png';
        $timeout = ini_set('default_socket_timeout', '1');

        try {
            $this->assertNull((new Image($url))->getThumbnail());
            $this->assertNull(ThumbnailGenerator::fromFile($url));
            $read = [$server];
            $write = $except = null;
            $this->assertSame(0, stream_select($read, $write, $except, 0), 'A connection was opened.');
        } finally {
            ini_set('default_socket_timeout', (string) $timeout);
            fclose($server);
        }
    }

    #[RequiresPhpExtension('gd')]
    public function test_the_policy_of_image_source_applies(): void
    {
        mkdir($this->dir . '/media');
        file_put_contents($this->dir . '/media/in.png', $this->png(20, 10));
        file_put_contents($this->dir . '/out.png', $this->png(20, 10));

        $this->assertNotNull((new Image($this->dir . '/out.png'))->getThumbnail());

        ImageSource::confineTo($this->dir . '/media');
        $this->assertNotNull((new Image($this->dir . '/media/in.png'))->getThumbnail());
        $this->assertNull((new Image($this->dir . '/out.png'))->getThumbnail());

        ImageSource::confineTo(null);
        ImageSource::setMaxBytes(10);
        $this->assertNull((new Image($this->dir . '/out.png'))->getThumbnail());
        $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/out.png'));
    }

    /* ---------------------------------------------------------------
     | Fixtures
     |--------------------------------------------------------------- */

    /** A valid black image that takes a few kilobytes whatever its size. */
    private function bilevelPng(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $rows = str_repeat("\0", (1 + intdiv($width + 7, 8)) * $height);

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 1, 0, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress($rows, 9))
            . $chunk('IEND', '');
    }

    /**
     * @param list<array{int, int}> $extraTags tag, value: written after the others
     */
    private function bilevelTiff(int $width, int $height, array $extraTags = []): string
    {
        $pixels = str_repeat("\0", intdiv($width + 7, 8) * $height);
        $tags = [
            [256, $width], [257, $height], [258, 1], [259, 1], [262, 1],
            [273, 8], [277, 1], [278, $height], [279, strlen($pixels)],
            ...$extraTags,
        ];
        $directory = pack('v', count($tags));

        foreach ($tags as [$tag, $value]) {
            $directory .= pack('vvVV', $tag, 4, 1, $value);
        }

        return "II*\0" . pack('V', 8 + strlen($pixels)) . $pixels . $directory . pack('V', 0);
    }
}
