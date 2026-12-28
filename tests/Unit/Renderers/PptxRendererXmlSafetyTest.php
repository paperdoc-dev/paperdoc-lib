<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Section, Table};
use Paperdoc\Renderers\PptxRenderer;
use Paperdoc\Tests\Support\{BuildsPptxPackages, InspectsPptxPackages};

/**
 * Whatever a text contains, the parts stay well-formed and the text is
 * not lost.
 */
class PptxRendererXmlSafetyTest extends TestCase
{
    use BuildsPptxPackages;
    use InspectsPptxPackages;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'control characters' => ["be\x01fore\x1F after\x00", 'before after'];
        yield 'latin-1 bytes' => ["Caf\xE9: 3 EUR", "Caf\u{FFFD}: 3 EUR"];
        yield 'noncharacters' => ["a\u{FFFE}b\u{FFFF}c", 'abc'];
        yield 'markup' => ['<a:t> & "quotes"', '<a:t> & "quotes"'];
    }

    #[DataProvider('texts')]
    public function test_text_survives_in_every_part(string $text, string $expected): void
    {
        $table = new Table();
        $table->addRowFromArray([$text]);
        $section = Section::make('one');
        $section->addText($text);
        $section->addElement($table);
        $section->addElement(Image::make(dirname(__DIR__, 2) . '/Fixtures/Images/dot.gif', alt: $text));
        $document = Document::make('pptx', $text)->addSection($section);
        $document->setMetadata('author', $text);

        $parts = $this->pptxParts($document);

        foreach ($parts as $name => $content) {
            if (! str_starts_with($name, 'ppt/media/')) {
                $this->assertTrue((new \DOMDocument())->loadXML($content), $name);
            }
        }

        $slide = $this->partXPath($parts['ppt/slides/slide1.xml']);
        $this->assertSame([$expected, $expected], $this->values($slide, '//a:t'));
        $this->assertSame([$expected], $this->values($slide, '//p:pic//p:cNvPr/@descr'));

        $core = $this->partXPath($parts['docProps/core.xml']);
        $this->assertSame([$expected, $expected], $this->values($core, '/*/*'));
    }

    public function test_a_vertical_tab_or_form_feed_does_not_glue_words(): void
    {
        $section = Section::make('one');
        $section->addText("Annual\x0BReport");
        $section->addText("page 1\x0Cpage 2");
        $path = $this->pptxPath();
        (new PptxRenderer())->save(Document::make('pptx', 'Deck')->addSection($section), $path);

        $this->assertSame(
            ["Annual\nReport", "page 1\npage 2"],
            $this->sectionContents($this->parsePptx($path))['slide-1'] ?? [],
        );
    }
}
