<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\ListBlock;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\TestCase;

/**
 * How numbered paragraphs (w:numPr) become lists: no item is lost, and
 * items of the same level stay siblings.
 */
class DocxParserListTest extends TestCase
{
    use BuildsDocxPackages;

    public function test_sub_items_that_follow_a_plain_paragraph_are_kept_as_siblings(): void
    {
        $document = $this->parseBody(
            $this->item('A') . $this->p($this->r('explanation')) . $this->item('A1', 1) . $this->item('A2', 1) . $this->item('B'),
        );

        $this->assertSame(['- A', 'explanation', '- A1 | - A2', '- B'], $this->outline($document));
    }

    public function test_list_that_starts_indented_is_kept(): void
    {
        $document = $this->parseBody($this->item('first', 2) . $this->item('second', 2) . $this->item('deeper', 3));

        $this->assertSame(['- first | - second > (- deeper)'], $this->outline($document));
    }

    public function test_item_that_jumps_over_a_level_is_nested_under_the_last_item(): void
    {
        $document = $this->parseBody(
            $this->item('A') . $this->item('A.x.1', 2) . $this->item('A.x.2', 2) . $this->item('A.1', 1) . $this->item('B'),
        );

        $this->assertSame(['- A > (- A.x.1 | - A.x.2) > (- A.1) | - B'], $this->outline($document));
    }

    public function test_regular_nesting_is_unchanged(): void
    {
        $document = $this->parseBody(
            $this->item('A') . $this->item('A1', 1) . $this->item('A1a', 2) . $this->item('A2', 1) . $this->item('B'),
        );

        $this->assertSame(['- A > (- A1 > (- A1a) | - A2) | - B'], $this->outline($document));
    }

    public function test_another_numbering_starts_another_list(): void
    {
        $document = $this->parseBody(
            $this->item('A') . $this->item('A1', 1) . $this->item('a1', 1, 2) . $this->item('X', 0, 2),
        );

        $this->assertSame(['- A > (- A1) > (- a1)', '- X'], $this->outline($document));
    }

    /** Word leaves bookmark and proofing marks between paragraphs. */
    public function test_marks_between_items_do_not_cut_the_list(): void
    {
        $document = $this->parseBody(
            $this->item('A') . '<w:bookmarkStart w:id="1" w:name="m"/>' . $this->item('A1', 1)
            . '<w:bookmarkEnd w:id="1"/><w:proofErr w:type="spellEnd"/>' . $this->item('B'),
        );

        $this->assertSame(['- A > (- A1) | - B'], $this->outline($document));
    }

    /**
     * Released one inside the other, some 40,000 nested lists overflow the
     * stack of PHP. The format has nine levels, 0 to 8.
     */
    public function test_levels_beyond_those_of_the_format_do_not_nest_any_deeper(): void
    {
        $body = $this->item('below', -3);

        foreach ([...range(0, 12), 50_000] as $level) {
            $body .= $this->item("L{$level}", $level);
        }

        $this->assertSame(
            ['- below | - L0 > (- L1 > (- L2 > (- L3 > (- L4 > (- L5 > (- L6 > (- L7 > (- L8 | - L9 | - L10 | - L11 | - L12 | - L50000))))))))'],
            $this->outline($this->parseBody($body)),
        );
    }

    public function test_item_without_text_leaves_no_empty_list(): void
    {
        $document = $this->parseBody($this->p('', $this->numbering(0, 1)) . $this->p($this->r('end')));

        $this->assertSame(['end'], $this->outline($document));
    }

    public function test_orphan_items_keep_the_format_and_start_of_their_numbering(): void
    {
        $document = $this->parseBody($this->item('five', 1, 3) . $this->item('six', 1, 3), [
            'word/numbering.xml' => '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . '<w:abstractNum w:abstractNumId="7"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum>'
                . '<w:num w:numId="3"><w:abstractNumId w:val="7"/><w:lvlOverride w:ilvl="1"><w:startOverride w:val="5"/></w:lvlOverride></w:num>'
                . '</w:numbering>',
        ]);

        $list = $document->getSections()[0]->getElements()[0] ?? null;

        $this->assertInstanceOf(ListBlock::class, $list);
        $this->assertSame(['1. five | 1. six'], $this->outline($document));
        $this->assertSame(5, $list->getStart());
    }

    private function item(string $text, int $level = 0, int $numId = 1): string
    {
        return $this->p($this->r($text), $this->numbering($level, $numId));
    }

    private function numbering(int $level, int $numId): string
    {
        return "<w:numPr><w:ilvl w:val=\"{$level}\"/><w:numId w:val=\"{$numId}\"/></w:numPr>";
    }
}
