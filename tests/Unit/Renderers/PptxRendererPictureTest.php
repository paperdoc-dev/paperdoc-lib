<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, Document, Image, Section};
use Paperdoc\Renderers\PptxRenderer;
use Paperdoc\Tests\Support\{BuildsPptxPackages, InspectsPptxPackages};

/**
 * Images are embedded in the package and shown on their slide.
 */
class PptxRendererPictureTest extends TestCase
{
    use BuildsPptxPackages;
    use InspectsPptxPackages;

    private const EMU_PER_PIXEL = 9525;

    /** GIF header of a 40 × 20 image; PowerPoint reads the size there too. */
    private const GIF = "GIF89a\x28\x00\x14\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff,\x00\x00\x00\x00\x28\x00\x14\x00\x00\x02\x02D\x01\x00;";

    public function test_an_image_comes_back_from_the_file(): void
    {
        $section = Section::make('one');
        $section->addText('Text');
        $section->addElement(Image::fromData(self::GIF, 'image/gif'));
        $path = $this->pptxPath();
        (new PptxRenderer())->save(Document::make('pptx', 'Deck')->addSection($section), $path);

        $elements = $this->parsePptx($path)->getSections()[0]->getElements();

        $this->assertCount(2, $elements);
        $this->assertInstanceOf(Image::class, $elements[1]);
        $this->assertSame(self::GIF, $elements[1]->getData());
        $this->assertSame('image/gif', $elements[1]->getMimeType());
    }

    public function test_the_media_type_of_every_picture_is_declared(): void
    {
        $gd = $this->bitmaps();
        $section = Section::make('one');
        foreach ($gd as $data) {
            $section->addElement(Image::fromData($data, 'application/octet-stream'));
        }

        $parts = $this->pptxParts(Document::make('pptx', 'Deck')->addSection($section));
        $media = array_values(array_filter(array_keys($parts), static fn (string $n): bool => str_starts_with($n, 'ppt/media/')));

        $this->assertCount(count($gd), $media);
        foreach ($media as $name) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $this->assertStringContainsString("<Default Extension=\"{$extension}\" ContentType=\"image/", $parts['[Content_Types].xml']);
            $this->assertStringContainsString('Target="../media/' . basename($name) . '"', $parts['ppt/slides/_rels/slide1.xml.rels']);
        }
    }

    public function test_an_image_shown_several_times_is_stored_once(): void
    {
        $document = Document::make('pptx', 'Deck');
        foreach (['one', 'two'] as $name) {
            $section = Section::make($name);
            $section->addElement(Image::fromData(self::GIF, 'image/gif'));
            $section->addElement(Image::fromData(self::GIF, 'image/gif'));
            $document->addSection($section);
        }

        $parts = $this->pptxParts($document);

        $this->assertCount(1, array_filter(array_keys($parts), static fn (string $n): bool => str_starts_with($n, 'ppt/media/')));
        foreach (['1', '2'] as $slide) {
            $xpath = $this->partXPath($parts["ppt/slides/slide{$slide}.xml"]);
            $this->assertSame(['rId2', 'rId3'], $this->values($xpath, '//a:blip/@r:embed'));
        }
    }

    public function test_the_size_asked_for_is_used_and_the_missing_side_follows(): void
    {
        $section = Section::make('one');
        $section->addElement(Image::fromData(self::GIF, 'image/gif'));
        $section->addElement(Image::fromData(self::GIF, 'image/gif', 80, 30));
        $section->addElement(Image::fromData(self::GIF, 'image/gif', 80));

        $xpath = $this->slideXPath($section);

        $this->assertSame(
            array_map(static fn (int $px): string => (string) ($px * self::EMU_PER_PIXEL), [40, 80, 80]),
            $this->values($xpath, '//a:ext/@cx'),
        );
        $this->assertSame(
            array_map(static fn (int $px): string => (string) ($px * self::EMU_PER_PIXEL), [20, 30, 40]),
            $this->values($xpath, '//a:ext/@cy'),
        );
    }

    public function test_a_large_picture_is_fitted_next_to_the_text_with_its_proportions(): void
    {
        $section = Section::make('one');
        $section->addText('Above');
        $section->addElement(Image::fromData(self::GIF, 'image/gif', 4000, 2000));
        $section->addText('Below');

        $xpath = $this->slideXPath($section);

        $bottom = 0;
        foreach ($this->boxes($xpath) as [$y, $height]) {
            $this->assertGreaterThanOrEqual($bottom, $y);
            $bottom = $y + $height;
        }
        $this->assertLessThanOrEqual(6858000, $bottom);
        $this->assertEqualsWithDelta(
            2.0,
            $xpath->evaluate('number(//p:pic//a:ext/@cx) div number(//p:pic//a:ext/@cy)'),
            0.001,
        );
        $this->assertSame(0.0, $xpath->evaluate('count(//a:normAutofit)'), 'the picture gives way, not the text');
    }

    /**
     * A source that is not an image, or not one PowerPoint shows, leaves
     * the rest of the slide as it is.
     */
    public function test_what_cannot_be_shown_is_left_out(): void
    {
        $secret = (string) tempnam(sys_get_temp_dir(), 'paperdoc_env_');
        file_put_contents($secret, 'APP_KEY=secret');
        $section = Section::make('one');
        $section->addText('Text');
        $section->addElement(Image::make($secret));
        $section->addElement(Image::make('/does/not/exist.png'));
        $section->addElement(Image::make('https://example.invalid/a.png'));
        $section->addElement(Image::fromData('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml'));
        $section->addElement(Image::fromData('not an image', 'image/png'));

        try {
            $parts = $this->pptxParts(Document::make('pptx', 'Deck')->addSection($section));
        } finally {
            unlink($secret);
        }

        $this->assertSame([], array_filter(array_keys($parts), static fn (string $n): bool => str_starts_with($n, 'ppt/media/')));
        $this->assertStringNotContainsString('<p:pic>', $parts['ppt/slides/slide1.xml']);
        $this->assertStringContainsString('Text', $parts['ppt/slides/slide1.xml']);
    }

    public function test_an_image_inside_a_quotation_is_shown_too(): void
    {
        $quote = new Blockquote();
        $quote->addElement(Image::fromData(self::GIF, 'image/gif'));
        $section = Section::make('one');
        $section->addElement($quote);

        $this->assertSame(1.0, $this->slideXPath($section)->evaluate('count(//p:pic)'));
    }

    /**
     * @return list<string>
     */
    private function bitmaps(): array
    {
        if (! extension_loaded('gd')) {
            return [self::GIF];
        }

        $image = imagecreatetruecolor(4, 4);
        $bitmaps = [self::GIF];

        foreach (['imagepng', 'imagejpeg', 'imagebmp'] as $encode) {
            ob_start();
            $encode($image);
            $bitmaps[] = (string) ob_get_clean();
        }

        return $bitmaps;
    }
}
