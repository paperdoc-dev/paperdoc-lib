<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{Paragraph, TextRun};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a run (w:r) holds besides plain text, and what is accepted of its
 * colour.
 */
class DocxParserRunContentTest extends TestCase
{
    use BuildsDocxPackages;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function runContents(): iterable
    {
        yield 'line break' => ['<w:t>First line</w:t><w:br/><w:t>second line</w:t>', "First line\nsecond line"];
        yield 'explicit text wrapping break' => ['<w:t>a</w:t><w:br w:type="textWrapping"/><w:t>b</w:t>', "a\nb"];
        yield 'carriage return' => ['<w:t>alpha</w:t><w:cr/><w:t>beta</w:t>', "alpha\nbeta"];
        yield 'tab' => ['<w:t>Total:</w:t><w:tab/><w:t>1500</w:t>', "Total:\t1500"];
        yield 'no-break hyphen' => ['<w:t>Saint</w:t><w:noBreakHyphen/><w:t>Denis</w:t>', "Saint\u{2011}Denis"];
        yield 'everything in order' => ['<w:t>a</w:t><w:tab/><w:t>b</w:t><w:br/><w:t>c</w:t><w:cr/><w:t>d</w:t>', "a\tb\nc\nd"];
        yield 'break on its own' => ['<w:br/>', "\n"];
    }

    #[DataProvider('runContents')]
    public function test_run_content_is_read_in_document_order(string $content, string $expected): void
    {
        $document = $this->parseBody($this->p('<w:r>' . $content . '</w:r>'));

        $this->assertSame([$expected], $this->outline($document));
    }

    public function test_tab_in_a_run_of_its_own_separates_the_runs_around_it(): void
    {
        $document = $this->parseBody($this->p($this->r('Invoice no.') . '<w:r><w:tab/></w:r>' . $this->r('2024-0042')));

        $this->assertSame(["Invoice no.\t2024-0042"], $this->outline($document));
    }

    /**
     * A leading tab is a first-line indent made by hand. Kept as text it
     * would turn the paragraph into a code block in Markdown.
     */
    public function test_tabs_before_the_text_of_a_paragraph_are_left_out(): void
    {
        $document = $this->parseBody(
            $this->p('<w:r><w:tab/><w:tab/><w:t>same run</w:t></w:r>')
            . $this->p('<w:r><w:tab/></w:r>' . $this->r('next run'))
            . $this->p('<w:r><w:tab/></w:r>')
            . $this->p('<w:r><w:t>one page</w:t><w:br w:type="page"/><w:tab/><w:t>the next</w:t></w:r>'),
        );

        $this->assertSame(['same run', 'next run', 'one page', '<page break>', 'the next'], $this->outline($document));
    }

    /** The tab stops a paragraph defines are elements named w:tab as well. */
    public function test_tab_stops_are_not_text(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('body'), '<w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs>')
            . $this->p($this->r('Title'), '<w:pStyle w:val="Heading1"/><w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs>'),
        );

        $this->assertSame(['body', 'H1 Title'], $this->outline($document));
    }

    public function test_words_of_headings_and_cells_stay_apart(): void
    {
        $runs = '<w:r><w:t>one</w:t><w:br/><w:t>two</w:t><w:tab/><w:t>three</w:t><w:noBreakHyphen/><w:t>four</w:t></w:r>';

        $document = $this->parseBody(
            $this->p($runs, '<w:pStyle w:val="Heading1"/>')
            . '<w:tbl><w:tr><w:tc>' . $this->p($runs) . '</w:tc></w:tr></w:tbl>',
        );

        $this->assertSame(["H1 one two three\u{2011}four", "[one two three\u{2011}four]"], $this->outline($document));
    }

    public function test_text_next_to_a_picture_in_the_same_run_is_kept(): void
    {
        $run = str_replace('</w:r>', '<w:t>Figure 1</w:t></w:r>', $this->picture('rId1'));

        $document = $this->parseBody($this->p($run), [
            'word/_rels/document.xml.rels' => $this->imageRelationships(['rId1' => 'media/image1.png']),
            'word/media/image1.png' => 'PICTURE',
        ]);

        $this->assertSame(['<image media/image1.png>', 'Figure 1'], $this->outline($document));
    }

    /* -------------------------------------------------------------
     | Colour
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function colours(): iterable
    {
        yield 'six digits' => ['1F4E79', '#1F4E79'];
        yield 'with a hash' => ['#1F4E79', '#1F4E79'];
        yield 'automatic' => ['auto', null];
        yield 'CSS declarations' => ['FF0000;background-image:url(https://evil.example/beacon.gif)', null];
        yield 'attribute breakout' => ['&quot;&gt;&lt;script&gt;', null];
    }

    #[DataProvider('colours')]
    public function test_only_a_colour_is_accepted_as_the_colour_of_a_run(string $value, ?string $expected): void
    {
        $document = $this->parseBody($this->p(
            '<w:r><w:rPr><w:b/><w:color w:val="' . $value . '"/></w:rPr><w:t>text</w:t></w:r>',
        ));

        $run = $this->firstRun($document->getSections()[0]->getElements()[0] ?? null);

        $this->assertTrue($run->getStyle()?->isBold());
        $this->assertSame($expected ?? (new TextStyle())->getColor(), $run->getStyle()->getColor());
    }

    private function firstRun(mixed $element): TextRun
    {
        $this->assertInstanceOf(Paragraph::class, $element);
        $this->assertArrayHasKey(0, $element->getRuns());

        return $element->getRuns()[0];
    }
}
