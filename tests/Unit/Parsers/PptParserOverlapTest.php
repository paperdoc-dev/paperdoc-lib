<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\BuildsPptStreams;

/**
 * The objects of a valid presentation do not overlap. In a hostile one,
 * lengths that reach into the next objects would have the same bytes read
 * once per object: the work has to stay in proportion to the file.
 */
class PptParserOverlapTest extends TestCase
{
    use BuildsPptStreams;

    /**
     * Every slide starts at an offset of its own and claims all that
     * follows, the text of the last one included.
     */
    public function test_slides_nested_in_each_other_do_not_repeat_their_text(): void
    {
        $slides = 50;
        $texts = 40;
        $tail = str_repeat($this->pptText('x'), $texts);

        $stream = '';
        $offsets = [];
        $list = '';
        for ($i = 0; $i < $slides; $i++) {
            $offsets[$i + 3] = strlen($stream);
            $list .= $this->pptSlidePersist($i + 3, 256 + $i);
            $rest = ($slides - $i - 1) * 16 + strlen($tail);
            $stream .= pack('v2V', 0x0F, 0x03EE, $rest + 8) . pack('v2V', 0x0F, 0x040C, $rest);
        }
        $stream .= $tail;

        $offsets[1] = strlen($stream);
        $stream .= $this->pptDocument($list);
        [$records, $edit] = $this->pptEdit(strlen($stream), $offsets);
        $path = $this->pptPath();
        $this->writePptStream($path, $stream . $records, $edit);

        $this->assertSame(["slide-{$slides}" => array_fill(0, $texts, 'x')], $this->parsePpt($path));
    }

    /**
     * A slide whose length was damaged claims the slides stored after it;
     * they are still theirs to show.
     */
    public function test_a_slide_that_claims_the_next_ones_does_not_take_their_text(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument($this->pptSlidePersist(5, 256) . $this->pptSlidePersist(3, 257) . $this->pptSlidePersist(4, 258)),
            3 => substr_replace($this->pptSlide($this->pptShape($this->pptText('Damaged'))), pack('V', 0x7FFFFFFF), 4, 4),
            4 => $this->pptSlide($this->pptShape($this->pptText('Next'))),
            5 => $this->pptSlide($this->pptShape($this->pptText('Last'))),
        ]);

        $this->assertSame(
            ['slide-1' => ['Last'], 'slide-2' => ['Damaged'], 'slide-3' => ['Next']],
            $this->parsePpt($path),
        );
    }

    /**
     * Each user edit leads to a directory of its own, whose length covers
     * the entries they all share. Reading them for each directory takes
     * the better part of a minute.
     */
    public function test_directories_sharing_their_entries_are_read_in_linear_time(): void
    {
        $directories = 4000;
        $stream = $this->pptDocument($this->pptSlidePersist(3, 256));
        $slide = strlen($stream);
        $stream .= $this->pptSlide($this->pptShape($this->pptText('Text')));

        $shared = pack('V2', 1 | (1 << 20), 0) . pack('V2', 3 | (1 << 20), $slide)
            . str_repeat(pack('V2', 9 | (1 << 20), 0), 60000);
        $offsets = [];
        for ($i = $directories - 1; $i >= 0; $i--) {
            $offsets[] = strlen($stream);
            $stream .= pack('v2V', 0, 0x1772, $i * 8 + strlen($shared));
        }
        $stream .= $shared;

        // The newest edit leads to the last directory, the one that holds
        // the entries and nothing else.
        $edit = 0;
        foreach ($offsets as $offset) {
            $position = strlen($stream);
            $stream .= $this->pptAtom(0x0FF5, pack('V', 256) . "\0\0\0\3" . pack('V5', $edit, $offset, 1, 10, 1));
            $edit = $position;
        }

        $path = $this->pptPath();
        $this->writePptStream($path, $stream, $edit);

        $start = microtime(true);
        $this->assertSame(['slide-1' => ['Text']], $this->parsePpt($path));
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    /**
     * A directory whose length was damaged does not cost the older ones,
     * which are stored before it.
     */
    public function test_a_directory_longer_than_the_file_leaves_the_older_ones_readable(): void
    {
        $stream = $this->pptSlide($this->pptShape($this->pptText('Draft')));
        $kept = strlen($stream);
        $stream .= $this->pptSlide($this->pptShape($this->pptText('Unchanged')));
        $document = strlen($stream);
        $stream .= $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257));
        [$records, $firstEdit] = $this->pptEdit(strlen($stream), [1 => $document, 3 => 0, 4 => $kept]);
        $stream .= $records;

        $changed = strlen($stream);
        $stream .= $this->pptSlide($this->pptShape($this->pptText('Final')));
        [$records, $lastEdit] = $this->pptEdit(strlen($stream), [3 => $changed], $firstEdit);
        $stream .= substr_replace($records, pack('V', 0x7FFFFFFF), 4, 4);

        $path = $this->pptPath();
        $this->writePptStream($path, $stream, $lastEdit);

        $this->assertSame(['slide-1' => ['Final'], 'slide-2' => ['Unchanged']], $this->parsePpt($path));
    }
}
