<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which paragraphs are headings, and of what level: decided by the style,
 * the styles it is based on and their outline level, as Word does.
 */
class DocxParserHeadingTest extends TestCase
{
    use BuildsDocxPackages;

    public function test_all_six_levels_are_told_apart(): void
    {
        $body = '';

        for ($level = 1; $level <= 9; $level++) {
            $body .= $this->p($this->r("L{$level}"), "<w:pStyle w:val=\"Heading{$level}\"/>");
        }

        // The model stops at level 6; Word goes down to 9.
        $this->assertSame(
            ['H1 L1', 'H2 L2', 'H3 L3', 'H4 L4', 'H5 L5', 'H6 L6', 'H6 L7', 'H6 L8', 'H6 L9'],
            $this->outline($this->parseBody($body)),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function styledParagraphs(): iterable
    {
        yield 'German style id' => ['berschrift1', 'H1 text'];
        yield 'Spanish style id, outline level only' => ['Ttulo3', 'H3 text'];
        yield 'numeric style id, as Chinese Word writes' => ['2', 'H2 text'];
        yield 'style based on a heading' => ['Chapter', 'H2 text'];
        yield 'style based on a style based on a heading' => ['ChapterBis', 'H2 text'];
        yield 'style based on a heading, with a level of its own' => ['Annex', 'H5 text'];
        yield 'style based on a heading but declared body text' => ['TOCHeading', 'text'];
        yield 'body style that mentions a heading' => ['BodyAfterHeading', 'text'];
        yield 'table of contents entry' => ['TOC1', 'text'];
        yield 'title' => ['Title', 'H1 text'];
        yield 'title, French style id' => ['Titre', 'H1 text'];
        yield 'style based on the title' => ['DateLine', 'text'];
        yield 'style based on the French title' => ['LigneDeDate', 'text'];
        yield 'styles based on each other' => ['LoopA', 'text'];
        yield 'style that is not defined' => ['Unknown', 'text'];
    }

    #[DataProvider('styledParagraphs')]
    public function test_heading_level_comes_from_the_style(string $styleId, string $expected): void
    {
        $document = $this->parseBody($this->p($this->r('text'), "<w:pStyle w:val=\"{$styleId}\"/>"), $this->styles());

        $this->assertSame([$expected], $this->outline($document));
    }

    public function test_direct_outline_level_nine_is_body_text(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('body'), '<w:pStyle w:val="Quote"/><w:outlineLvl w:val="9"/>')
            . $this->p($this->r('heading'), '<w:pStyle w:val="Quote"/><w:outlineLvl w:val="4"/>'),
        );

        $this->assertSame(['body', 'H5 heading'], $this->outline($document));
    }

    public function test_numbered_heading_is_a_heading_and_ends_the_list_before_it(): void
    {
        $numPr = '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>';

        $document = $this->parseBody(
            $this->p($this->r('item'), $numPr)
            . $this->p($this->r('Scope'), '<w:pStyle w:val="berschrift1"/>' . $numPr)
            . $this->p($this->r('item'), $numPr),
            $this->styles(),
        );

        $this->assertSame(['- item', 'H1 Scope', '- item'], $this->outline($document));
    }

    public function test_numbered_item_whose_style_merely_mentions_a_title_stays_an_item(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('item'), '<w:pStyle w:val="ListTitle"/><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>'),
            $this->styles(),
        );

        $this->assertSame(['- item'], $this->outline($document));
    }

    public function test_numbered_item_whose_style_is_based_on_the_title_stays_an_item(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('clause'), '<w:pStyle w:val="DateLine"/><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>'),
            $this->styles(),
        );

        $this->assertSame(['- clause'], $this->outline($document));
    }

    public function test_picture_in_a_heading_is_kept(): void
    {
        $document = $this->parseBody(
            $this->p($this->picture('rId1') . $this->r('Title'), '<w:pStyle w:val="berschrift1"/>')
            . $this->p($this->picture('rId1'), '<w:pStyle w:val="berschrift1"/>'),
            $this->styles() + [
                'word/_rels/document.xml.rels' => $this->imageRelationships(['rId1' => 'media/image1.png']),
                'word/media/image1.png' => 'PICTURE',
            ],
        );

        $this->assertSame(['<image media/image1.png>', 'H1 Title', '<image media/image1.png>'], $this->outline($document));
    }

    /**
     * @return array<string, string>
     */
    private function styles(): array
    {
        $style = static fn (string $id, string $name, string $basedOn = '', string $outlineLvl = ''): string => '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/>'
            . ($basedOn === '' ? '' : "<w:basedOn w:val=\"{$basedOn}\"/>")
            . ($outlineLvl === '' ? '' : "<w:pPr><w:outlineLvl w:val=\"{$outlineLvl}\"/></w:pPr>")
            . '</w:style>';

        return [
            'word/styles.xml' => '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . $style('berschrift1', 'heading 1', 'Standard', '0')
                . $style('Ttulo3', 'encabezado', 'Normal', '2')
                . $style('2', 'heading 2')
                . $style('Chapter', 'My chapter', '2')
                . $style('ChapterBis', 'My chapter bis', 'Chapter')
                . $style('Annex', 'My annex', 'berschrift1', '4')
                . $style('TOCHeading', 'TOC Heading', 'berschrift1', '9')
                . $style('BodyAfterHeading', 'Body After Heading 1', 'Standard')
                . $style('TOC1', 'toc 1', 'Standard')
                . $style('Title', 'Title', 'Standard')
                . $style('Titre', 'Title', 'Standard')
                . $style('DateLine', 'Date line', 'Title')
                . $style('LigneDeDate', 'Ligne de date', 'Titre')
                . $style('LoopA', 'Loop A', 'LoopB')
                . $style('LoopB', 'Loop B', 'LoopA')
                . $style('ListTitle', 'List Title', 'Standard')
                . '</w:styles>',
        ];
    }
}
