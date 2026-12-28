<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, CodeBlock, Document, Heading, ListBlock, ListItem, Paragraph, Section, Table, TableCell, TableRow, TextRun, TextZone};
use Paperdoc\Renderers\CsvRenderer;
use Paperdoc\Support\DocumentManager;

/**
 * Every block of text becomes a row of one cell, in document order, as
 * paragraphs do.
 */
class CsvRendererBlocksTest extends TestCase
{
    public function test_every_block_becomes_a_row(): void
    {
        $nested = ListBlock::ordered(3);
        $nested->addText('third');

        $item = ListItem::make('with a list');
        $item->addList($nested);

        $list = ListBlock::bullet();
        $list->addText('plain item');
        $list->addItem($item);

        $quote = Blockquote::make();
        $quote->addText('quoted, text');

        $zone = TextZone::make();
        $zone->addText('zone');

        $table = Table::make();
        $table->setHeaders(['Name', 'Age']);
        $table->addRowFromArray(['Alice', '30']);

        $section = Section::make('S');
        $section->addElement(Heading::make('Title', 2));
        $section->addText('Paragraph');
        $section->addElement($list);
        $section->addElement($table);
        $section->addElement(CodeBlock::make("one();\n\ntwo();"));
        $section->addElement($quote);
        $section->addElement($zone);

        $csv = (new CsvRenderer())->setBom(false)->render(Document::make('csv')->addSection($section));

        $this->assertSame([
            'Title',
            'Paragraph',
            '"• plain item"',
            '"• with a list"',
            '"  3. third"',
            'Name,Age',
            'Alice,30',
            'one();',
            'two();',
            '"quoted, text"',
            'zone',
        ], explode("\n", rtrim($csv, "\n")));
    }

    public function test_list_of_a_converted_page_is_kept(): void
    {
        $csv = DocumentManager::convertString(
            '<html><body><p>Agenda</p><ul><li>First point</li><li>Second point</li></ul></body></html>',
            'html',
            'csv',
            ['ocr' => false],
        );

        $this->assertStringContainsString('First point', $csv);
        $this->assertStringContainsString('Second point', $csv);
    }

    public function test_blocks_of_a_cell_are_kept(): void
    {
        $document = Document::make('csv');
        $cell = (new TableCell())
            ->addElement(Heading::make('Title', 3))
            ->addElement((new Paragraph())->addRun(new TextRun('text')))
            ->addElement(ListBlock::ordered()->addItem(ListItem::make('first')))
            ->addElement(new CodeBlock('one();'));
        $document->openSection()->addElement((new Table())->addRow((new TableRow())->addCell($cell)));

        $this->assertSame("\"Title text 1. first one();\"\n", (new CsvRenderer())->setBom(false)->render($document));
    }
}
