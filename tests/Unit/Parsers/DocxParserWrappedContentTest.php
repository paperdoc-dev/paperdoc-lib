<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Paragraph;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Content that WordprocessingML nests one level deeper than usual: content
 * controls, tracked changes, simple fields, text boxes.
 */
class DocxParserWrappedContentTest extends TestCase
{
    use BuildsDocxPackages;

    /* -------------------------------------------------------------
     | Around blocks
     |------------------------------------------------------------- */

    public function test_blocks_inside_a_content_control_are_read_in_place(): void
    {
        $table = '<w:tbl><w:tr><w:tc>' . $this->p($this->r('cell')) . '</w:tc></w:tr></w:tbl>';

        $document = $this->parseBody(
            $this->p($this->r('before'))
            . '<w:sdt><w:sdtPr/><w:sdtContent>' . $this->p($this->r('inside'))
            . '<w:sdt><w:sdtContent>' . $table . '</w:sdtContent></w:sdt></w:sdtContent></w:sdt>'
            . $this->p($this->r('after')),
        );

        $this->assertSame(['before', 'inside', '[cell]', 'after'], $this->outline($document));
    }

    public function test_block_with_alternate_forms_is_read_once(): void
    {
        $document = $this->parseBody(
            '<mc:AlternateContent><mc:Choice Requires="wps">' . $this->p($this->r('recent form')) . '</mc:Choice>'
            . '<mc:Fallback>' . $this->p($this->r('older form')) . '</mc:Fallback></mc:AlternateContent>',
        );

        $this->assertSame(['recent form'], $this->outline($document));
    }

    /* -------------------------------------------------------------
     | Around runs
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string}>
     */
    public static function runWrappers(): iterable
    {
        $run = '<w:r><w:t>TEXT</w:t></w:r>';

        yield 'content control' => ["<w:sdt><w:sdtPr/><w:sdtContent>{$run}</w:sdtContent></w:sdt>"];
        yield 'tracked insertion' => ["<w:ins w:id=\"1\" w:author=\"A\">{$run}</w:ins>"];
        yield 'destination of a tracked move' => ["<w:moveTo w:id=\"1\" w:author=\"A\">{$run}</w:moveTo>"];
        yield 'smart tag' => ["<w:smartTag w:element=\"place\">{$run}</w:smartTag>"];
        yield 'custom XML' => ["<w:customXml w:element=\"x\">{$run}</w:customXml>"];
        yield 'simple field' => ["<w:fldSimple w:instr=\"AUTHOR\">{$run}</w:fldSimple>"];
        yield 'bidirectional override' => ["<w:bdo w:val=\"rtl\">{$run}</w:bdo>"];
        yield 'several of them' => ["<w:ins w:id=\"1\"><w:smartTag><w:sdt><w:sdtContent>{$run}</w:sdtContent></w:sdt></w:smartTag></w:ins>"];
        yield 'alternate forms of a run' => ["<mc:AlternateContent><mc:Choice Requires=\"wps\">{$run}</mc:Choice><mc:Fallback><w:r><w:t>OLD</w:t></w:r></mc:Fallback></mc:AlternateContent>"];
        yield 'character with a fallback' => ['<w:r><mc:AlternateContent><mc:Choice Requires="w16se"/><mc:Fallback><w:t>TEXT</w:t></mc:Fallback></mc:AlternateContent></w:r>'];
    }

    #[DataProvider('runWrappers')]
    public function test_wrapped_run_keeps_its_place_in_the_paragraph(string $wrapped): void
    {
        $body = $this->p($this->r('a ') . $wrapped . $this->r(' b'));

        $this->assertSame(['a TEXT b'], $this->outline($this->parseBody($body)));
    }

    public function test_deleted_and_moved_away_text_stays_out(): void
    {
        $document = $this->parseBody($this->p(
            $this->r('kept')
            . '<w:del w:id="1" w:author="A"><w:r><w:delText>DELETED</w:delText></w:r></w:del>'
            . '<w:moveFrom w:id="2" w:author="A">' . $this->r('MOVED') . '</w:moveFrom>',
        ));

        $this->assertSame(['kept'], $this->outline($document));
    }

    public function test_run_wrapped_inside_a_hyperlink_keeps_the_link(): void
    {
        $document = $this->parseBody($this->p(
            '<w:hyperlink w:anchor="annex"><w:ins w:id="1">' . $this->r('see annex') . '</w:ins></w:hyperlink>',
        ));

        $paragraph = $document->getSections()[0]->getElements()[0] ?? null;

        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame('see annex', $paragraph->getPlainText());
        $this->assertSame('annex', $paragraph->getRuns()[0]->getLink()?->getAnchor());
    }

    /* -------------------------------------------------------------
     | Text boxes
     |------------------------------------------------------------- */

    public function test_text_box_is_read_once_after_the_paragraph_it_is_anchored_in(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('host ') . $this->textBox($this->p($this->r('box 1')) . $this->p($this->r('box 2'))) . $this->r('paragraph'))
            . $this->p($this->r('next')),
        );

        $this->assertSame(['host paragraph', 'box 1', 'box 2', 'next'], $this->outline($document));
    }

    public function test_text_box_in_vml_only_is_read(): void
    {
        $document = $this->parseBody($this->p(
            '<w:r><w:pict><v:shape><v:textbox><w:txbxContent>' . $this->p($this->r('box')) . '</w:txbxContent></v:textbox></v:shape></w:pict></w:r>',
        ));

        $this->assertSame(['box'], $this->outline($document));
    }

    public function test_text_box_does_not_cut_the_list_it_is_anchored_in(): void
    {
        $item = fn (string $runs, int $level = 0): string => $this->p($runs, "<w:numPr><w:ilvl w:val=\"{$level}\"/><w:numId w:val=\"1\"/></w:numPr>");

        $document = $this->parseBody(
            $item($this->r('one'))
            . $item($this->r('two') . $this->textBox($item($this->r('box item')) . $this->p($this->r('box text'))))
            . $item($this->r('two-a'), 1)
            . $item($this->r('three')),
        );

        $this->assertSame(['- one | - two > (- two-a) | - three', '- box item', 'box text'], $this->outline($document));
    }

    public function test_text_box_anchored_in_a_heading_or_in_a_cell_is_kept_apart_from_its_text(): void
    {
        $box = $this->textBox($this->p($this->r('box')));

        $document = $this->parseBody(
            $this->p($this->r('Title') . $box, '<w:pStyle w:val="Heading1"/>')
            . '<w:tbl><w:tr><w:tc>' . $this->p($this->r('cell') . $box) . '</w:tc></w:tr></w:tbl>',
        );

        $this->assertSame(['H1 Title', 'box', '[cell box]'], $this->outline($document));
    }

    public function test_picture_inside_a_text_box_is_read_once(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('host') . '<w:r><w:drawing><wp:anchor><a:graphic><a:graphicData><wps:wsp><wps:txbx><w:txbxContent>'
                . $this->p($this->picture('rId1') . $this->r('caption'))
                . '</w:txbxContent></wps:txbx></wps:wsp></a:graphicData></a:graphic></wp:anchor></w:drawing></w:r>'),
            [
                'word/_rels/document.xml.rels' => $this->imageRelationships(['rId1' => 'media/image1.png']),
                'word/media/image1.png' => 'PICTURE',
            ],
        );

        $this->assertSame(['host', '<image media/image1.png>', 'caption'], $this->outline($document));
    }
}
