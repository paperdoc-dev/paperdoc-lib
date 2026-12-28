<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\ImageSource;

class ImageSourceTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_image_source_' . uniqid();
        mkdir($this->dir . '/assets/nested', 0755, true);

        file_put_contents($this->dir . '/assets/pixel.png', (string) base64_decode(self::PNG, true));
        file_put_contents($this->dir . '/assets/nested/pixel.png', (string) base64_decode(self::PNG, true));
        file_put_contents($this->dir . '/assets/logo.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>');
        file_put_contents($this->dir . '/secret.env', "APP_KEY=base64:c2VjcmV0\nDB_PASSWORD=hunter2\n");
        file_put_contents($this->dir . '/outside.png', (string) base64_decode(self::PNG, true));
    }

    protected function tearDown(): void
    {
        ImageSource::confineTo(null);
        ImageSource::setMaxBytes(ImageSource::DEFAULT_MAX_BYTES);
        ImageSource::setMaxPixels(ImageSource::DEFAULT_MAX_PIXELS);

        foreach (['/assets/nested/pixel.png', '/assets/pixel.png', '/assets/logo.svg', '/secret.env', '/outside.png'] as $file) {
            @unlink($this->dir . $file);
        }

        @rmdir($this->dir . '/assets/nested');
        @rmdir($this->dir . '/assets');
        @rmdir($this->dir);
    }

    public function test_reads_a_local_image(): void
    {
        $bytes = ImageSource::read($this->dir . '/assets/pixel.png');

        $this->assertNotNull($bytes);
        $this->assertSame('image/png', ImageSource::mimeType($bytes));
        $this->assertSame($this->dir . '/assets/pixel.png', ImageSource::path($this->dir . '/assets/pixel.png'));
    }

    public function test_reads_svg(): void
    {
        $bytes = ImageSource::read($this->dir . '/assets/logo.svg');

        $this->assertNotNull($bytes);
        $this->assertSame('image/svg+xml', ImageSource::mimeType($bytes));
    }

    public function test_file_url_is_a_local_file(): void
    {
        $this->assertNotNull(ImageSource::read('file://' . $this->dir . '/assets/pixel.png'));
    }

    public function test_a_file_that_is_not_an_image_is_never_returned(): void
    {
        $this->assertNull(ImageSource::read($this->dir . '/secret.env'));
        $this->assertNull(ImageSource::read('file://' . $this->dir . '/secret.env'));
        $this->assertNull(ImageSource::read(__FILE__));
        $this->assertFalse(ImageSource::isImage("APP_KEY=secret\n"));
        $this->assertFalse(ImageSource::isImage(''));
    }

    public function test_only_regular_files_are_opened(): void
    {
        $this->assertNull(ImageSource::path($this->dir));
        $this->assertNull(ImageSource::path($this->dir . '/missing.png'));
        $this->assertNull(ImageSource::path(''));
        $this->assertNull(ImageSource::path("pixel.png\0.env"));

        if (file_exists('/dev/zero')) {
            $this->assertNull(ImageSource::path('/dev/zero'));
            $this->assertNull(ImageSource::read('/dev/zero'));
        }
    }

    public function test_remote_wrappers_are_not_contacted(): void
    {
        // Port 1 on localhost: a connection attempt would raise a warning
        // (which fails the test) or hang.
        foreach (['ftp://127.0.0.1:1/x.png', 'http://127.0.0.1:1/x.png', 'https://127.0.0.1:1/x.png', 'data:image/png;base64,' . self::PNG] as $src) {
            $this->assertNull(ImageSource::path($src), $src);
            $this->assertNull(ImageSource::read($src), $src);
        }
    }

    public function test_unknown_or_non_file_wrappers_are_refused(): void
    {
        foreach (['php://stdin', 'php://memory', 'glob://' . $this->dir . '/*', 'nosuchwrapper://x/y.png'] as $src) {
            $this->assertNull(ImageSource::path($src), $src);
        }
    }

    public function test_size_limit(): void
    {
        ImageSource::setMaxBytes(16);

        $this->assertNull(ImageSource::path($this->dir . '/assets/pixel.png'));
        $this->assertNull(ImageSource::read($this->dir . '/assets/pixel.png'));
    }

    public function test_confined_to_a_directory(): void
    {
        ImageSource::confineTo($this->dir . '/assets');

        $this->assertNotNull(ImageSource::read($this->dir . '/assets/pixel.png'));
        $this->assertNotNull(ImageSource::read($this->dir . '/assets/nested/pixel.png'));
        $this->assertNull(ImageSource::read($this->dir . '/outside.png'));
        $this->assertNull(ImageSource::read($this->dir . '/assets/../outside.png'));
        $this->assertNull(ImageSource::read($this->dir . '/assets-not/pixel.png'));

        ImageSource::confineTo(null);

        $this->assertNotNull(ImageSource::read($this->dir . '/outside.png'));
    }

    public function test_symbolic_link_out_of_the_directory_is_refused(): void
    {
        $link = $this->dir . '/assets/link.png';

        if (! @symlink($this->dir . '/outside.png', $link)) {
            $this->markTestSkipped('Symbolic links are not available.');
        }

        try {
            ImageSource::confineTo($this->dir . '/assets');

            $this->assertNull(ImageSource::read($link));
        } finally {
            unlink($link);
        }
    }

    public function test_confining_to_a_missing_directory_is_an_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImageSource::confineTo($this->dir . '/nowhere');
    }

    public function test_decoding_budget(): void
    {
        $this->assertTrue(ImageSource::canDecode(1, 1));
        $this->assertTrue(ImageSource::canDecode(1000, 1000));
        $this->assertFalse(ImageSource::canDecode(0, 10));
        $this->assertFalse(ImageSource::canDecode(-5, 10));
        $this->assertFalse(ImageSource::canDecode(60000, 60000));
    }

    public function test_pixel_ceiling_applies_without_a_memory_limit(): void
    {
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1');

        try {
            $this->assertTrue(ImageSource::canDecode(12000, 9000));
            $this->assertFalse(ImageSource::canDecode(16000, 16000));

            ImageSource::setMaxPixels(16000 * 16000);
            $this->assertTrue(ImageSource::canDecode(16000, 16000));

            ImageSource::setMaxPixels(100);
            $this->assertSame(100, ImageSource::maxPixels());
            $this->assertFalse(ImageSource::canDecode(11, 10));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function test_pixel_ceiling_must_be_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImageSource::setMaxPixels(0);
    }
}
