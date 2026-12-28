<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, ListBlock, Section, Table};
use Paperdoc\Renderers\PptRenderer;
use Paperdoc\Support\Ole2\Ole2Reader;

/**
 * What the text boxes of a .ppt slide hold, and where they are.
 */
class PptRendererTextBoxTest extends TestCase
{
    /**
     * The structure of code and of nested lists is in the leading spaces.
     */
    public function test_the_indentation_of_a_text_is_kept(): void
    {
        $section = Section::make('one');
        $section->addCodeBlock("def f(x):\n    if x:\n        return 1\n    \n");
        $list = new ListBlock();
        $item = $list->addText('outer');
        $nested = new ListBlock();
        $nested->addText('nested');
        $item->addBlock($nested);
        $section->addElement($list);
        $section->addText("\n  Shifted \n");
        $section->addText(" \n ");
        $section->addText(" \x01");
        $table = new Table();
        $table->addRowFromArray(['', 'Second cell']);
        $section->addElement($table);

                $this->assertSame([
            'def f(x):', '    if x:', '        return 1', '• outer', '  • nested', '  Shifted', '| Second cell',
        ], $this->texts($section));
    }

    /**
     * A text taller than what an anchor can describe keeps its place.
     */
    public function test_a_text_of_enormous_height_starts_where_it_should(): void
    {
        $section = Section::make('one');
        $section->addText('Before');
        $section->addText(str_repeat('word ', 200000));
        $section->addText('After');

                [[$top, , , $bottom], $enormous, $after] = $this->anchors($section);
        $this->assertSame(288, $top);
        $this->assertGreaterThanOrEqual($bottom, $enormous[0]);
        $this->assertLessThan(4320, $enormous[0]);
        $this->assertSame(0x7FFF, $enormous[3]);
        $this->assertGreaterThan(4320, $after[0]);
        $this->assertGreaterThan($after[0], $after[3]);
    }

    /**
     * @return list<array{int, string}> type and content of every atom of the file, in order
     */
    private function atoms(Section $section): array
    {
        $file = (new PptRenderer())->render(Document::make('ppt', 'Deck')->addSection($section));
        $stream = (new Ole2Reader($file))->getStream('PowerPoint Document');
        $atoms = [];
        $position = 0;

        while ($position < strlen($stream)) {
            $header = unpack('vversion/vtype/Vlength', $stream, $position) ?: ['version' => 0, 'type' => 0, 'length' => 0];
            $position += 8;

            // The content of a container is made of records.
            if (($header['version'] & 0x0F) !== 0x0F) {
                $atoms[] = [$header['type'], substr($stream, $position, $header['length'])];
                $position += $header['length'];
            }
        }

        return $atoms;
    }

    /**
     * @return list<string>
     */
    private function texts(Section $section): array
    {
        $texts = [];

        foreach ($this->atoms($section) as [$type, $data]) {
            if ($type === 0x0FA8) {
                $texts[] = $data;
            } elseif ($type === 0x0FA0) {
                $texts[] = mb_convert_encoding($data, 'UTF-8', 'UTF-16LE');
            }
        }

        return $texts;
    }

    /**
     * @return list<array<int, int>> top, left, right and bottom of each box
     */
    private function anchors(Section $section): array
    {
        $anchors = [];

        foreach ($this->atoms($section) as [$type, $data]) {
            if ($type === 0xF010) {
                $this->assertSame(8, strlen($data));
                $anchors[] = array_values(unpack('v4', $data) ?: []);
            }
        }

        return $anchors;
    }
}
