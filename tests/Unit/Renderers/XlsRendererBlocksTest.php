<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, CodeBlock, Document, Heading, ListBlock, ListItem, Section, Table, TableCell, TableRow, TextZone};
use Paperdoc\Renderers\XlsRenderer;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * A sheet has rows and nothing else: every block of text becomes a row of
 * one cell, in document order, as paragraphs do.
 */
class XlsRendererBlocksTest extends TestCase
{
    use BuildsBiffWorkbooks;

    public function test_every_block_becomes_a_row(): void
    {
        $nested = ListBlock::ordered(3);
        $nested->addText('third');
        $nested->addText('fourth');

        $item = ListItem::make('with a list');
        $item->addList($nested);

        $list = ListBlock::bullet();
        $list->addText('plain item');
        $list->addItem($item);

        $quote = Blockquote::make();
        $quote->addText('quoted text');

        $zone = TextZone::make();
        $zone->addText('zone text');

        $table = Table::make();
        $table->setHeaders(['Name', 'Age']);
        $table->addRowFromArray(['Alice', '30']);

        $section = Section::make('S');
        $section->addElement(Heading::make('A heading', 2));
        $section->addText('A paragraph');
        $section->addElement($list);
        $section->addElement($table);
        $section->addElement(CodeBlock::make("line 1\n\nline 3"));
        $section->addElement($quote);
        $section->addElement($zone);

        $sheets = $this->sheetsOf($this->parseXlsBytes(
            (new XlsRenderer())->render(Document::make('xls')->addSection($section)),
        ));

        $this->assertSame(['S' => [
            ['A heading', ''],
            ['A paragraph', ''],
            ['• plain item', ''],
            ['• with a list', ''],
            ['  3. third', ''],
            ['  4. fourth', ''],
            ['Name', 'Age'],
            ['Alice', '30'],
            ['line 1', ''],
            ['line 3', ''],
            ['quoted text', ''],
            ['zone text', ''],
        ]], $sheets);
    }

    public function test_section_without_a_paragraph_or_a_table_is_a_sheet(): void
    {
        $section = Section::make('Only a title');
        $section->addElement(Heading::make('Title'));

        $sheets = $this->sheetsOf($this->parseXlsBytes(
            (new XlsRenderer())->render(Document::make('xls')->addSection($section)),
        ));

        $this->assertSame(['Only a title' => [['Title']]], $sheets);
    }

    public function test_blocks_of_a_cell_are_kept(): void
    {
        $document = Document::make('xls');
        $cell = (new TableCell())->addElement(Heading::make('Title', 3))->addElement(new CodeBlock('one();'));
        $document->openSection()->addElement((new Table())->addRow((new TableRow())->addCell($cell)));

        $this->assertSame([[['Title one();']]], array_values($this->sheetsOf($this->parseXlsBytes((new XlsRenderer())->render($document)))));
    }
}
