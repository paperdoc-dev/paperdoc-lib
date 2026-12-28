<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Image, PageBreak, Section};
use Paperdoc\Document\Style\{PageSetup, TextStyle};
use Paperdoc\Enum\PageSize;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Pictures painted under every page of a section.
 */
#[RequiresPhpExtension('gd')]
class PdfRendererPageBackgroundTest extends TestCase
{
    use ReadsPdfLayout;

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'paperdoc_background_');
        $picture    = imagecreatetruecolor(40, 60);
        $this->assertNotFalse($picture);
        imagepng($picture, $this->file);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * The background is painted on every page: the file is only read for
     * the first one. Here it is gone by the time the others are laid out.
     */
    public function test_a_background_file_is_read_once(): void
    {
        $section = Section::make()->setPageSetup(
            PageSetup::fromSize(PageSize::A5)->setBackgroundImage(Image::make($this->file)),
        );

        foreach (['First', 'Second', 'Third', 'Fourth'] as $i => $text) {
            if ($i > 0) {
                $section->addElement(new PageBreak());
            }

            $section->addText($text);
        }

        $document = $this->createStub(DocumentInterface::class);
        $document->method('getSections')->willReturn([$section]);
        // Asked for when the first text is written.
        $document->method('getDefaultTextStyle')->willReturnCallback(function (): TextStyle {
            if (is_file($this->file)) {
                unlink($this->file);
            }

            return TextStyle::make();
        });

        $pages = $this->pdfPages((new PdfRenderer())->render($document));

        $this->assertFileDoesNotExist($this->file);
        $this->assertCount(4, $pages);

        foreach ($pages as $page) {
            $this->assertCount(1, $page['images']);
        }
    }
}
