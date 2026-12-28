<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\PptxParser;
use Paperdoc\Tests\Support\BuildsPptxPackages;

/**
 * What a package without a presentation part, or without a slide, means.
 */
class PptxParserMissingPresentationTest extends TestCase
{
    use BuildsPptxPackages;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->pptxPath();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /**
     * An empty document would pass for the content of the file.
     */
    public function test_an_archive_that_is_not_a_presentation_is_reported(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<x/>');
        $zip->close();

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Fichier ppt/presentation.xml introuvable dans le PPTX');

        (new PptxParser())->parse($this->path);
    }

    public function test_slides_are_read_without_their_presentation_part(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE);
        $zip->addFromString('ppt/slides/slide1.xml', $this->pptxSlide($this->pptxShape($this->pptxParagraph('One'))));
        $zip->close();

        $this->assertSame(['slide-1' => ['One']], $this->sectionContents((new PptxParser())->parse($this->path)));
    }

    public function test_a_presentation_that_lists_no_slide_is_empty(): void
    {
        $this->writePptx($this->path, []);

        $this->assertSame([], $this->sectionContents((new PptxParser())->parse($this->path)));
    }
}
