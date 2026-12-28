<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Table, TableCell, TableRow};
use Paperdoc\Document\Style\PageSetup;
use Paperdoc\Enum\PageSize;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\ImageSource;
use Paperdoc\Tests\Support\ReadsPdfLayout;

/**
 * Where the PDF renderer takes its pictures from: which sources it opens,
 * and what it leaves behind.
 */
#[RequiresPhpExtension('gd')]
class PdfRendererImagesTest extends TestCase
{
    use ReadsPdfLayout;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_pdf_images_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        ImageSource::confineTo(null);
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @param int<0, 255> $red
     */
    private function png(int $width, int $height, int $red = 200): string
    {
        $im = imagecreatetruecolor($width, $height);
        $this->assertNotFalse($im);
        imagefilledrectangle($im, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($im, $red, 30, 30));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /**
     * Runs a script in a PHP process of its own, whose temporary directory
     * is the one of the test: sys_get_temp_dir() cannot be redirected from
     * within a process.
     *
     * @return array{int, string} exit code and output
     */
    private function runPhp(string $body): array
    {
        $script = $this->dir . '/script.php';
        file_put_contents($script, sprintf(
            "<?php\nrequire %s;\nuse Paperdoc\\Document\\{Document, Image, Table, TableCell, TableRow};\n"
            . "use Paperdoc\\Document\\Style\\PageSetup;\nuse Paperdoc\\Renderers\\PdfRenderer;\n%s",
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            $body,
        ));

        exec(sprintf(
            '%s -d memory_limit=64M -d display_errors=1 -d sys_temp_dir=%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->dir),
            escapeshellarg($script),
        ), $output, $code);
        unlink($script);

        return [$code, implode("\n", $output)];
    }

    /* ---------------------------------------------------------------
     | Temporary files
     |--------------------------------------------------------------- */

    public function test_no_temporary_file_survives_a_render(): void
    {
        file_put_contents($this->dir . '/picture.src', $this->png(8, 8));

        [$code, $output] = $this->runPhp(<<<'PHP'
            $image = Image::fromData(file_get_contents(__DIR__ . '/picture.src'), 'image/png', 20, 20);
            $document = Document::make('pdf');
            $section = $document->openSection()->setPageSetup(PageSetup::make()->setBackgroundImage($image));
            $section->addElement($image);
            $section->addElement((new Table())->addRow((new TableRow())->addCell((new TableCell())->addElement($image))));
            $section->addPageBreak();
            $section->addText('Second page.');
            (new PdfRenderer())->render($document);
            (new PdfRenderer())->save($document, __DIR__ . '/out.pdf');
            PHP);

        $this->assertSame([0, ''], [$code, $output]);
        $this->assertSame(
            ['out.pdf', 'picture.src'],
            array_values(array_diff((array) scandir($this->dir), ['.', '..'])),
        );
    }

    public function test_no_temporary_file_survives_a_failed_render(): void
    {
        file_put_contents($this->dir . '/picture.src', $this->png(8, 8));

        [$code, $output] = $this->runPhp(<<<'PHP'
            use Paperdoc\Document\Section;
            use Paperdoc\Document\Style\TextStyle;

            // Fails on the paragraph, once the picture before it is drawn.
            $document = new class implements \Paperdoc\Contracts\DocumentInterface {
                public function getTitle(): string { return ''; }
                public function setTitle(string $title): static { return $this; }
                public function getFormat(): string { return 'pdf'; }
                public function getSections(): array
                {
                    $section = Section::make('s');
                    $section->addElement(Image::fromData((string) file_get_contents(__DIR__ . '/picture.src'), 'image/png', 20, 20));
                    $section->addText('text');

                    return [$section];
                }
                public function addSection(?Section $section = null): static { return $this; }
                public function openSection(?Section $section = null): Section { return Section::make('s'); }
                public function removeSection(int $index): static { return $this; }
                public function getMetadata(): array { return []; }
                public function setMetadata(string $key, mixed $value): static { return $this; }
                public function getDefaultTextStyle(): TextStyle
                {
                    throw new \DomainException('no style');
                }
                public function setDefaultTextStyle(TextStyle $style): static { return $this; }
                public function getFirstImage(): ?Image { return null; }
                public function getThumbnail(int $maxWidth = 300, int $maxHeight = 300, int $quality = 85): ?array { return null; }
                public function getThumbnailDataUri(int $maxWidth = 300, int $maxHeight = 300, int $quality = 85): ?string { return null; }
                public function getThumbnailBase64(int $maxWidth = 300, int $maxHeight = 300, int $quality = 85): ?string { return null; }
            };

            try {
                (new PdfRenderer())->render($document);
            } catch (\DomainException $e) {
                echo $e->getMessage();
            }
            PHP);

        $this->assertSame([0, 'no style'], [$code, $output]);
        $this->assertSame(
            ['picture.src'],
            array_values(array_diff((array) scandir($this->dir), ['.', '..'])),
        );
    }

    /* ---------------------------------------------------------------
     | In-memory pictures
     |--------------------------------------------------------------- */

    public function test_the_same_bytes_are_embedded_once(): void
    {
        $document = Document::make('pdf');
        $section = $document->openSection()->setPageSetup(
            PageSetup::fromSize(PageSize::A4)->setBackgroundImage(Image::fromData($this->png(20, 30), 'image/png')),
        );
        $section->addElement(Image::fromData($this->png(8, 8, 10), 'image/png', 40, 40));
        $section->addPageBreak();
        $section->addElement(Image::fromData($this->png(8, 8, 10), 'image/png', 40, 40));
        $section->addPageBreak();
        $section->addText('Third page.');

        $pdf = (new PdfRenderer())->render($document);

        $this->assertSame(2, substr_count($pdf, '/Subtype /Image'), 'one background, one picture');
        $this->assertSame([2, 2, 1], array_map(
            static fn (array $page): int => count($page['images']),
            $this->pdfPages($pdf),
        ), 'the background is painted on every page');
    }

    public function test_the_bytes_of_an_image_win_over_a_file_that_has_its_name(): void
    {
        $previous = (string) getcwd();
        file_put_contents($this->dir . '/embedded.png', $this->png(40, 10));
        chdir($this->dir);

        try {
            $document = Document::make('pdf');
            $document->openSection()->addElement(Image::fromData($this->png(10, 40), 'image/png', 10, 40));
            $pdf = (new PdfRenderer())->render($document);
        } finally {
            chdir($previous);
        }

        $this->assertStringContainsString('/Width 10 /Height 40', $pdf);
        $this->assertStringNotContainsString('/Width 40 /Height 10', $pdf);
    }

    /* ---------------------------------------------------------------
     | Sources chosen by the author of a converted document
     |--------------------------------------------------------------- */

    public function test_a_remote_source_is_never_contacted(): void
    {
        // file_exists() on it would open the connection — and, refused,
        // raise the warning this suite turns into a failure.
        $document = Document::make('pdf');
        $section = $document->openSection();
        $section->addElement(Image::make('ftp://127.0.0.1:1/probe.png', 20, 20));
        $section->addElement((new Table())->addRow((new TableRow())->addCell(
            (new TableCell())->addElement(Image::make('ftp://127.0.0.1:1/cell.png', 20, 20, 'in a cell')),
        )));

        $pdf = (new PdfRenderer())->render($document);

        $this->assertStringNotContainsString('/Subtype /Image', $pdf);
        $this->assertSame(['in a cell'], $this->pdfLines($this->pdfPages($pdf)[0]));
    }

    public function test_a_device_file_is_not_read(): void
    {
        if (! file_exists('/dev/zero')) {
            $this->markTestSkipped('No /dev/zero on this system.');
        }

        // In a process of its own: the old behaviour is a fatal error.
        [$code, $output] = $this->runPhp(<<<'PHP'
            $document = Document::make('pdf');
            $section = $document->openSection()->setPageSetup(PageSetup::make()->setBackgroundImage(Image::make('/dev/zero')));
            $section->addElement(Image::make('/dev/zero'));
            $section->addText('still here');
            echo strlen((new PdfRenderer())->render($document)) > 500 ? 'rendered' : 'empty';
            PHP);

        $this->assertSame([0, 'rendered'], [$code, $output]);
    }

    public function test_the_directory_images_are_confined_to_is_respected(): void
    {
        mkdir($this->dir . '_other');
        $outside = $this->dir . '_other/outside.png';
        $inside = $this->dir . '/inside.png';
        file_put_contents($outside, $this->png(8, 8));
        file_put_contents($inside, $this->png(12, 12));

        try {
            ImageSource::confineTo($this->dir);
            $document = Document::make('pdf');
            $section = $document->openSection();
            $section->addElement(Image::make($outside, 20, 20));
            $section->addElement(Image::make($inside, 20, 20));
            $pdf = (new PdfRenderer())->render($document);
        } finally {
            unlink($outside);
            rmdir($this->dir . '_other');
        }

        $this->assertSame(1, substr_count($pdf, '/Subtype /Image'));
        $this->assertStringContainsString('/Width 12 /Height 12', $pdf);
    }
}
