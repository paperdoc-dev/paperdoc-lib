<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\ImageSource;
use Paperdoc\Support\Pdf\PdfEngine;
use Paperdoc\Support\Pdf\PdfImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class PdfEngineImageTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_img_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        ImageSource::confineTo(null);

        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }

        rmdir($this->tmpDir);
    }

    /* -------------------------------------------------------------
     | JPEG
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function readableJpegs(): iterable
    {
        yield 'RGB' => [PdfEngineFixtures::JPEG_RGB, '/DeviceRGB', 8];
        yield 'greyscale' => [PdfEngineFixtures::JPEG_GRAY, '/DeviceGray', 8];
        yield 'progressive' => [PdfEngineFixtures::JPEG_PROGRESSIVE, '/DeviceRGB', 16];
    }

    #[DataProvider('readableJpegs')]
    public function test_a_jpeg_is_copied_through_with_its_own_colour_space(string $fixture, string $colorSpace, int $size): void
    {
        $jpeg = PdfEngineFixtures::jpeg($fixture);
        $image = $this->imageObject($this->draw($jpeg));

        $this->assertSame($jpeg, PdfEngineFixtures::streamData($image));
        $this->assertStringContainsString("/Width {$size} /Height {$size} /ColorSpace {$colorSpace} ", $image);
        $this->assertStringNotContainsString('/SMask', $image);
    }

    /**
     * An Exif block holds the position and time of a shot and a thumbnail
     * of the picture before it was cropped; phones append whole videos.
     */
    public function test_metadata_and_appended_data_do_not_reach_the_pdf(): void
    {
        $jpeg = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_PROGRESSIVE);
        $segment = static fn (string $marker, string $data): string => "\xFF" . $marker . pack('n', strlen($data) + 2) . $data;

        $loaded = "\xFF\xD8"
            . $segment("\xE1", "Exif\0\0GPSLatitude=48.85")
            . $segment("\xE1", "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>")
            . $segment("\xED", "Photoshop 3.0\0byline")
            . $segment("\xFE", 'a comment')
            . "\xFF" // fill byte
            . $segment("\xE2", "ICC_PROFILE\0\x01\x01profile")
            . substr($jpeg, 2)
            . 'ftypmp42 motion photo';

        $data = (string) PdfEngineFixtures::streamData($this->imageObject($this->draw($loaded)));

        foreach (['GPSLatitude', 'xmpmeta', 'byline', 'a comment', 'motion photo'] as $secret) {
            $this->assertStringNotContainsString($secret, $data);
        }

        $this->assertSame(
            "\xFF\xD8" . $segment("\xE2", "ICC_PROFILE\0\x01\x01profile") . substr($jpeg, 2),
            $data,
        );
    }

    #[RequiresPhpExtension('gd')]
    public function test_a_cmyk_jpeg_is_converted_when_gd_can_do_it(): void
    {
        $image = $this->imageObject($this->draw(PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_CMYK)));

        $this->assertStringContainsString('/ColorSpace /DeviceRGB ', $image);
    }

    /**
     * A picture GD must not decode (65 000 × 65 000 pixels here) can
     * still be copied through; its components are then the CMYK ones,
     * stored inverted as the Adobe marker says.
     */
    public function test_a_cmyk_jpeg_copied_through_is_declared_as_cmyk(): void
    {
        $jpeg = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_CMYK);
        $jpeg = str_replace("\xFF\xC0\x00\x14\x08\x00\x08\x00\x08", "\xFF\xC0\x00\x14\x08\xFD\xE8\xFD\xE8", $jpeg);

        $image = $this->imageObject($this->draw($jpeg));

        $this->assertStringContainsString(
            '/Width 65000 /Height 65000 /ColorSpace /DeviceCMYK /BitsPerComponent 8 /Decode [1 0 1 0 1 0 1 0] ',
            $image,
        );
        $this->assertSame($jpeg, PdfEngineFixtures::streamData($image));
    }

    /**
     * GD repairs what it can of a truncated file; a PDF reader may refuse
     * the whole picture.
     */
    #[RequiresPhpExtension('gd')]
    public function test_an_incomplete_jpeg_goes_through_gd(): void
    {
        $image = imagecreatetruecolor(64, 64);
        imagefilledellipse($image, 32, 32, 50, 30, 0xDC3C14);
        ob_start();
        imagejpeg($image, null, 50);
        $jpeg = (string) ob_get_clean();
        $truncated = substr($jpeg, 0, -40);

        $data = (string) PdfEngineFixtures::streamData($this->imageObject($this->draw($truncated)));

        // Encoded again, not the source with an end marker put back.
        $this->assertStringNotContainsString(substr($truncated, -40), $data);
        $this->assertStringEndsWith("\xFF\xD9", $data);
    }

    /**
     * GD does not decode the two pictures below (their frame says
     * 65 000 × 65 000 pixels): what is left is to copy the file, which
     * must not bring its metadata along.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function jpegsLeftToTheReader(): iterable
    {
        $jpeg = str_replace(
            "\xFF\xC0\x00\x11\x08\x00\x08\x00\x08",
            "\xFF\xC0\x00\x11\x08\xFD\xE8\xFD\xE8",
            PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB),
        );
        $body = substr($jpeg, 2);

        // Two bytes of image data out of four are left.
        yield 'end of the file missing' => [substr($body, 0, -4), substr($body, 0, -4) . "\xFF\xD9"];

        $arithmetic = str_replace("\xFF\xC0", "\xFF\xC9", $body);
        yield 'coding most readers do not know' => [$arithmetic, $arithmetic];
    }

    #[DataProvider('jpegsLeftToTheReader')]
    public function test_a_jpeg_gd_cannot_decode_is_copied_without_its_metadata(string $body, string $expected): void
    {
        $exif = "Exif\0\0GPSLatitude=48.85";
        $exif = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;

        $pdf = $this->draw("\xFF\xD8" . $exif . $body);

        $this->assertStringNotContainsString('GPSLatitude', $pdf);
        $this->assertSame("\xFF\xD8" . $expected, PdfEngineFixtures::streamData($this->imageObject($pdf)));
    }

    /**
     * One damaged byte turns the marker of an Exif block into any other,
     * those of the tables and of the image data included.
     */
    public function test_an_exif_block_behind_a_damaged_marker_is_not_copied(): void
    {
        $exif = "Exif\0\0GPSLatitude=48.85";
        $exif = pack('n', strlen($exif) + 2) . $exif;
        $small = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB);
        $frame = "\xFF\xC0\x00\x11\x08\x00\x08\x00\x08";
        // GD does not decode this one.
        $large = str_replace($frame, "\xFF\xC0\x00\x11\x08\xFD\xE8\xFD\xE8", $small);

        foreach (['small' => $small, 'large' => $large] as $size => $jpeg) {
            $afterFrame = strpos($jpeg, "\xFF\xC0") + 19;

            foreach (['start' => 2, 'after the frame' => $afterFrame] as $place => $offset) {
                for ($marker = 1; $marker <= 0xFF; $marker++) {
                    $image = PdfImage::fromBytes(
                        substr($jpeg, 0, $offset) . "\xFF" . chr($marker) . $exif . substr($jpeg, $offset),
                    );

                    $this->assertStringNotContainsString(
                        'GPSLatitude',
                        $image === null ? '' : $image->jpeg,
                        sprintf('%s, %s, marker %02X', $size, $place, $marker),
                    );
                }
            }
        }
    }

    /**
     * The start of a JPEG is enough for getimagesize(); without any image
     * data there is nothing to show, whatever the size it announces.
     */
    public function test_a_jpeg_header_followed_by_something_else_is_skipped(): void
    {
        foreach ([10, 65000] as $side) {
            $frame = "\x08" . pack('n2', $side, $side) . "\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00";
            $pdf = $this->draw("\xFF\xD8\xFF\xC0" . pack('n', strlen($frame) + 2) . $frame . 'DB_PASSWORD=secret');

            $this->assertStringNotContainsString('DB_PASSWORD', $pdf);
            $this->assertStringNotContainsString('/XObject', $pdf);
        }
    }

    /**
     * Arithmetic coding (frame marker C9) is part of the JPEG standard
     * but not of what PDF readers decode.
     */
    #[RequiresPhpExtension('gd')]
    public function test_a_jpeg_in_an_unusual_coding_is_not_copied_through(): void
    {
        $jpeg = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_ARITHMETIC);

        if (@imagecreatefromstring($jpeg) === false) {
            $this->markTestSkipped('GD was built without arithmetic decoding.');
        }

        $data = (string) PdfEngineFixtures::streamData($this->imageObject($this->draw($jpeg)));

        $this->assertStringContainsString("\xFF\xC0\x00\x11", $data);
        $this->assertStringNotContainsString("\xFF\xC9\x00\x11", $data);
        $this->assertColor(220, 0, 0, $data);
    }

    /**
     * Three components are YCbCr for a PDF reader. A JPEG that names them
     * R, G and B holds RGB samples: copied through, red would turn into
     * another colour.
     */
    #[RequiresPhpExtension('gd')]
    public function test_a_jpeg_made_of_rgb_samples_is_not_copied_through(): void
    {
        $jpeg = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB_SAMPLES);
        $this->assertStringContainsString("\x03R\x11\x00G\x11\x00B\x11\x00", $jpeg, 'components of the fixture');

        $data = (string) PdfEngineFixtures::streamData($this->imageObject($this->draw($jpeg)));

        $this->assertStringNotContainsString("\x03R\x11\x00G\x11\x00B\x11\x00", $data);
        $this->assertColor(220, 0, 0, $data);
    }

    /* -------------------------------------------------------------
     | Transparency
     |------------------------------------------------------------- */

    #[RequiresPhpExtension('gd')]
    public function test_an_alpha_channel_becomes_a_soft_mask(): void
    {
        $image = $this->transparentCanvas(4, 2);
        imagesetpixel($image, 1, 0, (int) imagecolorallocatealpha($image, 200, 0, 0, 0));
        imagesetpixel($image, 2, 0, (int) imagecolorallocatealpha($image, 200, 0, 0, 64));

        foreach (['png' => $this->png($image), 'webp' => $this->webp($image)] as $format => $bytes) {
            $pdf = $this->draw($bytes);

            $this->assertSame(
                [0, 255, 126, 0, 0, 0, 0, 0],
                $this->maskOf($pdf),
                $format,
            );
        }
    }

    #[RequiresPhpExtension('gd')]
    public function test_hidden_colour_of_transparent_pixels_is_not_embedded(): void
    {
        // An untouched GD canvas is transparent BLACK.
        $pdf = $this->draw($this->png($this->transparentCanvas(16, 16)));

        $jpeg = imagecreatefromstring((string) PdfEngineFixtures::streamData($this->imageObject($pdf)));
        $this->assertNotFalse($jpeg);
        $this->assertSame(0xFFFFFF, imagecolorat($jpeg, 8, 8));
        $this->assertSame([0], array_values(array_unique($this->maskOf($pdf) ?? [])));
    }

    #[RequiresPhpExtension('gd')]
    public function test_a_transparent_palette_index_becomes_a_soft_mask(): void
    {
        $image = imagecreate(2, 1);
        $this->assertNotFalse($image);
        $key = (int) imagecolorallocate($image, 0, 255, 0);
        imagecolortransparent($image, $key);
        imagesetpixel($image, 1, 0, (int) imagecolorallocate($image, 220, 0, 0));

        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();

        $this->assertSame([0, 255], $this->maskOf($this->draw($gif)));
        $this->assertSame([0, 255], $this->maskOf($this->draw($this->png($image))));
    }

    /**
     * PNG without an alpha channel, whose tRNS chunk names one colour.
     */
    #[RequiresPhpExtension('gd')]
    public function test_a_transparent_colour_of_an_rgb_png_becomes_a_soft_mask(): void
    {
        $image = imagecreatetruecolor(2, 1);
        imagesetpixel($image, 0, 0, 0x0A141E);
        imagesetpixel($image, 1, 0, 0xDC0000);
        $png = $this->png($image);

        $chunk = 'tRNS' . pack('n3', 0x0A, 0x14, 0x1E);
        $position = (int) strpos($png, 'IDAT') - 4;
        $png = substr($png, 0, $position) . pack('N', 6) . $chunk . pack('N', crc32($chunk)) . substr($png, $position);

        $this->assertSame([0, 255], $this->maskOf($this->draw($png)));
    }

    #[RequiresPhpExtension('gd')]
    public function test_an_opaque_image_gets_no_mask(): void
    {
        $image = imagecreatetruecolor(8, 8);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 0x3366CC);
        $png = $this->png($image);

        $this->assertSame(6, ord($png[25]), 'the fixture must have an alpha channel');
        $this->assertNull($this->maskOf($this->draw($png)));
    }

    /**
     * Reading the opacity of every pixel takes PHP a second for 4096 ×
     * 4096 of them, and a file of a few dozen bytes can declare many more.
     * Beyond that the picture is laid on white.
     *
     * @return iterable<string, array{\Closure(): string}>
     */
    public static function hugeTransparentImages(): iterable
    {
        // Upper half: red at 50 %; lower half: transparent black.
        yield 'true colour' => [static fn (): string => self::hugePng(6, "\xFF\x00\x00\x80", "\x00\x00\x00\x00")];
        // 256 different colours, all of them used: neither white nor pink
        // is there, or can be added.
        yield 'palette' => [static fn (): string => self::hugePng(
            3,
            implode('', array_map('chr', range(2, 255))) . str_repeat("\x01", 4100 - 254),
            "\x00",
            'PLTE' . "\x00\x00\x00\xFF\x00\x00" . implode('', array_map(
                static fn (int $i): string => "\x00" . chr($i) . chr(255 - $i),
                range(2, 255),
            )),
            'tRNS' . "\x00\x80",
        )];
        // Without an alpha channel, one colour is declared transparent; the
        // upper half holds the result of the blending already.
        yield 'colour key' => [static fn (): string => self::hugePng(2, "\xFF\x7F\x7F", "\x00\x00\x00", 'tRNS' . "\x00\x00\x00\x00\x00\x00")];
    }

    /**
     * @param \Closure(): string $png
     */
    #[DataProvider('hugeTransparentImages')]
    #[RequiresPhpExtension('gd')]
    public function test_the_transparency_of_a_huge_image_is_laid_on_white(\Closure $png): void
    {
        $image = $this->imageObject($this->draw($png()));

        $this->assertStringNotContainsString('/SMask', $image);

        $jpeg = imagecreatefromstring((string) PdfEngineFixtures::streamData($image));
        $this->assertNotFalse($jpeg);
        $this->assertSame([4100, 4100], [imagesx($jpeg), imagesy($jpeg)]);

        foreach ([[10, 255, 127, 127], [2040, 255, 127, 127], [2060, 255, 255, 255], [4099, 255, 255, 255]] as [$y, $red, $green, $blue]) {
            $color = (int) imagecolorat($jpeg, 4099, $y);

            $this->assertEqualsWithDelta($red, $color >> 16 & 0xFF, 4, "red of row {$y}");
            $this->assertEqualsWithDelta($green, $color >> 8 & 0xFF, 4, "green of row {$y}");
            $this->assertEqualsWithDelta($blue, $color & 0xFF, 4, "blue of row {$y}");
        }
    }

    /**
     * 43 bytes of GIF: a transparent black index, and no pixel data.
     */
    #[RequiresPhpExtension('gd')]
    public function test_a_tiny_gif_declaring_a_huge_transparent_bitmap_is_white(): void
    {
        $gif = 'GIF89a' . pack('v2', 4100, 4100) . "\x80\x00\x00" . "\x00\x00\x00\xFF\xFF\xFF"
            . "\x21\xF9\x04\x01\x00\x00\x00\x00"
            . "\x2C" . pack('v4', 0, 0, 4100, 4100) . "\x00\x02\x02\x44\x01\x00\x3B";

        $image = $this->imageObject($this->draw($gif));

        $this->assertStringNotContainsString('/SMask', $image);
        $this->assertColor(255, 255, 255, (string) PdfEngineFixtures::streamData($image));
    }

    /**
     * 4100 × 4100 pixels in two halves, a few kilobytes. `$upper` and
     * `$lower` are a pixel or a whole row.
     */
    private static function hugePng(int $colorType, string $upper, string $lower, string ...$chunks): string
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 1]);
        self::assertNotFalse($deflate);
        $data = '';

        $length = 4100 * [2 => 3, 3 => 1, 6 => 4][$colorType];

        foreach ([$upper, $lower] as $pixel) {
            $rows = str_repeat("\x00" . str_pad($pixel, $length, $pixel), 50);

            for ($i = 0; $i < 41; $i++) {
                $data .= deflate_add($deflate, $rows, ZLIB_NO_FLUSH);
            }
        }

        $data .= deflate_add($deflate, '', ZLIB_FINISH);
        $png = "\x89PNG\r\n\x1A\n";

        foreach (['IHDR' . pack('N2', 4100, 4100) . "\x08" . chr($colorType) . "\x00\x00\x00", ...$chunks, 'IDAT' . $data, 'IEND'] as $chunk) {
            $png .= pack('N', strlen($chunk) - 4) . $chunk . pack('N', crc32($chunk));
        }

        return $png;
    }

    /* -------------------------------------------------------------
     | What is read
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedSources(): iterable
    {
        yield 'endless device' => ['/dev/zero'];
        yield 'remote wrapper' => ['ftp://127.0.0.1:1/picture.png'];
        yield 'directory' => [__DIR__];
        yield 'not an image' => [__FILE__];
        yield 'missing file' => [__DIR__ . '/missing.png'];
        yield 'empty source' => [''];
    }

    #[DataProvider('refusedSources')]
    public function test_a_source_that_is_not_a_local_image_file_is_skipped(string $source): void
    {
        $engine = new PdfEngine();
        $engine->writeText('body');
        $engine->drawImage($source, 0, 0, 10, 10);
        $engine->drawPageBackgroundImage($source);

        $this->assertStringNotContainsString('/XObject', $engine->output());
    }

    public function test_files_outside_the_image_directory_are_skipped(): void
    {
        $inside = $this->tmpDir . '/in';
        mkdir($inside);
        $outside = $this->tmpDir . '/out.jpg';
        file_put_contents($outside, PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB));

        ImageSource::confineTo($inside);

        $engine = new PdfEngine();
        $engine->writeText('body');
        $engine->drawImage($outside, 0, 0, 10, 10);
        $engine->drawPageBackgroundImage($outside);

        $this->assertStringNotContainsString('/XObject', $engine->output());
    }

    /**
     * 67 bytes of PNG that declare a bitmap of 10 gigabytes.
     */
    public function test_a_bitmap_that_does_not_fit_in_memory_is_not_decoded(): void
    {
        $header = 'IHDR' . pack('N2', 50000, 50000) . "\x08\x06\x00\x00\x00";
        $data = 'IDAT' . (string) gzcompress("\x00");
        $png = "\x89PNG\r\n\x1A\n"
            . pack('N', 13) . $header . pack('N', crc32($header))
            . pack('N', strlen($data) - 4) . $data . pack('N', crc32($data))
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));

        $this->assertStringNotContainsString('/XObject', $this->draw($png));
    }

    /**
     * JPEG cannot hold a side of 70 000 pixels, however few there are in
     * all. The picture is left out, without the warning of the encoder:
     * an application that turns warnings into exceptions would lose the
     * whole document.
     */
    #[RequiresPhpExtension('gd')]
    public function test_a_picture_too_long_for_jpeg_is_skipped(): void
    {
        foreach ([[70000, 2], [2, 70000]] as [$width, $height]) {
            $this->assertStringNotContainsString('/XObject', $this->draw($this->png(imagecreatetruecolor($width, $height))));
        }

        $this->assertStringContainsString('/XObject', $this->draw($this->png(imagecreatetruecolor(65500, 2))));
    }

    /* -------------------------------------------------------------
     | Reuse
     |------------------------------------------------------------- */

    public function test_the_same_picture_is_stored_once_whatever_way_it_comes_in(): void
    {
        $jpeg = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB);
        file_put_contents($this->tmpDir . '/a.jpg', $jpeg);
        file_put_contents($this->tmpDir . '/b.jpg', $jpeg);

        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->drawPageBackgroundImageData($jpeg, 'stretch');
        $engine->drawImage($this->tmpDir . '/a.jpg', 0, 0, 10, 10);
        $engine->drawImage($this->tmpDir . '/b.jpg', 0, 0, 10, 10);
        $engine->drawImageData($jpeg, 0, 0, 10, 10);
        $engine->drawImageData(PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_GRAY), 0, 0, 10, 10);

        $pdf = $engine->output();

        $this->assertSame(2, substr_count($pdf, '/Subtype /Image'));
        $this->assertSame(4, substr_count($pdf, "/Im1 Do\n"));
        $this->assertSame(1, substr_count($pdf, "/Im2 Do\n"));
        $this->assertSame(1, preg_match('/\/XObject << \/Im1 \d+ 0 R \/Im2 \d+ 0 R >>/', $pdf));
    }

    public function test_background_data_is_placed_like_a_background_file(): void
    {
        $jpeg = PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB);
        file_put_contents($this->tmpDir . '/a.jpg', $jpeg);

        foreach (['cover', 'contain', 'auto', 'stretch'] as $size) {
            $fromFile = new PdfEngine();
            $fromFile->drawPageBackgroundImage($this->tmpDir . '/a.jpg', $size);
            $fromData = new PdfEngine();
            $fromData->drawPageBackgroundImageData($jpeg, $size);

            $this->assertSame(
                PdfEngineFixtures::pageContent($fromFile->output()),
                PdfEngineFixtures::pageContent($fromData->output()),
                $size,
            );
        }
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    private function draw(string $bytes): string
    {
        $path = $this->tmpDir . '/image';
        file_put_contents($path, $bytes);

        $engine = new PdfEngine();
        $engine->writeText('body');
        $engine->drawImage($path, 0, 0, 10, 10);

        return $engine->output();
    }

    private function imageObject(string $pdf): string
    {
        $objects = PdfEngineFixtures::objects($pdf);

        return $objects[PdfEngineFixtures::find($objects, '/\/Subtype \/Image .*\/Filter \/DCTDecode/')];
    }

    /**
     * The colour in the middle of the picture, within what JPEG rounds.
     */
    private function assertColor(int $red, int $green, int $blue, string $jpeg): void
    {
        $image = imagecreatefromstring($jpeg);
        $this->assertNotFalse($image);
        $color = (int) imagecolorat($image, intdiv(imagesx($image), 2), intdiv(imagesy($image), 2));

        foreach ([[$red, $color >> 16], [$green, $color >> 8], [$blue, $color]] as [$expected, $actual]) {
            $this->assertEqualsWithDelta($expected, $actual & 0xFF, 4);
        }
    }

    /**
     * @return list<int>|null opacity of every pixel, null without a mask
     */
    private function maskOf(string $pdf): ?array
    {
        $image = $this->imageObject($pdf);

        if (preg_match('/\/SMask (\d+) 0 R/', PdfEngineFixtures::dictionary($image), $m) !== 1) {
            return null;
        }

        $mask = PdfEngineFixtures::objects($pdf)[(int) $m[1]];
        $this->assertStringContainsString('/ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode', $mask);

        return array_map('ord', str_split((string) gzuncompress((string) PdfEngineFixtures::streamData($mask))));
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function transparentCanvas(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 0x7F000000);

        return $image;
    }

    private function png(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function webp(\GdImage $image): string
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD was built without WebP.');
        }

        ob_start();
        imagewebp($image, null, defined('IMG_WEBP_LOSSLESS') ? IMG_WEBP_LOSSLESS : 100);

        return (string) ob_get_clean();
    }
}
