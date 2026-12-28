<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Blockquote, Document, ListBlock, ListItem, Section, Table, TableCell, TableRow};
use Paperdoc\Renderers\DocxRenderer;

/**
 * Every ordered list starts at its own start value: numbering instances
 * that share an abstract definition otherwise count as one sequence.
 */
class DocxRendererListNumberingTest extends TestCase
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @return array{nums: array<int, array{abstract: int, overrides: array<int, int>}>, paragraphs: list<array{text: string, numId: int, ilvl: int}>}
     */
    private function numbering(Section $section): array
    {
        $doc = Document::make('docx', 'Lists');
        $doc->addSection($section);

        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_list_');

        try {
            file_put_contents($tmp, (new DocxRenderer())->render($doc));

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $numberingXml = (string) $zip->getFromName('word/numbering.xml');
            $documentXml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            @unlink($tmp);
        }

        $numbering = new \DOMDocument();
        $this->assertTrue($numbering->loadXML($numberingXml));
        $xpath = new \DOMXPath($numbering);
        $xpath->registerNamespace('w', self::NS_W);

        // CT_Numbering is a sequence: every definition, then every instance.
        $this->assertSame([], $this->nodes($xpath, '//w:num/following-sibling::w:abstractNum'));
        $this->assertSame([], $this->nodes($xpath, '//w:num[not(w:abstractNumId/@w:val = //w:abstractNum/@w:abstractNumId)]'));

        $nums = [];
        foreach ($this->nodes($xpath, '//w:num') as $num) {
            $overrides = [];
            foreach ($this->nodes($xpath, 'w:lvlOverride', $num) as $override) {
                $overrides[(int) $xpath->evaluate('string(@w:ilvl)', $override)]
                    = (int) $xpath->evaluate('string(w:startOverride/@w:val)', $override);
            }

            $nums[(int) $xpath->evaluate('string(@w:numId)', $num)] = [
                'abstract'  => (int) $xpath->evaluate('string(w:abstractNumId/@w:val)', $num),
                'overrides' => $overrides,
            ];
        }

        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($documentXml));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('w', self::NS_W);

        $paragraphs = [];
        foreach ($this->nodes($xpath, '//w:p[w:pPr/w:numPr]') as $p) {
            $paragraphs[] = [
                'text'  => (string) $p->textContent,
                'numId' => (int) $xpath->evaluate('string(w:pPr/w:numPr/w:numId/@w:val)', $p),
                'ilvl'  => (int) $xpath->evaluate('string(w:pPr/w:numPr/w:ilvl/@w:val)', $p),
            ];
        }

        return ['nums' => $nums, 'paragraphs' => $paragraphs];
    }

    /**
     * The number in front of each item, by the rules of a consumer: the
     * instances of one abstract definition share a counter per level, and
     * the start override applies the first time an instance is used.
     *
     * @param array{nums: array<int, array{abstract: int, overrides: array<int, int>}>, paragraphs: list<array{text: string, numId: int, ilvl: int}>} $numbering
     *
     * @return array<string, int> item text => number shown
     */
    private function numbersShown(array $numbering): array
    {
        $counters = [];
        $used = [];
        $shown = [];

        foreach ($numbering['paragraphs'] as ['text' => $text, 'numId' => $numId, 'ilvl' => $level]) {
            $num = $numbering['nums'][$numId];
            $counter = $num['abstract'] . '/' . $level;

            if (! isset($used[$numId]) && isset($num['overrides'][$level])) {
                $counters[$counter] = $num['overrides'][$level];
            } else {
                $counters[$counter] = ($counters[$counter] ?? 0) + 1;
            }

            $used[$numId] = true;
            $shown[$text] = $counters[$counter];
        }

        return $shown;
    }

    /** @return list<\DOMNode> */
    private function nodes(\DOMXPath $xpath, string $query, ?\DOMNode $context = null): array
    {
        $list = $xpath->query($query, $context);
        $this->assertNotFalse($list);

        return iterator_to_array($list, false);
    }

    public function test_separate_ordered_lists_each_restart_at_one(): void
    {
        $section = Section::make('main');

        $first = $section->addOrderedList();
        $first->addText('Download');
        $first->addText('Unpack');
        $first->addText('Run setup');

        $section->addParagraph('Upgrade steps');

        $second = $section->addOrderedList();
        $second->addText('Backup');
        $second->addText('Replace files');

        $result = $this->numbering($section);

        $this->assertSame([1, 1, 1, 2, 2], array_column($result['paragraphs'], 'numId'));
        $this->assertSame([0 => 1], $result['nums'][1]['overrides']);
        $this->assertSame([0 => 1], $result['nums'][2]['overrides']);
    }

    public function test_start_value_is_written_for_the_list(): void
    {
        $section = Section::make('main');
        $section->addOrderedList(5)->addText('five');
        $section->addOrderedList()->addText('one');

        $result = $this->numbering($section);

        $this->assertSame([0 => 5], $result['nums'][1]['overrides']);
        $this->assertSame([0 => 1], $result['nums'][2]['overrides']);
    }

    public function test_nested_ordered_list_restarts_on_the_level_it_is_rendered_at(): void
    {
        $section = Section::make('main');

        $outer = $section->addBulletList();
        $nestedA = ListBlock::ordered(3);
        $nestedA->addText('three');
        $nestedA->addText('four');
        $outer->addText('A')->addList($nestedA);

        $nestedB = ListBlock::ordered();
        $nestedB->addText('one');
        $outer->addText('B')->addList($nestedB);

        $result = $this->numbering($section);

        $byText = array_column($result['paragraphs'], null, 'text');
        $this->assertSame(1, $byText['three']['ilvl']);
        $this->assertSame(1, $byText['one']['ilvl']);
        $this->assertNotSame($byText['three']['numId'], $byText['one']['numId']);

        // The override sits on the level the items use, not on level 0.
        $this->assertSame([1 => 3], $result['nums'][$byText['three']['numId']]['overrides']);
        $this->assertSame([1 => 1], $result['nums'][$byText['one']['numId']]['overrides']);
    }

    public function test_list_goes_on_after_an_ordered_list_quoted_in_one_of_its_items(): void
    {
        $quoted = ListBlock::ordered(4);
        $quoted->addText('quoted a');
        $quoted->addText('quoted b');

        $section = Section::make('main');
        $outer = $section->addOrderedList();
        $outer->addItem(ListItem::make('one')->addBlock((new Blockquote())->addElement($quoted)));
        $outer->addText('two');
        $outer->addText('three');

        $this->assertSame(
            ['one' => 1, 'quoted a' => 4, 'quoted b' => 5, 'two' => 2, 'three' => 3],
            $this->numbersShown($this->numbering($section)),
        );
    }

    public function test_list_goes_on_after_an_ordered_list_in_a_table_cell_of_one_of_its_items(): void
    {
        $inner = ListBlock::ordered();
        $inner->addText('cell a');
        $inner->addText('cell b');

        $table = new Table();
        $table->addRow((new TableRow())->addCell((new TableCell())->addElement($inner)));

        $section = Section::make('main');
        $outer = $section->addOrderedList();
        $outer->addItem(ListItem::make('one')->addBlock($table));
        $outer->addText('two');

        $after = $section->addOrderedList();
        $after->addText('other list');

        $this->assertSame(
            ['one' => 1, 'cell a' => 1, 'cell b' => 2, 'two' => 2, 'other list' => 1],
            $this->numbersShown($this->numbering($section)),
        );
    }

    public function test_lists_nested_past_the_ninth_level_keep_their_own_numbers(): void
    {
        // Word has nine levels: from there on, the lists share the last one.
        $list = null;
        $expected = [];

        for ($depth = 11; $depth >= 1; $depth--) {
            $first = ListItem::make('first ' . $depth);
            if ($list !== null) {
                $first->addBlock($list);
            }

            $list = ListBlock::ordered();
            $list->addItem($first);
            $list->addText('second ' . $depth);

            $expected['first ' . $depth] = 1;
            $expected['second ' . $depth] = 2;
        }

        $section = Section::make('main');
        $section->addElement($list);

        $shown = $this->numbersShown($this->numbering($section));
        ksort($shown);
        ksort($expected);

        $this->assertSame($expected, $shown);
    }

    public function test_numbering_definitions_follow_the_nesting_not_the_number_of_lists(): void
    {
        $section = Section::make('main');
        for ($i = 0; $i < 50; $i++) {
            $section->addOrderedList()->addText('item ' . $i);
        }

        $nums = $this->numbering($section)['nums'];

        $this->assertCount(50, $nums);
        $this->assertCount(1, array_unique(array_column($nums, 'abstract')));
    }

    public function test_bullet_lists_carry_no_start_override(): void
    {
        $section = Section::make('main');
        $section->addBulletList()->addText('a');
        $section->addBulletList()->addText('b');

        $result = $this->numbering($section);

        $this->assertSame([], $result['nums'][1]['overrides']);
        $this->assertSame([], $result['nums'][2]['overrides']);
        $this->assertSame($result['nums'][1]['abstract'], $result['nums'][2]['abstract']);
    }
}
