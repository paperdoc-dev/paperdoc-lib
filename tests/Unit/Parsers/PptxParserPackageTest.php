<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\PptxParser;
use Paperdoc\Support\Archive;
use Paperdoc\Tests\Support\BuildsPptxPackages;

/**
 * How the parts of a .pptx package are found and loaded.
 */
class PptxParserPackageTest extends TestCase
{
    use BuildsPptxPackages;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->pptxPath();
    }

    protected function tearDown(): void
    {
        Archive::setMaxEntryBytes(Archive::DEFAULT_MAX_ENTRY_BYTES);
        @unlink($this->path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function targets(): iterable
    {
        yield 'relative' => ['slides/'];
        yield 'relative, through the parent' => ['../ppt/slides/'];
        yield 'from the root of the package' => ['/ppt/slides/'];
    }

    #[DataProvider('targets')]
    public function test_slides_are_found_whatever_the_form_of_their_target(string $prefix): void
    {
        $this->writePptx($this->path, [
            $this->pptxShape($this->pptxParagraph('One')),
            $this->pptxShape($this->pptxParagraph('Two')),
        ], [], $prefix);

        $this->assertSame(
            ['slide-1' => ['One'], 'slide-2' => ['Two']],
            $this->sectionContents((new PptxParser())->parse($this->path)),
        );
    }

    public function test_slides_are_discovered_when_no_relationship_leads_to_them(): void
    {
        $this->writePptx($this->path, [$this->pptxShape($this->pptxParagraph('One'))], [], 'elsewhere/');

        $this->assertSame(['slide-1' => ['One']], $this->sectionContents((new PptxParser())->parse($this->path)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableXml(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated' => ['<?xml version="1.0"?><p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld>'];
        yield 'with a document type' => ['<?xml version="1.0"?><!DOCTYPE r [<!ENTITY a "aaaa">]><r>&a;</r>'];
    }

    #[DataProvider('unreadableXml')]
    public function test_an_unreadable_slide_is_reported(string $xml): void
    {
        $this->writePptx(
            $this->path,
            [$this->pptxShape($this->pptxParagraph('One')), ''],
            ['ppt/slides/slide2.xml' => $xml],
        );

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('ppt/slides/slide2.xml');

        (new PptxParser())->parse($this->path);
    }

    #[DataProvider('unreadableXml')]
    public function test_an_unreadable_presentation_part_is_reported(string $xml): void
    {
        $this->writePptx(
            $this->path,
            [$this->pptxShape($this->pptxParagraph('One'))],
            ['ppt/presentation.xml' => $xml],
        );

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('ppt/presentation.xml');

        (new PptxParser())->parse($this->path);
    }

    #[DataProvider('unreadableXml')]
    public function test_an_unreadable_optional_part_does_not_cost_the_slides(string $xml): void
    {
        $this->writePptx($this->path, [$this->pptxShape($this->pptxParagraph('One'))], [
            'docProps/core.xml' => $xml,
            'ppt/_rels/presentation.xml.rels' => $xml,
            'ppt/slides/_rels/slide1.xml.rels' => $xml,
        ]);

        $this->assertSame(['slide-1' => ['One']], $this->sectionContents((new PptxParser())->parse($this->path)));
    }

    public function test_a_part_larger_than_the_ceiling_is_refused(): void
    {
        $this->writePptx($this->path, [$this->pptxShape($this->pptxParagraph(str_repeat('a', 5000)))]);
        Archive::setMaxEntryBytes(4096);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('ppt/slides/slide1.xml');

        (new PptxParser())->parse($this->path);
    }
}
