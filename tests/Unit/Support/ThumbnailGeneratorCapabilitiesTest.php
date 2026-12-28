<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * What ThumbnailGenerator does on a host that lacks the programs, the PHP
 * functions or the extensions it can use.
 */
class ThumbnailGeneratorCapabilitiesTest extends TestCase
{
    use StubsThumbnailConverters;

    private const WITHOUT_PROCESSES = ['disable_functions' => 'exec,shell_exec,proc_open,popen,passthru,system'];

    public function test_converters_are_looked_up_in_path(): void
    {
        $this->assertFalse(ThumbnailGenerator::capabilities()['ghostscript']);
        $this->assertFalse(ThumbnailGenerator::capabilities()['libreoffice']);

        $this->installCommand('gs');
        $this->installCommand('soffice');

        $this->assertTrue(ThumbnailGenerator::capabilities()['ghostscript']);
        $this->assertTrue(ThumbnailGenerator::capabilities()['libreoffice']);
        $this->assertSame([], [...$this->calls('gs'), ...$this->calls('soffice')], 'Looking for a program does not run it.');
    }

    public function test_a_file_that_is_not_executable_is_not_a_converter(): void
    {
        $this->installCommand('gs');
        chmod($this->dir . '/bin/gs', 0600);
        mkdir($this->dir . '/bin/soffice');

        $this->assertFalse(ThumbnailGenerator::capabilities()['ghostscript']);
        $this->assertFalse(ThumbnailGenerator::capabilities()['libreoffice']);
    }

    /** PHP-FPM starts its workers without PATH (clear_env). */
    public function test_the_usual_directories_are_searched_without_path(): void
    {
        $installed = array_filter(
            ['/usr/local/bin/gs', '/usr/bin/gs', '/bin/gs'],
            static fn (string $file): bool => is_executable($file),
        );

        if ($installed === []) {
            $this->markTestSkipped('Ghostscript is not installed.');
        }

        putenv('PATH');

        $this->assertTrue(ThumbnailGenerator::capabilities()['ghostscript']);
    }

    public function test_no_converter_is_reported_when_processes_cannot_be_started(): void
    {
        $this->useSystemConverters();

        $this->assertSame(
            '[false,false]',
            $this->runPhp(
                '$c = ThumbnailGenerator::capabilities(); echo json_encode([$c["ghostscript"], $c["libreoffice"]]);',
                self::WITHOUT_PROCESSES,
            ),
        );
    }

    #[RequiresPhpExtension('gd')]
    public function test_a_csv_is_previewed_when_processes_cannot_be_started(): void
    {
        $this->useSystemConverters();
        file_put_contents($this->dir . '/data.csv', "a,b\n1,2\n");

        $this->assertSame('"image\/png"', $this->runPhp(
            'echo json_encode(ThumbnailGenerator::fromFile($dir . "/data.csv")["mimeType"] ?? null);',
            self::WITHOUT_PROCESSES,
        ));
    }

    /** @return array<string, array{string}> */
    public static function imageEntryPoints(): array
    {
        return [
            'fromFile()' => ['ThumbnailGenerator::fromFile($dir . "/pixel.png")'],
            'resize()' => ['ThumbnailGenerator::resize(file_get_contents($dir . "/pixel.png"))'],
            'Image::getThumbnail()' => ['\Paperdoc\Document\Image::fromData(file_get_contents($dir . "/pixel.png"), "image/png")->getThumbnail()'],
        ];
    }

    #[DataProvider('imageEntryPoints')]
    public function test_there_is_no_image_thumbnail_without_gd(string $call): void
    {
        file_put_contents($this->dir . '/pixel.png', $this->pngHeader(1, 1));

        $this->assertSame('null', $this->runPhp("echo json_encode({$call});", ['disable_functions' => 'imagecreatefromstring']));
    }
}
