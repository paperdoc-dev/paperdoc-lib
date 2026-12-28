<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentElementInterface;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Blockquote;
use Paperdoc\Document\CodeBlock;
use Paperdoc\Document\Heading;
use Paperdoc\Document\ListBlock;
use Paperdoc\Document\ListItem;
use Paperdoc\Document\PageBreak;
use Paperdoc\Document\Paragraph;
use Paperdoc\Document\Table;
use Paperdoc\Document\TextRun;
use Paperdoc\Document\TextZone;
use Paperdoc\Renderers\AbstractRenderer;

/**
 * What the renderers of formats without headings, lists, code blocks or
 * quotations get instead of those elements.
 */
class FlattenBlocksTest extends TestCase
{
    public function test_heading_becomes_a_paragraph_with_its_level(): void
    {
        $flat = $this->flatten([Heading::make('Quarterly report', 2)]);

        $this->assertCount(1, $flat);
        $this->assertInstanceOf(Paragraph::class, $flat[0]);
        $this->assertSame('Quarterly report', $flat[0]->getPlainText());
        $this->assertSame(2, $flat[0]->getStyle()?->getHeadingLevel());
    }

    public function test_bullet_list_becomes_one_paragraph_per_item(): void
    {
        $list = ListBlock::bullet();
        $list->addText('First');
        $list->addText('Second');

        $this->assertSame(['• First', '• Second'], $this->texts($this->flatten([$list])));
    }

    public function test_ordered_list_is_numbered_from_its_start(): void
    {
        $list = ListBlock::ordered(3);
        $list->addText('Third');
        $list->addText('Fourth');

        $this->assertSame(['3. Third', '4. Fourth'], $this->texts($this->flatten([$list])));
    }

    public function test_nested_lists_are_indented(): void
    {
        $inner = ListBlock::ordered();
        $inner->addText('Step');

        $item = ListItem::make('Parent');
        $item->addList($inner);
        $item->addBlock((new Paragraph())->addRun(new TextRun('Note')));

        $list = ListBlock::bullet();
        $list->addItem($item);
        $list->addText('Sibling');

        $this->assertSame(
            ['• Parent', '  1. Step', 'Note', '• Sibling'],
            $this->texts($this->flatten([$list])),
        );
    }

    public function test_item_runs_keep_their_style(): void
    {
        $list = ListBlock::bullet();
        $run = new TextRun('styled');
        $list->addItem((new ListItem())->addRun($run));

        $paragraph = $this->flatten([$list])[0];

        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame($run, $paragraph->getRuns()[1]);
    }

    public function test_code_block_becomes_one_monospaced_paragraph_per_line(): void
    {
        $flat = $this->flatten([CodeBlock::make("if (x) {\n\n    y();\n}", 'php')]);

        $this->assertSame(['if (x) {', '', '    y();', '}'], $this->texts($flat));
        $this->assertInstanceOf(Paragraph::class, $flat[2]);
        $this->assertSame('Courier', $flat[2]->getRuns()[0]->getStyle()?->getFontFamily());
    }

    public function test_quotation_and_text_zone_are_replaced_by_their_content(): void
    {
        $list = ListBlock::bullet();
        $list->addText('quoted item');

        $quote = Blockquote::make();
        $quote->addText('Quoted text');
        $quote->addElement($list);

        $zone = TextZone::make();
        $zone->addText('In a zone');

        $this->assertSame(
            ['Quoted text', '• quoted item', 'In a zone'],
            $this->texts($this->flatten([$quote, $zone])),
        );
    }

    public function test_other_elements_are_returned_untouched_and_in_order(): void
    {
        $paragraph = (new Paragraph())->addRun(new TextRun('Plain'));
        $table = new Table();
        $break = new PageBreak();

        $flat = $this->flatten([$paragraph, Heading::make('Title'), $table, $break]);

        $this->assertSame($paragraph, $flat[0]);
        $this->assertSame('Title', $this->texts($flat)[1]);
        $this->assertSame($table, $flat[2]);
        $this->assertSame($break, $flat[3]);
    }

    /**
     * @param  list<DocumentElementInterface> $elements
     * @return list<DocumentElementInterface>
     */
    private function flatten(array $elements): array
    {
        $renderer = new class () extends AbstractRenderer {
            public function render(DocumentInterface $document): string
            {
                return '';
            }

            public function getFormat(): string
            {
                return 'test';
            }

            /**
             * @param  list<DocumentElementInterface> $elements
             * @return list<DocumentElementInterface>
             */
            public function flat(array $elements): array
            {
                return $this->flattenBlocks($elements);
            }
        };

        return $renderer->flat($elements);
    }

    /**
     * @param  list<DocumentElementInterface> $elements
     * @return list<string|null> plain text of the paragraphs, null for anything else
     */
    private function texts(array $elements): array
    {
        return array_map(
            static fn (DocumentElementInterface $e): ?string => $e instanceof Paragraph ? $e->getPlainText() : null,
            $elements,
        );
    }
}
