<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, ListBlock, Section, Table, TableCell, TableRow};
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\PptRenderer;
use Paperdoc\Support\Ole2\Ole2Reader;

/**
 * A reader of .ppt files follows positions: from the "Current User" stream
 * to the last user edit, from there to the persist directory, and through
 * it to the document, its master and its slides ([MS-PPT] 2.1.2). Each of
 * those steps is taken here the way a reader takes it.
 *
 * @phpstan-type Rec array{offset: int, version: int, instance: int, type: int, length: int, parent: int|null}
 */
class PptRendererStructureTest extends TestCase
{
    private const DOCUMENT    = 0x03E8;
    private const SLIDE       = 0x03EE;
    private const MAIN_MASTER = 0x03F8;

    private string $stream = '';

    private string $currentUser = '';

    /** @var list<Rec> */
    private array $records = [];

    /** @var array<int, true> offset of every record of the stream */
    private array $offsets = [];

    /** @var array<int, int> persist id => offset */
    private array $persist = [];

    /**
     * Renders a document and reads it down to its persist directory.
     */
    private function open(Section ...$sections): void
    {
        $document = Document::make('ppt', 'Deck');
        foreach ($sections as $section) {
            $document->addSection($section);
        }

        $ole = new Ole2Reader((new PptRenderer())->render($document));
        $this->stream = $ole->getStream('PowerPoint Document');
        $this->currentUser = $ole->getStream('Current User');
        $this->records = [];
        $this->offsets = [];
        $this->walk(0, strlen($this->stream), null);

        $edit = $this->recordAt($this->u32($this->currentUser, 16));
        $this->assertSame(0x0FF5, $edit['type'], 'the current user leads to a user edit');

        $directory = $this->recordAt($this->u32($this->stream, $edit['offset'] + 8 + 12));
        $this->assertSame(0x1772, $directory['type'], 'the user edit leads to a persist directory');

        $this->persist = $this->decodeDirectory($directory);

        $documentRef = $this->u32($this->stream, $edit['offset'] + 8 + 16);
        $this->assertSame(self::DOCUMENT, $this->recordAt($this->persist[$documentRef])['type']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function slideCounts(): iterable
    {
        yield 'one' => [1];
        yield 'two' => [2];
        yield 'three' => [3];
        // More objects than a persist directory entry can list.
        yield 'more than 4095' => [4200];
    }

    #[DataProvider('slideCounts')]
    public function test_every_slide_is_reachable_through_the_persist_directory(int $count): void
    {
        $sections = [];
        for ($i = 1; $i <= $count; $i++) {
            $sections[] = $this->section("slide-{$i}", "Text {$i}");
        }

        $this->open(...$sections);

        $this->assertCount($count + 2, $this->persist, 'the document, the master and the slides');

        $types = [];
        $slideIds = [];
        foreach ($this->ofType(0x03F3) as $entry) {
            $types[] = $this->recordAt($this->persist[$this->u32($this->stream, $entry['offset'] + 8)])['type'];
            $slideIds[] = $this->u32($this->stream, $entry['offset'] + 8 + 12);
        }

        $this->assertSame([self::MAIN_MASTER, ...array_fill(0, $count, self::SLIDE)], $types);
        $this->assertSame([0x80000000, ...range(256, 255 + $count)], $slideIds);
    }

    public function test_the_file_does_not_claim_to_be_encrypted(): void
    {
        $this->open($this->section('one', 'Text'));

        $this->assertSame(0xE391C05F, $this->u32($this->currentUser, 12));
        $this->assertSame("\xF4\x03", substr($this->currentUser, 22, 2), 'docFileVersion');
    }

    public function test_the_document_describes_its_slides(): void
    {
        $this->open($this->section('one', 'Text'));
        [$atom] = $this->ofType(0x03E9);

        $this->assertSame(40, $atom['length']);
        $this->assertSame([5760, 4320], [$this->u32($this->stream, $atom['offset'] + 8), $this->u32($this->stream, $atom['offset'] + 12)]);

        // What [MS-PPT] 2.9.1 requires in the text settings of the document.
        [$environment] = $this->ofType(0x03F2);
        $children = array_values(array_filter($this->records, static fn (array $r): bool => $r['parent'] === $environment['offset']));
        $this->assertSame([0x0FC8, 0x07D5, 0x0FA9, 0x0FA3], array_column($children, 'type'));
    }

    /**
     * Shape identifiers are unique in the file and belong to the drawing
     * their cluster is assigned to, past the 1024 a cluster holds too.
     */
    public function test_shape_identifiers_follow_the_clusters_of_their_drawing(): void
    {
        $crowded = Section::make('crowded');
        for ($i = 0; $i < 1500; $i++) {
            $crowded->addText("Text {$i}");
        }

        $this->open($crowded, $this->section('two', 'After'));

        [$group] = $this->ofType(0xF006);
        $body = $group['offset'] + 8;
        $this->assertSame(intdiv($group['length'] - 16, 8), $this->u32($this->stream, $body + 4) - 1);

        $owners = [];
        for ($i = 1; $i < $this->u32($this->stream, $body + 4); $i++) {
            $owners[$i] = $this->u32($this->stream, $body + 16 + ($i - 1) * 8);
        }
        $this->assertSame([1 => 1, 2 => 2, 3 => 2, 4 => 3], $owners);

        $drawings = [];
        foreach ($this->records as $record) {
            if ($record['type'] === 0xF008) {
                $drawings[] = $record;
            }
        }
        $this->assertSame([1, 2, 3], array_column($drawings, 'instance'));

        $seen = [];
        $drawing = 0;
        foreach ($this->records as $record) {
            if ($record['type'] === 0xF008) {
                $drawing = $record['instance'];
            } elseif ($record['type'] === 0xF00A) {
                $id = $this->u32($this->stream, $record['offset'] + 8);
                $this->assertArrayNotHasKey($id, $seen);
                $this->assertSame($drawing, $owners[intdiv($id, 1024)]);
                $seen[$id] = true;
            }
        }
        $this->assertCount($this->u32($this->stream, $body + 8), $seen);
        $this->assertSame([2, 1502, 3], array_map(
            fn (array $r): int => $this->u32($this->stream, $r['offset'] + 8),
            $drawings,
        ));
    }

    public function test_every_block_with_text_is_written(): void
    {
        $section = Section::make('one');
        $section->addHeading('Release plan', 1);
        $section->addText("Annual\x0BReport\nEnd");
        $list = $section->addOrderedList(3);
        $list->addText('Third step');
        $section->addCodeBlock("composer install\ncomposer test");
        $section->addBlockquote()->addText('Quoted remark');
        $section->addTextZone()->addText('Zone text');
        $section->addText("Кириллица \x01 et Caf\xE9");
        $table = new Table();
        $table->addRowFromArray(['Name', 'Qty']);
        $table->addRowFromArray(['', '']);
        $cellList = new ListBlock();
        $cellList->addText('In a cell');
        $table->addRow((new TableRow())->addCell((new TableCell())->addElement($cellList)));
        $section->addElement($table);

        $this->open($section);

        $this->assertSame([
            'Release plan', "Annual\x0BReport\x0BEnd", '3. Third step', 'composer install', 'composer test',
            'Quoted remark', 'Zone text', "Кириллица  et Caf\u{FFFD}", 'Name | Qty', '• In a cell',
        ], $this->texts());
    }

    public function test_a_section_without_content_shows_its_name(): void
    {
        $this->open(Section::make('Appendix'), Section::make(''));

        $this->assertSame(['Appendix'], $this->texts());
        $this->assertCount(2, $this->ofType(self::SLIDE));
    }

    /**
     * Each text has a style run covering it and its paragraph mark.
     */
    public function test_text_styles_cover_the_whole_text(): void
    {
        $section = Section::make('one');
        $section->addHeading('Title', 1);
        $section->addText('Emoji 😀');

        $this->open($section);

        $styles = array_map(fn (array $r): string => substr($this->stream, $r['offset'] + 8, $r['length']), $this->ofType(0x0FA1));

        $this->assertSame([
            pack('V', 6) . "\0\0\0\0\0\0" . pack('V2', 6, 0x00020001) . pack('v2', 1, 32),
            pack('V', 9) . "\0\0\0\0\0\0" . pack('V2', 9, 0x00020000) . pack('v', 18),
        ], $styles);
    }

    public function test_texts_are_stacked_and_reduced_to_the_height_of_the_slide(): void
    {
        $short = $this->section('short', 'One line');
        $long = Section::make('long');
        for ($i = 1; $i <= 40; $i++) {
            $long->addText("Line {$i}");
        }

        $this->open($short, $long);

        $bottom = 0;
        foreach (array_slice($this->ofType(0xF010), 1) as $anchor) {
            /** @var array{1: int, 2: int, 3: int, 4: int} $rect top, left, right, bottom */
            $rect = unpack('v4', $this->stream, $anchor['offset'] + 8);
            $this->assertGreaterThanOrEqual($bottom, $rect[1]);
            $this->assertGreaterThan($rect[1], $rect[4]);
            $bottom = $rect[4];
        }
        $this->assertLessThanOrEqual(4320, $bottom, 'a slide is 4320 units high');
    }

    /**
     * Coordinates are 16-bit in the short form of an anchor. The long one
     * is no way out: LibreOffice reads its fields in another order and
     * draws the box over the slide.
     */
    public function test_a_box_far_below_the_slide_does_not_wrap_around(): void
    {
        $section = Section::make('one');
        for ($i = 0; $i < 1500; $i++) {
            $section->addText("Text {$i}");
        }

        $this->open($section);

        $previous = 0;
        foreach ($this->anchors() as [$top, $left, $right, $bottom]) {
            $this->assertSame([288, 5472], [$left, $right]);
            $this->assertGreaterThanOrEqual($previous, $top);
            $this->assertGreaterThan($top, $bottom);
            $previous = $top;
        }
        $this->assertGreaterThan(4320, $previous, 'the last box is still below the slide');
    }

    public function test_a_failed_write_is_reported(): void
    {
        $directory = sys_get_temp_dir() . '/paperdoc_ppt_dir_' . uniqid();
        mkdir($directory);

        try {
            (new PptRenderer())->save(Document::make('ppt', 'Deck'), $directory);
            $this->fail('A RendererException was expected.');
        } catch (RendererException $e) {
            $this->assertStringContainsString($directory, $e->getMessage());
        } finally {
            rmdir($directory);
        }
    }

    private function section(string $name, string $text): Section
    {
        $section = Section::make($name);
        $section->addText($text);

        return $section;
    }

    /* -------------------------------------------------------------
     | Reading
     |------------------------------------------------------------- */

    private function walk(int $position, int $end, ?int $parent): void
    {
        while ($position < $end) {
            $record = $this->header($position);
            $next = $position + 8 + $record['length'];

            if ($next > $end) {
                $this->fail("The record at {$position} goes past the end of the one around it.");
            }

            $record['parent'] = $parent;
            $this->records[] = $record;
            $this->offsets[$position] = true;

            if ($record['version'] === 0x0F) {
                $this->walk($position + 8, $next, $position);
            }

            $position = $next;
        }
    }

    /**
     * @return Rec
     */
    private function header(int $offset): array
    {
        $header = unpack('vversion/vtype', $this->stream, $offset) ?: ['version' => 0, 'type' => 0];

        return [
            'offset'   => $offset,
            'version'  => $header['version'] & 0x0F,
            'instance' => $header['version'] >> 4,
            'type'     => $header['type'],
            'length'   => $this->u32($this->stream, $offset + 4),
            'parent'   => null,
        ];
    }

    /**
     * @return Rec
     */
    private function recordAt(int $offset): array
    {
        $this->assertArrayHasKey($offset, $this->offsets, 'a position is that of a record');

        return $this->header($offset);
    }

    /**
     * @return list<Rec>
     */
    private function ofType(int $type): array
    {
        return array_values(array_filter($this->records, static fn (array $r): bool => $r['type'] === $type));
    }

    /**
     * @param Rec $directory
     *
     * @return array<int, int>
     */
    private function decodeDirectory(array $directory): array
    {
        $persist = [];
        $position = $directory['offset'] + 8;
        $end = $position + $directory['length'];

        while ($position < $end) {
            $entry = $this->u32($this->stream, $position);
            $position += 4;

            for ($i = 0; $i < $entry >> 20; $i++, $position += 4) {
                $persist[($entry & 0xFFFFF) + $i] = $this->u32($this->stream, $position);
            }
        }

        $this->assertSame($end, $position);

        return $persist;
    }

    /**
     * @return list<array{int, int, int, int}> top, left, right and bottom of each box, as signed 16-bit numbers
     */
    private function anchors(): array
    {
        $anchors = [];

        foreach ($this->ofType(0xF010) as $anchor) {
            $this->assertSame(8, $anchor['length']);
            $sides = [];

            foreach ([0, 2, 4, 6] as $position) {
                $side = (unpack('v', $this->stream, $anchor['offset'] + 8 + $position) ?: [1 => -1])[1];
                $sides[] = $side > 0x7FFF ? $side - 0x10000 : $side;
            }

            [$top, $left, $right, $bottom] = $sides;
            $anchors[] = [$top, $left, $right, $bottom];
        }

        return $anchors;
    }

    /**
     * @return list<string> texts of the slides, in stream order
     */
    private function texts(): array
    {
        $texts = [];

        foreach ($this->records as $record) {
            $data = substr($this->stream, $record['offset'] + 8, $record['length']);

            if ($record['type'] === 0x0FA8) {
                $texts[] = $data;
            } elseif ($record['type'] === 0x0FA0) {
                $texts[] = mb_convert_encoding($data, 'UTF-8', 'UTF-16LE');
            }
        }

        return $texts;
    }

    private function u32(string $data, int $offset): int
    {
        return (unpack('V', $data, $offset) ?: [1 => -1])[1];
    }
}
