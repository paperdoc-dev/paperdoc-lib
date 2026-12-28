<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Document, Heading, Paragraph, Section};
use Paperdoc\Renderers\PptxRenderer;
use Paperdoc\Tests\Support\BuildsPptxPackages;

/**
 * Slide titles come back as headings.
 */
class PptxParserHeadingTest extends TestCase
{
    use BuildsPptxPackages;

    /**
     * @return list<array{string, int|null}> text and heading level of the paragraphs
     */
    private function levels(DocumentInterface $document): array
    {
        $levels = [];

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $levels[] = [$element->getPlainText(), $element->getStyle()?->getHeadingLevel()];
                }
            }
        }

        return $levels;
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function placeholders(): iterable
    {
        yield 'title' => ['title', 1];
        yield 'centred title' => ['ctrTitle', 1];
        yield 'subtitle' => ['subTitle', 2];
        yield 'body' => ['body', null];
        yield 'text box' => ['', null];
    }

    #[DataProvider('placeholders')]
    public function test_the_placeholder_a_shape_fills_gives_its_level(string $type, ?int $level): void
    {
        $path = $this->pptxPath();
        $this->writePptx($path, [$this->pptxShape($this->pptxParagraph('Text'), $type)]);

        $this->assertSame([['Text', $level]], $this->levels($this->parsePptx($path)));
    }

    /**
     * Default run properties on a paragraph already gave a level; what
     * they gave stays the same, and wins over the placeholder.
     */
    public function test_a_level_read_from_the_paragraph_wins_over_the_placeholder(): void
    {
        $paragraph = static fn (int $size): string => '<a:p><a:pPr lvl="0"><a:defRPr sz="' . $size . '"/></a:pPr><a:r><a:t>S' . $size . '</a:t></a:r></a:p>';
        $path = $this->pptxPath();
        $this->writePptx($path, [
            $this->pptxShape($paragraph(2600) . $paragraph(2200) . $paragraph(1800))
            . $this->pptxShape($paragraph(2000), 'title'),
        ]);

        $this->assertSame(
            [['S2600', 1], ['S2200', 2], ['S1800', null], ['S2000', 2]],
            $this->levels($this->parsePptx($path)),
        );
    }

    public function test_the_headings_the_renderer_writes_keep_their_level(): void
    {
        $section = Section::make('one');
        $expected = [];

        for ($level = 1; $level <= 6; $level++) {
            $section->addHeading("Heading {$level}", $level);
            $expected[] = ["Heading {$level}", $level];
        }

        $section->addElement(Heading::make('Typed heading', 3));
        $section->addText('Body text');
        $expected[] = ['Typed heading', 3];
        $expected[] = ['Body text', null];

        $path = $this->pptxPath();
        (new PptxRenderer())->save(Document::make('pptx', 'Deck')->addSection($section), $path);

        $this->assertSame($expected, $this->levels($this->parsePptx($path)));
    }

    /**
     * The level a file claims is only trusted within the range headings have.
     */
    public function test_an_out_of_range_level_is_ignored(): void
    {
        $path = $this->pptxPath();
        $this->writePptx($path, [$this->pptxShape(
            '<a:p><a:pPr><a:extLst><a:ext uri="{6A1E5D0C-3F0B-4C52-9B7E-52D1A7C0E9F4}">'
            . '<pd:heading xmlns:pd="https://paperdoc.dev/ns/pptx" level="70000"/></a:ext></a:extLst></a:pPr>'
            . $this->pptxRun('Text') . '</a:p>',
        )]);

        $this->assertSame([['Text', null]], $this->levels($this->parsePptx($path)));
    }
}
