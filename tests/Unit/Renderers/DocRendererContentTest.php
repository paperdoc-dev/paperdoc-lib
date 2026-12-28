<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, CodeBlock, Document, Heading, ListBlock, ListItem, Paragraph, Section, Table, TableCell, TableRow, TextRun, TextZone};
use Paperdoc\Renderers\DocRenderer;
use Paperdoc\Support\Ole2\Ole2Reader;

/**
 * Text stream of a rendered .doc: every element that carries text reaches
 * it, and nothing in it can be taken for one of Word's structural control
 * characters.
 */
class DocRendererContentTest extends TestCase
{
    public function test_headings_lists_code_quotations_and_zones_are_written(): void
    {
        $steps = ListBlock::ordered(3);
        $steps->addText('Third');
        $steps->addText('Fourth');

        $item = ListItem::make('Parent');
        $item->addList($steps);
        $list = ListBlock::bullet();
        $list->addItem($item);

        $zone = TextZone::make();
        $zone->addText('In a zone');

        $section = new Section('main');
        $section->addElement(Heading::make('Release plan', 1));
        $section->addText('Body paragraph');
        $section->addElement($list);
        $section->addElement(CodeBlock::make("composer install\n  exit 0", 'sh'));
        $section->addElement(Blockquote::make()->addText('Quoted remark'));
        $section->addElement($zone);

        $this->assertSame([
            'Release plan',
            'Body paragraph',
            '• Parent',
            '  3. Third',
            '  4. Fourth',
            'composer install',
            '  exit 0',
            'Quoted remark',
            'In a zone',
        ], $this->paragraphs($section));
    }

    public function test_blocks_inside_table_cells_are_written(): void
    {
        $list = ListBlock::bullet();
        $list->addText('one');
        $list->addText('two');

        $cell = (new TableCell())->addElement($this->paragraph('Items:'))->addElement($list);
        $row = (new TableRow())
            ->addCell($cell)
            ->addCell((new TableCell())->addElement(Heading::make('Total', 2)));

        $section = new Section('main');
        $section->addElement((new Table())->addRow($row));

        $this->assertSame(["Items: • one • two\tTotal"], $this->paragraphs($section));
    }

    public function test_line_break_is_written_as_a_manual_line_break(): void
    {
        $section = new Section('main');
        $section->addText("Line one\nLine two\r\nLine three");
        $section->addText('Next');

        $this->assertSame(["Line one\x0BLine two\x0BLine three", 'Next'], $this->paragraphs($section));
    }

    public function test_control_characters_do_not_become_structure(): void
    {
        // 0x07 would end a table cell, 0x13…0x15 delimit a field whose
        // instruction is not displayed, 0x0C start a new page.
        $section = new Section('main');
        $section->addText("a\x07b \x13hidden?\x14c\x15 \x0Cd\x00\te");

        $this->assertSame(["ab hidden?c d\te"], $this->paragraphs($section));
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    private function paragraph(string $text): Paragraph
    {
        return (new Paragraph())->addRun(new TextRun($text));
    }

    /**
     * The text stream, cut at the paragraph marks.
     *
     * @return list<string>
     */
    private function paragraphs(Section $section): array
    {
        $word = (new Ole2Reader((new DocRenderer())->render((new Document('doc'))->addSection($section))))
            ->getStream('WordDocument');

        // fcMin (byte 24 of the FIB) is where the text starts.
        $fcMin = ord($word[24]) | ord($word[25]) << 8;
        $text = mb_convert_encoding(substr($word, $fcMin), 'UTF-8', 'UTF-16LE');

        $this->assertStringEndsWith("\r", $text);

        return explode("\r", substr($text, 0, -1));
    }
}
