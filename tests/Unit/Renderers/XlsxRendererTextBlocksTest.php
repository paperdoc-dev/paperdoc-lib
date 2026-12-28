<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, CodeBlock, Document, Heading, ListBlock, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Renderers\XlsxRenderer;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;

/**
 * A sheet only has rows: the blocks of text of a document each take one,
 * in the order of the document, instead of being left out.
 */
class XlsxRendererTextBlocksTest extends TestCase
{
    use BuildsXlsxWorkbooks;

    public function test_blocks_of_text_become_single_cell_rows(): void
    {
        $section = new Section('Report');
        $section->addElement(Heading::make('Quarterly report', 1));
        $section->addText('Introduction');

        $list = $section->addBulletList();
        $list->addText('first point');
        $list->addText('second point');
        $section->addOrderedList(3)->addText('third step');

        $table = new Table();
        $table->addRowFromArray(['region', '12']);
        $section->addElement($table);

        $section->addCodeBlock("line one\nline two");
        $section->addBlockquote()->addText('quoted');
        $section->addTextZone()->addText('in a zone');

        $rows = $this->xlsxGrids($this->parseXlsx([], $this->xlsxParts(
            (new XlsxRenderer())->render(Document::make('xlsx')->addSection($section)),
        )))['Report'];

        $this->assertSame([
            ['Quarterly report', ''],
            ['Introduction', ''],
            ['• first point', ''],
            ['• second point', ''],
            ['3. third step', ''],
            ['region', '12'],
            ['line one', ''],
            ['line two', ''],
            ['quoted', ''],
            ['in a zone', ''],
        ], $rows);
    }

    public function test_blocks_of_text_inside_a_cell_are_part_of_its_text(): void
    {
        $list = ListBlock::bullet();
        $list->addText('first');
        $list->addText('second');
        $quote = new Blockquote();
        $quote->addText('quoted');

        $row = new TableRow();
        $row->addCell($this->cell(new Paragraph(), 'plain'));
        $row->addCell(TableCell::make()->addElement(Heading::make('Steps', 3))->addElement($list));
        $row->addCell(TableCell::make()->addElement(CodeBlock::make("one\ntwo")));
        $row->addCell(TableCell::make()->addElement($quote));
        $table = new Table();
        $table->addRow($row);

        $rows = $this->xlsxGrids($this->parseXlsx([], $this->xlsxParts(
            (new XlsxRenderer())->render(Document::make('xlsx')->addSection((new Section('S'))->addElement($table))),
        )))['S'];

        $this->assertSame([['plain', 'Steps • first • second', 'one two', 'quoted']], $rows);
    }

    private function cell(Paragraph $paragraph, string $text): TableCell
    {
        return TableCell::make()->addElement($paragraph->addRun(new TextRun($text)));
    }
}
