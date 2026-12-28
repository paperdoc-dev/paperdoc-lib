<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\{DocumentElementInterface, OcrProcessorInterface};
use Paperdoc\Document\{Blockquote, CodeBlock, Heading, HorizontalRule, Image, ListBlock, PageBreak, Section, Table, TableOfContents, TextZone};
use Paperdoc\Ocr\OcrManager;

/**
 * A page is "scanned" when it is made of pictures only: the OCR text replaces its content.
 */
class ScannedPageDetectionTest extends TestCase
{
    /** @return array<string, array{DocumentElementInterface}> */
    public static function textBearingElements(): array
    {
        $table = new Table();
        $table->addRowFromArray(['Product', 'Price']);

        $nested = new Table();
        $inner = new Table();
        $inner->addRowFromArray(['Nested']);
        $nested->addRowFromArray([''])->getCells()[0]->addElement($inner);

        $list = new ListBlock();
        $list->addText('First item');

        $heading = new Heading();
        $heading->addText('Invoice');

        $quote = new Blockquote();
        $quote->addText('Quoted');

        $zone = new TextZone();
        $zone->addText('Positioned text');

        return [
            'table'             => [$table],
            'nested table'      => [$nested],
            'list'              => [$list],
            'heading'           => [$heading],
            'blockquote'        => [$quote],
            'code block'        => [new CodeBlock('echo 1;')],
            'text zone'         => [$zone],
            'table of contents' => [new TableOfContents()],
        ];
    }

    #[DataProvider('textBearingElements')]
    public function test_section_holding_text_is_not_a_scanned_page(DocumentElementInterface $element): void
    {
        $section = new Section('page');
        $section->addElement($element);
        // Enough pictures to bring any ratio under the threshold.
        for ($i = 0; $i < 30; $i++) {
            $section->addElement(Image::fromData('png', 'image/png'));
        }

        $this->assertFalse($this->manager()->needsOcr($section));
    }

    /** @return array<string, array{DocumentElementInterface}> */
    public static function elementsWithoutText(): array
    {
        $table = new Table();
        $table->addRowFromArray(['', ' ']);

        return [
            'blank table'     => [$table],
            'empty list'      => [new ListBlock()],
            'empty text zone' => [new TextZone()],
            'rule'            => [new HorizontalRule()],
            'page break'      => [new PageBreak()],
        ];
    }

    #[DataProvider('elementsWithoutText')]
    public function test_blank_elements_do_not_hide_a_scanned_page(DocumentElementInterface $element): void
    {
        $section = new Section('page');
        $section->addElement(Image::fromData('png', 'image/png'));
        $section->addElement($element);

        $this->assertTrue($this->manager()->needsOcr($section));
    }

    /** @return array<string, array{list<string>}> */
    public static function bodyTexts(): array
    {
        return [
            'one paragraph'            => [['The committee approved the 2024 budget of 1,250,000 EUR on 12 March.']],
            'several short paragraphs' => [['Figure 1: the site before work', 'Figure 2: the site after work', 'Photographs: J. Martin']],
            'Chinese'                  => [['委员会于三月十二日批准了二零二四年度预算，总额为一百二十五万欧元，并通过了年度报告。']],
        ];
    }

    /** @param list<string> $paragraphs */
    #[DataProvider('bodyTexts')]
    public function test_body_text_among_many_pictures_is_not_a_scanned_page(array $paragraphs): void
    {
        $this->assertFalse($this->manager()->needsOcr(self::photoReport($paragraphs)));
    }

    public function test_page_number_and_header_do_not_hide_a_scanned_page(): void
    {
        $this->assertTrue($this->manager()->needsOcr(self::photoReport(['Annual report 2024', 'Page 3 / 12'])));
    }

    /** @param list<string> $paragraphs */
    private static function photoReport(array $paragraphs): Section
    {
        $section = new Section('page');
        foreach ($paragraphs as $paragraph) {
            $section->addText($paragraph);
        }
        for ($i = 0; $i < 40; $i++) {
            $section->addElement(Image::fromData('png', 'image/png'));
        }

        return $section;
    }

    private function manager(): OcrManager
    {
        return new OcrManager($this->createStub(OcrProcessorInterface::class));
    }
}
