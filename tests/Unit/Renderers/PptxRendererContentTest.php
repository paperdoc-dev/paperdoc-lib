<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, Document, Heading, ListBlock, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\PptxRenderer;
use Paperdoc\Tests\Support\{BuildsPptxPackages, InspectsPptxPackages};

/**
 * What a section holds reaches its slide, as markup PowerPoint reads.
 */
class PptxRendererContentTest extends TestCase
{
    use BuildsPptxPackages;
    use InspectsPptxPackages;

    public function test_every_block_with_text_is_written(): void
    {
        $section = Section::make('one');
        $section->addElement(Heading::make('Release plan', 1));
        $section->addText('Body paragraph');
        $list = $section->addOrderedList(3);
        $list->addText('Third step');
        $list->addText('Fourth step');
        $section->addCodeBlock("composer install\ncomposer test", 'bash');
        $quote = new Blockquote();
        $quote->addText('Quoted remark');
        $section->addElement($quote);
        $section->addTextZone()->addText('Zone text');

        $this->assertSame([
            'Release plan', 'Body paragraph', '3. Third step', '4. Fourth step',
            'composer install', 'composer test', 'Quoted remark', 'Zone text',
        ], $this->roundTrip($section));
    }

    public function test_blocks_inside_a_table_cell_are_written(): void
    {
        $list = new ListBlock();
        $list->addText('First');
        $list->addText('Second');
        $table = new Table();
        $table->addRow((new TableRow())->addCell((new TableCell())->addElement($list)));
        $section = Section::make('one');
        $section->addElement($table);

        $this->assertSame([[["• First\n• Second"]]], $this->roundTrip($section));
    }

    public function test_line_breaks_are_written_as_breaks(): void
    {
        $section = Section::make('one');
        $section->addText("Annual\x0BReport\nPage 1\x0CPage 2\r\nEnd");

        $xpath = $this->slideXPath($section);

        $this->assertSame(4.0, $xpath->evaluate('count(//a:p/a:br)'));
        $this->assertSame(["Annual\nReport\nPage 1\nPage 2\nEnd"], $this->roundTrip($section));
    }

    public function test_every_shape_of_a_slide_has_an_id_and_a_place_of_its_own(): void
    {
        $section = Section::make('one');
        $section->addText('Before');
        $section->addElement($this->table([['a', 'b']]));
        $section->addText('Between');
        $section->addElement($this->table([['c', 'd']]));

        $xpath = $this->slideXPath($section);

        $this->assertSame(['1', '2', '3', '4', '5'], $this->values($xpath, '//p:cNvPr/@id'));
        $this->assertSame(2.0, $xpath->evaluate('count(//a:graphicData)'), 'one frame per table');
        $this->assertSame(1.0, $xpath->evaluate('count((//a:graphicData)[1]/a:tbl)'));

        $bottom = 0;
        foreach ($this->boxes($xpath) as [$y, $height]) {
            $this->assertGreaterThanOrEqual($bottom, $y, 'shapes do not overlap');
            $bottom = $y + $height;
        }
        $this->assertLessThanOrEqual(6858000, $bottom, 'the slide is 7.5 inches high');
    }

    public function test_a_slide_with_more_text_than_it_can_hold_is_scaled_down(): void
    {
        $short = Section::make('short');
        $short->addText('One line');
        $long = Section::make('long');
        for ($i = 1; $i <= 40; $i++) {
            $long->addText("Line {$i}");
        }

        $this->assertSame(0.0, $this->slideXPath($short)->evaluate('count(//a:normAutofit)'));

        $scale = $this->slideXPath($long)->evaluate('number(//a:normAutofit/@fontScale)');
        $this->assertGreaterThanOrEqual(25000, $scale);
        // 40 lines of 18 pt take 864 pt; the slide offers 468.
        $this->assertLessThanOrEqual(55000, $scale);
    }

    public function test_a_long_table_is_reduced_to_the_height_of_the_slide(): void
    {
        $section = Section::make('one');
        $section->addElement($this->table(array_fill(0, 25, ['a', 'b'])));

        $xpath = $this->slideXPath($section);
        [[$y, $height]] = $this->boxes($xpath);

        $this->assertLessThanOrEqual(6858000, $y + $height);
        $this->assertLessThan(1400, $xpath->evaluate('number(//a:tc[1]//a:rPr/@sz)'));
    }

    public function test_every_table_row_covers_the_whole_grid(): void
    {
        $table = new Table();
        $table->addRow((new TableRow())
            ->addCell($this->cell('Merged', 2))
            ->addCell($this->cell('Last')));
        $table->addRowFromArray(['a', 'b', 'c']);
        $table->addRowFromArray(['short']);
        $table->addRow((new TableRow())->addCell($this->cell('Whole row', 100)));
        $section = Section::make('one');
        $section->addElement($table);

        $xpath = $this->slideXPath($section);

        $this->assertSame(3.0, $xpath->evaluate('count(//a:gridCol)'));
        foreach ([1, 2, 3, 4] as $row) {
            $this->assertSame(3.0, $xpath->evaluate("count(//a:tr[{$row}]/a:tc)"), "row {$row}");
        }
        $this->assertSame(['2', '3'], $this->values($xpath, '//a:tc/@gridSpan'));
        $this->assertSame([[
            ['Merged', 'Last'], ['a', 'b', 'c'], ['short', '', ''], ['Whole row'],
        ]], $this->roundTrip($section));
    }

    public function test_a_colspan_out_of_all_proportion_is_bounded(): void
    {
        $table = new Table();
        $table->addRow((new TableRow())->addCell($this->cell('x', PHP_INT_MAX))->addCell($this->cell('y')));
        $section = Section::make('one');
        $section->addElement($table);

        $this->assertLessThanOrEqual(100, $this->slideXPath($section)->evaluate('count(//a:tc)'));
    }

    public function test_font_sizes_stay_within_what_the_format_allows(): void
    {
        $section = Section::make('one');
        $section->addText('tiny', TextStyle::make()->setFontSize(0.1));
        $section->addText('huge', TextStyle::make()->setFontSize(9000));

        $this->assertSame(['100', '400000'], $this->values($this->slideXPath($section), '//a:r/a:rPr/@sz'));
    }

    /**
     * Elements the schema requires (CT_Presentation, CT_FontCollection).
     */
    public function test_the_package_has_the_elements_the_schema_requires(): void
    {
        $parts = $this->pptxParts(Document::make('pptx', 'Deck')->addSection(Section::make('one')));

        $this->assertStringContainsString('<p:notesSz ', $parts['ppt/presentation.xml']);
        $this->assertSame(2, substr_count($parts['ppt/theme/theme1.xml'], '<a:ea typeface=""/><a:cs typeface=""/>'));
    }

    /**
     * @return list<string|list<list<string>>>
     */
    private function roundTrip(Section $section): array
    {
        $path = $this->pptxPath();
        (new PptxRenderer())->save(Document::make('pptx', 'Deck')->addSection($section), $path);

        return $this->sectionContents($this->parsePptx($path))['slide-1'] ?? [];
    }

    /**
     * @param list<list<string>> $rows
     */
    private function table(array $rows): Table
    {
        $table = new Table();

        foreach ($rows as $row) {
            $table->addRowFromArray($row);
        }

        return $table;
    }

    private function cell(string $text, int $colspan = 1): TableCell
    {
        return (new TableCell())
            ->addElement((new Paragraph())->addRun(new TextRun($text)))
            ->setColspan($colspan);
    }
}
