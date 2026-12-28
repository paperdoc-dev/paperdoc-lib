<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Section, Table};
use Paperdoc\Document\Style\PageSetup;
use Paperdoc\Enum\PageSize;
use Paperdoc\Renderers\DocxRenderer;

/**
 * A page size asked for explicitly reaches the section properties; a
 * document that asks for none keeps the US Letter page with 1" margins.
 */
class DocxRendererPageSetupTest extends TestCase
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const LETTER_SECTPR = '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/>'
        . '<w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="720" w:footer="720" w:gutter="0"/>'
        . '</w:sectPr>';

    private DocxRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new DocxRenderer();
    }

    private function documentXml(Section ...$sections): string
    {
        $doc = Document::make('docx', 'Pages');
        foreach ($sections as $section) {
            $doc->addSection($section);
        }

        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_page_');

        try {
            file_put_contents($tmp, $this->renderer->render($doc));

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            return $xml;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @return array{w: int, h: int, orient: string, top: int, right: int, bottom: int, left: int, header: int, footer: int}
     */
    private function page(string $xml): array
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $pgSz = $dom->getElementsByTagNameNS(self::NS_W, 'pgSz');
        $pgMar = $dom->getElementsByTagNameNS(self::NS_W, 'pgMar');
        $this->assertCount(1, $pgSz);
        $this->assertCount(1, $pgMar);

        $size = $pgSz->item(0);
        $margins = $pgMar->item(0);
        $this->assertInstanceOf(\DOMElement::class, $size);
        $this->assertInstanceOf(\DOMElement::class, $margins);

        $page = ['orient' => $size->getAttributeNS(self::NS_W, 'orient')];
        foreach (['w', 'h'] as $name) {
            $page[$name] = (int) $size->getAttributeNS(self::NS_W, $name);
        }
        foreach (['top', 'right', 'bottom', 'left', 'header', 'footer'] as $name) {
            $page[$name] = (int) $margins->getAttributeNS(self::NS_W, $name);
        }

        return $page;
    }

    private function section(?PageSetup $setup = null, string $text = 'content'): Section
    {
        $section = Section::make('s');
        if ($setup !== null) {
            $section->setPageSetup($setup);
        }
        $section->addParagraph($text);

        return $section;
    }

    public function test_document_without_page_setup_stays_us_letter_with_one_inch_margins(): void
    {
        $this->assertStringContainsString(self::LETTER_SECTPR, $this->documentXml($this->section()));
    }

    public function test_a4_portrait_reaches_the_section_properties(): void
    {
        $page = $this->page($this->documentXml($this->section(PageSetup::fromSize(PageSize::A4))));

        $this->assertSame([11906, 16838, ''], [$page['w'], $page['h'], $page['orient']]);
        $this->assertSame([1440, 1440, 1440, 1440], [$page['top'], $page['right'], $page['bottom'], $page['left']]);
    }

    public function test_landscape_swaps_the_dimensions_and_sets_the_orientation(): void
    {
        $page = $this->page($this->documentXml(
            $this->section(PageSetup::fromSize(PageSize::A4, PageSetup::ORIENTATION_LANDSCAPE))
        ));

        $this->assertSame([16838, 11906, 'landscape'], [$page['w'], $page['h'], $page['orient']]);

        $turned = $this->page($this->documentXml($this->section(PageSetup::make()->landscape())));

        $this->assertSame([16838, 11906, 'landscape'], [$turned['w'], $turned['h'], $turned['orient']]);
    }

    public function test_custom_dimensions_are_converted_to_twips(): void
    {
        $page = $this->page($this->documentXml($this->section(PageSetup::custom(500, 500)->setPadding(20))));

        $this->assertSame([10000, 10000, ''], [$page['w'], $page['h'], $page['orient']]);
    }

    public function test_section_page_size_shortcut_is_honoured(): void
    {
        $section = Section::make('s')->setPageSize(PageSize::LEGAL);
        $section->addParagraph('legal');

        $page = $this->page($this->documentXml($section));

        $this->assertSame([12240, 20160], [$page['w'], $page['h']]);
    }

    public function test_page_setup_created_only_for_columns_does_not_change_the_page(): void
    {
        // setColumnCount() creates a default PageSetup behind the scenes:
        // nobody asked for its A4 dimensions.
        $section = Section::make('s')->setColumnCount(2);
        $section->addParagraph('two columns');

        $xml = $this->documentXml($section);

        $this->assertStringContainsString('<w:pgSz w:w="12240" w:h="15840"/>', $xml);
        $this->assertStringContainsString('<w:cols w:num="2"', $xml);
    }

    public function test_page_padding_does_not_become_the_margins_of_the_whole_document(): void
    {
        // A full-bleed cover (padding 0) followed by the body.
        $page = $this->page($this->documentXml(
            $this->section(PageSetup::fromSize(PageSize::A4)->setPadding(0), 'cover'),
            $this->section(PageSetup::fromSize(PageSize::A4)->setPadding(50), 'body'),
        ));

        $this->assertSame([11906, 16838], [$page['w'], $page['h']]);
        $this->assertSame([1440, 1440, 1440, 1440], [$page['top'], $page['right'], $page['bottom'], $page['left']]);
    }

    public function test_first_section_asking_for_a_size_decides_for_the_document(): void
    {
        $page = $this->page($this->documentXml(
            $this->section(null, 'no setup'),
            $this->section(PageSetup::make()->setColumnCount(2), 'default setup'),
            $this->section(PageSetup::fromSize(PageSize::A5), 'a5'),
            $this->section(PageSetup::fromSize(PageSize::A3), 'a3'),
        ));

        $this->assertSame([8391, 11906], [$page['w'], $page['h']]);
    }

    public function test_table_grid_fills_the_content_width_of_the_page(): void
    {
        $table = new Table();
        $table->addRowFromArray(['a', 'b', 'c']);

        $section = $this->section(PageSetup::fromSize(PageSize::A4, PageSetup::ORIENTATION_LANDSCAPE));
        $section->addElement($table);

        $xml = $this->documentXml($section);

        preg_match_all('/<w:gridCol w:w="(\d+)"\/>/', $xml, $m);
        // 16838 twips − 2 × 1440
        $this->assertSame(13958, array_sum(array_map('intval', $m[1])));
    }

    public function test_image_is_capped_to_the_content_width_of_the_page(): void
    {
        $section = $this->section(PageSetup::fromSize(PageSize::A5));
        $section->addElement(Image::fromData((string) base64_decode(self::PNG_1X1, true), 'image/png', 2000, 1000));

        $xml = $this->documentXml($section);

        $this->assertSame(1, preg_match('/<wp:extent cx="(\d+)" cy="(\d+)"\/>/', $xml, $m));
        // (8391 − 2 × 1440) twips × 635 EMU
        $this->assertSame(3_499_485, (int) $m[1]);
        $this->assertEqualsWithDelta(2.0, (int) $m[1] / (int) $m[2], 0.01);
    }

    public function test_margins_shrink_on_a_page_too_small_for_one_inch_margins(): void
    {
        // 3.5" × 2" card: 1" margins would leave no room for the text.
        $page = $this->page($this->documentXml($this->section(PageSetup::custom(252, 144))));

        $this->assertSame([5040, 2880, 'landscape'], [$page['w'], $page['h'], $page['orient']]);
        $this->assertSame([720, 1260, 720, 1260], [$page['top'], $page['right'], $page['bottom'], $page['left']]);
        $this->assertSame([360, 360], [$page['header'], $page['footer']]);
    }

    public function test_page_larger_than_word_accepts_is_brought_back_to_its_maximum(): void
    {
        // Word refuses a page side above 22" (31680 twips).
        $page = $this->page($this->documentXml($this->section(PageSetup::custom(5000, 1000))));

        $this->assertSame([31680, 20000, 'landscape'], [$page['w'], $page['h'], $page['orient']]);

        $page = $this->page($this->documentXml($this->section(PageSetup::custom(INF, 1000))));

        $this->assertSame([31680, 20000], [$page['w'], $page['h']]);
    }

    public function test_dimensions_that_are_not_a_page_are_ignored(): void
    {
        foreach ([[0.0, 0.0], [-10.0, 500.0], [500.0, 0.0], [NAN, 500.0]] as [$width, $height]) {
            $this->assertStringContainsString(
                self::LETTER_SECTPR,
                $this->documentXml($this->section(PageSetup::custom($width, $height))),
            );
        }
    }

    public function test_page_size_does_not_leak_into_the_next_render(): void
    {
        $this->assertStringContainsString(
            'w:w="8391"',
            $this->documentXml($this->section(PageSetup::fromSize(PageSize::A5))),
        );
        $this->assertStringContainsString(self::LETTER_SECTPR, $this->documentXml($this->section()));
    }
}
