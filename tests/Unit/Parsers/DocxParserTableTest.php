<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Style\TableStyle;
use Paperdoc\Document\Table;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\TestCase;

/**
 * How w:tbl becomes a Table: a grid that agrees with itself, and all the
 * text of its cells.
 */
class DocxParserTableTest extends TestCase
{
    use BuildsDocxPackages;

    public function test_vertical_merge_keeps_the_same_columns_in_every_row(): void
    {
        $restart = '<w:tcPr><w:vMerge w:val="restart"/></w:tcPr>';
        $continue = '<w:tcPr><w:vMerge/></w:tcPr>';

        $document = $this->parseBody($this->table(
            $this->cell('Region') . $this->cell('City'),
            $this->cell('North', $restart) . $this->cell('Lille'),
            $this->cell('', $continue) . $this->cell('Amiens'),
            $this->cell('', $continue) . $this->cell('Calais'),
        ));

        $this->assertSame(['[Region][City] / [North][Lille] / [][Amiens] / [][Calais]'], $this->outline($document));

        $table = $document->getSections()[0]->getElements()[0] ?? null;
        $this->assertInstanceOf(Table::class, $table);

        foreach ($table->getRows() as $row) {
            foreach ($row->getCells() as $cell) {
                $this->assertSame(1, $cell->getRowspan());
            }
        }
    }

    public function test_text_of_a_nested_table_and_of_a_content_control_is_kept(): void
    {
        $nested = '<w:tc>' . $this->p($this->r('outer'))
            . $this->table($this->cell('n1') . $this->cell('n2'), $this->cell('n3')) . $this->p('') . '</w:tc>';
        $control = '<w:tc><w:sdt><w:sdtContent>' . $this->p($this->r('control')) . '</w:sdtContent></w:sdt></w:tc>';

        $document = $this->parseBody($this->table($nested . $control, $this->cell('x') . $this->cell('y')));

        $this->assertSame(['[outer n1 n2 n3][control] / [x][y]'], $this->outline($document));
    }

    /** Word wraps each row of a repeating section in a control of its own. */
    public function test_rows_and_cells_inside_content_controls_are_read_in_place(): void
    {
        $control = static fn (string $content): string => "<w:sdt><w:sdtPr/><w:sdtContent>{$content}</w:sdtContent></w:sdt>";
        $row = fn (string $cells): string => "<w:tr>{$cells}</w:tr>";

        $document = $this->parseBody(
            '<w:tbl>' . $row($this->cell('head'))
            . $control($control($row($this->cell('repeated 1'))) . $control($row($this->cell('repeated 2'))))
            . $row($control($this->cell('wrapped cell'))) . '</w:tbl>',
        );

        $this->assertSame(['[head] / [repeated 1] / [repeated 2] / [wrapped cell]'], $this->outline($document));
    }

    public function test_text_box_in_a_cell_is_read_once(): void
    {
        $document = $this->parseBody($this->table(
            '<w:tc>' . $this->p($this->r('cell ') . $this->textBox($this->p($this->r('box')))) . $this->p($this->r('end')) . '</w:tc>',
        ));

        $this->assertSame(['[cell box end]'], $this->outline($document));
    }

    public function test_cell_holding_a_zero_is_not_emptied(): void
    {
        $document = $this->parseBody($this->table($this->cell('Stock') . $this->cell('0')));

        $this->assertSame(['[Stock][0]'], $this->outline($document));
    }

    public function test_horizontal_merge_and_empty_cells_are_unchanged(): void
    {
        $document = $this->parseBody($this->table(
            $this->cell('wide', '<w:tcPr><w:gridSpan w:val="2"/></w:tcPr>'),
            $this->cell('a') . $this->cell(''),
        ));

        $table = $document->getSections()[0]->getElements()[0] ?? null;

        $this->assertInstanceOf(Table::class, $table);
        $this->assertSame(['[wide] / [a][]'], $this->outline($document));
        $this->assertSame(2, $table->getRows()[0]->getCells()[0]->getColspan());
        $this->assertTrue($table->getRows()[0]->isHeader());
        $this->assertFalse($table->getRows()[1]->isHeader());
    }

    public function test_only_a_colour_is_accepted_as_the_border_colour(): void
    {
        $default = (new TableStyle())->getBorderColor();

        foreach (['1F4E79' => '#1F4E79', 'auto' => $default, 'red;position:fixed' => $default] as $value => $expected) {
            $document = $this->parseBody(str_replace(
                '<w:tbl>',
                '<w:tbl><w:tblPr><w:tblBorders><w:top w:val="single" w:sz="8" w:color="' . $value . '"/></w:tblBorders></w:tblPr>',
                $this->table($this->cell('a')),
            ));

            $table = $document->getSections()[0]->getElements()[0] ?? null;

            $this->assertInstanceOf(Table::class, $table);
            $this->assertSame(1.0, $table->getStyle()?->getBorderWidth());
            $this->assertSame($expected, $table->getStyle()->getBorderColor());
        }
    }

    private function cell(string $text, string $properties = ''): string
    {
        return '<w:tc>' . $properties . $this->p($text === '' ? '' : $this->r($text)) . '</w:tc>';
    }

    private function table(string ...$rows): string
    {
        return '<w:tbl><w:tr>' . implode('</w:tr><w:tr>', $rows) . '</w:tr></w:tbl>';
    }
}
