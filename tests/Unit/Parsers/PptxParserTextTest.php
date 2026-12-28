<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Tests\Support\BuildsPptxPackages;

/**
 * Text of slides as PowerPoint writes it: split into runs, with line
 * breaks, fields, merged cells and markup-compatibility alternatives.
 */
class PptxParserTextTest extends TestCase
{
    use BuildsPptxPackages;

    /** 1 × 1 transparent GIF. */
    private const GIF = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";

    /**
     * @param array<string, string> $parts
     *
     * @return list<string|list<list<string>>>
     */
    private function contentOf(string $shapes, array $parts = []): array
    {
        $path = $this->pptxPath();
        $this->writePptx($path, [$shapes], $parts);

        return $this->sectionContents($this->parsePptx($path))['slide-1'] ?? [];
    }

    public function test_a_line_break_keeps_the_words_apart(): void
    {
        $this->assertSame(["Quarterly\nReport"], $this->contentOf($this->pptxShape(
            '<a:p>' . $this->pptxRun('Quarterly') . '<a:br><a:rPr lang="en-US"/></a:br>' . $this->pptxRun('Report') . '</a:p>',
        )));
    }

    public function test_a_paragraph_holding_only_breaks_is_not_content(): void
    {
        $this->assertSame(['Text'], $this->contentOf($this->pptxShape('<a:p><a:br/></a:p>' . $this->pptxParagraph('Text'))));
    }

    public function test_a_field_stays_where_it_is_in_the_paragraph(): void
    {
        $this->assertSame(['Page 7 of 20'], $this->contentOf($this->pptxShape(
            '<a:p>' . $this->pptxRun('Page ')
            . '<a:fld id="{B6F15528-21DE-4FAA-801E-634DDDAF4B2B}" type="slidenum"><a:rPr b="1"/><a:t>7</a:t></a:fld>'
            . $this->pptxRun(' of 20') . '</a:p>',
        )));
    }

    public function test_the_runs_of_a_cell_are_concatenated_as_written(): void
    {
        $cell = static fn (string $paragraphs): string => "<a:tc><a:txBody><a:bodyPr/>{$paragraphs}</a:txBody></a:tc>";

        $this->assertSame([[['Revenue', 'H2O', "First\nSecond", "Line\nbreak"]]], $this->contentOf($this->pptxTable(
            '<a:tr>'
            . $cell('<a:p>' . $this->pptxRun('Rev') . $this->pptxRun('enue') . '</a:p>')
            . $cell('<a:p>' . $this->pptxRun('H') . $this->pptxRun('2') . $this->pptxRun('O') . '</a:p>')
            . $cell($this->pptxParagraph('First') . '<a:p><a:endParaRPr/></a:p>' . $this->pptxParagraph('Second'))
            . $cell('<a:p>' . $this->pptxRun('Line') . '<a:br/>' . $this->pptxRun('break') . '</a:p>')
            . '</a:tr>',
        )));
    }

    public function test_a_horizontally_merged_cell_takes_its_columns_once(): void
    {
        $path = $this->pptxPath();
        $this->writePptx($path, [$this->pptxTable(
            '<a:tr><a:tc gridSpan="2"><a:txBody>' . $this->pptxParagraph('Merged') . '</a:txBody></a:tc>'
            . '<a:tc hMerge="1"><a:txBody><a:p/></a:txBody></a:tc>'
            . '<a:tc><a:txBody>' . $this->pptxParagraph('Last') . '</a:txBody></a:tc></a:tr>',
        )]);

        $cells = $this->firstTable($path)->getRows()[0]->getCells();

        $this->assertCount(2, $cells);
        $this->assertSame(['Merged', 2], [$cells[0]->getPlainText(), $cells[0]->getColspan()]);
        $this->assertSame(['Last', 1], [$cells[1]->getPlainText(), $cells[1]->getColspan()]);
    }

    /**
     * The cells a vertical merge continues into stay in their rows, so
     * the origin must not claim their place a second time.
     */
    public function test_a_vertically_merged_cell_keeps_every_row_the_same_width(): void
    {
        $path = $this->pptxPath();
        $this->writePptx($path, [$this->pptxTable(
            '<a:tr><a:tc rowSpan="2"><a:txBody>' . $this->pptxParagraph('Tall') . '</a:txBody></a:tc>'
            . '<a:tc><a:txBody>' . $this->pptxParagraph('B1') . '</a:txBody></a:tc></a:tr>'
            . '<a:tr><a:tc vMerge="1"><a:txBody><a:p/></a:txBody></a:tc>'
            . '<a:tc><a:txBody>' . $this->pptxParagraph('B2') . '</a:txBody></a:tc></a:tr>',
        )]);

        $rows = $this->firstTable($path)->getRows();

        $this->assertSame(['Tall', 'B1'], array_map(static fn ($c): string => $c->getPlainText(), $rows[0]->getCells()));
        $this->assertSame(['', 'B2'], array_map(static fn ($c): string => $c->getPlainText(), $rows[1]->getCells()));
        $this->assertSame(1, $rows[0]->getCells()[0]->getRowspan());
    }

    public function test_only_one_branch_of_an_alternate_content_is_read(): void
    {
        $shape = $this->pptxShape($this->pptxParagraph('Energy equals mass'));

        $this->assertSame(['Before', 'Energy equals mass', 'After'], $this->contentOf(
            $this->pptxShape($this->pptxParagraph('Before'))
            . '<mc:AlternateContent><mc:Choice Requires="a14">' . $shape . '</mc:Choice>'
            . '<mc:Fallback>' . $shape . '</mc:Fallback></mc:AlternateContent>'
            . $this->pptxShape($this->pptxParagraph('After')),
        ));
    }

    public function test_alternatives_may_be_nested_and_sit_inside_a_paragraph(): void
    {
        $inline = '<mc:AlternateContent><mc:Choice Requires="a14"><a14:m xmlns:a14="urn:x"/></mc:Choice>'
            . '<mc:Fallback>' . $this->pptxRun('b') . '</mc:Fallback></mc:AlternateContent>';
        $shape = $this->pptxShape('<a:p>' . $this->pptxRun('a') . $inline . $this->pptxRun('c') . '</a:p>');

        $this->assertSame(['abc'], $this->contentOf(
            '<mc:AlternateContent><mc:Choice Requires="p14">' . $shape . '</mc:Choice>'
            . '<mc:Fallback>' . $shape . '</mc:Fallback></mc:AlternateContent>',
        ));
    }

    /**
     * The preview of an embedded object (OLE, 3D model…) is a picture
     * that only the fallback has.
     */
    public function test_the_fallback_is_read_when_the_choice_has_nothing_to_offer(): void
    {
        $picture = '<p:pic><p:blipFill><a:blip r:embed="rId9"/></p:blipFill></p:pic>';

        $this->assertSame(['<image>'], $this->contentOf(
            '<p:graphicFrame><mc:AlternateContent><mc:Choice Requires="v"><p:oleObj/></mc:Choice>'
            . '<mc:Fallback><p:oleObj>' . $picture . '</p:oleObj></mc:Fallback></mc:AlternateContent></p:graphicFrame>',
            [
                'ppt/slides/_rels/slide1.xml.rels' => $this->pptxRelationships($this->pptxRelationship('rId9', 'image', '../media/a.gif')),
                'ppt/media/a.gif' => self::GIF,
            ],
        ));
    }

    public function test_the_style_of_a_field_is_read_like_that_of_a_run(): void
    {
        $path = $this->pptxPath();
        $this->writePptx($path, [$this->pptxShape('<a:p><a:fld id="{X}" type="slidenum"><a:rPr b="1"/><a:t>7</a:t></a:fld></a:p>')]);

        $paragraph = $this->parsePptx($path)->getSections()[0]->getElements()[0];

        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertTrue($paragraph->getRuns()[0]->getStyle()?->isBold());
    }

    private function firstTable(string $path): Table
    {
        $table = $this->parsePptx($path)->getSections()[0]->getElements()[0];
        $this->assertInstanceOf(Table::class, $table);

        return $table;
    }
}
