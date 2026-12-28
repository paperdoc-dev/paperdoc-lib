<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\PptParser;
use Paperdoc\Renderers\PptRenderer;
use Paperdoc\Support\Ole2\Ole2Writer;
use Paperdoc\Tests\Support\BuildsPptStreams;

/**
 * One section per slide, in the order of the presentation, holding the
 * text of that slide and nothing else.
 */
class PptParserSlidesTest extends TestCase
{
    use BuildsPptStreams;

    /** The layout LibreOffice writes: every text is in its slide. */
    public function test_text_boxes_are_read_slide_by_slide(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257)),
            2 => $this->pptMaster(),
            3 => $this->pptSlide($this->pptShape($this->pptText('First title')) . $this->pptShape($this->pptText("Привет"))),
            4 => $this->pptSlide($this->pptShape($this->pptText('Second title'))),
            // Notes page: its placeholders are not on the slide.
            5 => $this->pptContainer(0x03F0, $this->pptDrawing($this->pptShape($this->pptText('*')))),
        ]);

        $this->assertSame(
            ['slide-1' => ['First title', 'Привет'], 'slide-2' => ['Second title']],
            $this->parsePpt($path),
        );
    }

    /**
     * The layout PowerPoint writes: the text of the placeholders is in the
     * document, and the shapes of the slide refer to it by rank.
     */
    public function test_placeholder_texts_take_the_place_of_the_shape_showing_them(): void
    {
        $reference = fn (int $rank): string => $this->pptShape($this->pptAtom(0x0F9E, pack('V', $rank)));
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument(
                $this->pptSlidePersist(3, 256) . $this->pptText('Title', 0) . $this->pptAtom(0x0F9F, pack('V', 1))
                . $this->pptText("Point 1\rPoint 2", 1) . $this->pptText('Not shown by any shape', 1)
                . $this->pptSlidePersist(4, 257) . $this->pptText('Other title', 0),
            ),
            2 => $this->pptMaster(),
            3 => $this->pptSlide($reference(0) . $this->pptShape($this->pptText('Text box')) . $reference(1) . $reference(2) . $reference(2)),
            4 => $this->pptSlide($reference(0)),
        ]);

        $this->assertSame([
            'slide-1' => ['Not shown by any shape', 'Title', 'Text box', "Point 1\nPoint 2"],
            'slide-2' => ['Other title'],
        ], $this->parsePpt($path));
    }

    public function test_slides_follow_the_order_of_the_presentation_not_of_the_file(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            4 => $this->pptSlide($this->pptShape($this->pptText('Second'))),
            3 => $this->pptSlide($this->pptShape($this->pptText('First'))),
            1 => $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257)),
        ]);

        $this->assertSame(['slide-1' => ['First'], 'slide-2' => ['Second']], $this->parsePpt($path));
    }

    /**
     * A quick save appends the objects that changed and a new directory;
     * the former versions stay in the file.
     */
    public function test_only_the_last_version_of_a_slide_is_read(): void
    {
        $stream = '';
        $append = static function (string $record) use (&$stream): int {
            $offset = strlen($stream);
            $stream .= $record;

            return $offset;
        };

        $offsets = [
            1 => $append($this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257))),
            3 => $append($this->pptSlide($this->pptShape($this->pptText('Draft')))),
            4 => $append($this->pptSlide($this->pptShape($this->pptText('Unchanged')))),
        ];
        [$records, $firstEdit] = $this->pptEdit(strlen($stream), $offsets);
        $append($records);

        $changed = [
            1 => $append($this->pptDocument($this->pptSlidePersist(4, 257) . $this->pptSlidePersist(3, 256))),
            3 => $append($this->pptSlide($this->pptShape($this->pptText('Final')))),
        ];
        [$records, $lastEdit] = $this->pptEdit(strlen($stream), $changed, $firstEdit);
        $append($records);

        $path = $this->pptPath();
        $this->writePptStream($path, $stream, $lastEdit);

        $this->assertSame(['slide-1' => ['Unchanged'], 'slide-2' => ['Final']], $this->parsePpt($path));
    }

    /**
     * Without a usable directory, slides and their containers are matched
     * by rank.
     */
    public function test_a_file_without_a_directory_is_read_in_stream_order(): void
    {
        $path = $this->pptPath();
        $this->writePptStream($path, $this->pptMaster()
            . $this->pptSlide($this->pptShape($this->pptText('Box 1')))
            . $this->pptSlide($this->pptShape($this->pptText('Box 2')))
            . $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptText('Title 1', 0) . $this->pptSlidePersist(4, 257)));

        $this->assertSame(['slide-1' => ['Title 1', 'Box 1'], 'slide-2' => ['Box 2']], $this->parsePpt($path));
    }

    /**
     * What this library wrote up to 1.1.5: no slide container, a user edit
     * at a wrong position and an unusable directory.
     */
    public function test_files_written_by_earlier_versions_are_split_into_slides(): void
    {
        $list = '';
        foreach ([1, 2, 3] as $i) {
            $list .= $this->pptAtom(0x03F3, pack('V5', $i, 4, $i - 1, $i, 0))
                . $this->pptText("Title {$i}", 0) . $this->pptText("Body {$i}", 1);
        }
        $document = $this->pptContainer(0x03E8, $this->pptAtom(0x03E9, str_repeat("\0", 32)) . $this->pptContainer(0x0FF0, $list));
        $directory = $this->pptAtom(0x1772, pack('V4', 3 | (1 << 20), 0, 0, 0));
        $edit = $this->pptAtom(0x0FF5, pack('V2', 0, 0x03000003) . pack('V4', 0, strlen($document . $directory) - 20, 1, 3) . "\0\0\0\0");
        $path = $this->pptPath();
        $this->writePptStream($path, $document . $directory . $edit);

        $this->assertSame([
            'slide-1' => ['Title 1', 'Body 1'], 'slide-2' => ['Title 2', 'Body 2'], 'slide-3' => ['Title 3', 'Body 3'],
        ], $this->parsePpt($path));
    }

    public function test_the_slides_the_renderer_writes_come_back(): void
    {
        $document = Document::make('ppt', 'Deck');
        $expected = [];
        for ($i = 1; $i <= 3; $i++) {
            $section = Section::make("slide-{$i}");
            $section->addHeading("Title {$i}", 1);
            $section->addText("Point {$i}");
            $section->addText("Две\nстроки");
            $document->addSection($section);
            $expected["slide-{$i}"] = ["Title {$i}", "Point {$i}", "Две\nстроки"];
        }

        $path = $this->pptPath();
        (new PptRenderer())->save($document, $path);

        $this->assertSame($expected, $this->parsePpt($path));
    }

    public function test_a_line_break_keeps_the_words_apart(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument($this->pptSlidePersist(3, 256)),
            3 => $this->pptSlide($this->pptShape($this->pptText("Annual\x0BReport"))),
        ]);

        $this->assertSame(['slide-1' => ["Annual\nReport"]], $this->parsePpt($path));
    }

    /**
     * Slides keep their number when one of them has no text.
     */
    public function test_a_slide_without_text_is_counted(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257)),
            3 => $this->pptSlide(''),
            4 => $this->pptSlide($this->pptShape($this->pptText('Text'))),
        ]);

        $this->assertSame(['slide-2' => ['Text']], $this->parsePpt($path));
    }

    /* -------------------------------------------------------------
     | Damaged and hostile files
     |------------------------------------------------------------- */

    public function test_a_loop_of_user_edits_ends(): void
    {
        $stream = $this->pptDocument($this->pptSlidePersist(3, 256));
        $slide = strlen($stream);
        $stream .= $this->pptSlide($this->pptShape($this->pptText('Text')));
        [$records, $edit] = $this->pptEdit(strlen($stream), [1 => 0, 3 => $slide]);
        // The previous edit is this very one.
        $stream .= substr_replace($records, pack('V', $edit), -28 + 8, 4);

        $path = $this->pptPath();
        $this->writePptStream($path, $stream, $edit);

        $this->assertSame(['slide-1' => ['Text']], $this->parsePpt($path));
    }

    /**
     * 20 bytes per entry must not be enough to have a slide read again.
     */
    public function test_a_slide_is_read_once_however_often_it_is_listed(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument(str_repeat($this->pptSlidePersist(3, 256), 50)),
            3 => $this->pptSlide($this->pptShape($this->pptText('Text'))),
        ]);

        $this->assertSame(['slide-1' => ['Text']], $this->parsePpt($path));
    }

    public function test_records_nested_without_end_are_read_in_linear_time(): void
    {
        $nested = $this->pptText('Deep');
        $headers = '';
        for ($i = 100000; $i > 0; $i--) {
            $headers .= pack('v2V', 0x0F, 0xF003, $i * 8 - 8 + strlen($nested));
        }

        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument($this->pptSlidePersist(3, 256)),
            3 => $this->pptSlide($headers . $nested),
        ]);

        $start = microtime(true);
        $this->assertSame(['slide-1' => ['Deep']], $this->parsePpt($path));
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lengths(): iterable
    {
        yield 'past the end of the file' => [pack('V', 0x7FFFFFFF)];
        yield 'negative' => [pack('V', 0xFFFFFFFF)];
        yield 'zero' => [pack('V', 0)];
    }

    #[DataProvider('lengths')]
    public function test_a_wrong_length_does_not_cost_the_other_slides(string $length): void
    {
        $damaged = $this->pptSlide($this->pptShape($this->pptText('Damaged')));
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257)),
            4 => $this->pptSlide($this->pptShape($this->pptText('Intact'))),
            3 => substr_replace($damaged, $length, 4, 4),
        ]);

        $this->assertSame(['Intact'], $this->parsePpt($path)['slide-2'] ?? null);
    }

    public function test_a_file_that_is_not_a_presentation_is_reported(): void
    {
        $path = $this->pptPath();
        file_put_contents($path, (new Ole2Writer())->addStream('WordDocument', str_repeat('x', 5000))->build());

        try {
            $this->expectException(ParserException::class);
            (new PptParser())->parse($path);
        } finally {
            unlink($path);
        }
    }

    public function test_a_stream_without_any_presentation_record_gives_no_slide(): void
    {
        $path = $this->pptPath();
        $this->writePptStream($path, str_repeat("\x9C\x51\xE7", 2000));

        $this->assertSame([], $this->parsePpt($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function currentUserStreams(): iterable
    {
        yield 'empty' => [''];
        yield 'cut in the header' => ["\0\0\xF6\x0F"];
        yield 'cut in the offset' => [str_repeat("\0", 18)];
        yield 'offset past the end' => [str_repeat("\xFF", 40)];
    }

    /**
     * The last user edit of the stream stands in for the damaged pointer.
     */
    #[DataProvider('currentUserStreams')]
    public function test_a_damaged_current_user_stream_does_not_cost_the_slides(string $currentUser): void
    {
        $stream = '';
        $offsets = [];
        // The slides are stored in reverse order: only the directory knows.
        foreach ([4 => 'Second', 3 => 'First'] as $id => $text) {
            $offsets[$id] = strlen($stream);
            $stream .= $this->pptSlide($this->pptShape($this->pptText($text)));
        }
        $offsets[1] = strlen($stream);
        $stream .= $this->pptDocument($this->pptSlidePersist(3, 256) . $this->pptSlidePersist(4, 257));
        ksort($offsets);
        $stream .= $this->pptEdit(strlen($stream), $offsets)[0];

        $path = $this->pptPath();
        file_put_contents($path, (new Ole2Writer())
            ->addStream('PowerPoint Document', $stream)
            ->addStream('Current User', $currentUser)
            ->build());

        $this->assertSame(['slide-1' => ['First'], 'slide-2' => ['Second']], $this->parsePpt($path));
    }

    /**
     * A deleted slide stays in the file until it is saved in full; the
     * list of the document no longer mentions it.
     */
    public function test_a_deleted_slide_is_not_read(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [
            1 => $this->pptDocument(''),
            3 => $this->pptSlide($this->pptShape($this->pptText('Deleted'))),
        ]);

        $this->assertSame([], $this->parsePpt($path));
    }

    public function test_slides_are_read_without_their_document(): void
    {
        $path = $this->pptPath();
        $this->writePptStream($path, $this->pptMaster()
            . $this->pptSlide($this->pptShape($this->pptText('One')))
            . $this->pptSlide($this->pptShape($this->pptText('Two'))));

        $this->assertSame(['slide-1' => ['One'], 'slide-2' => ['Two']], $this->parsePpt($path));
    }

    public function test_texts_outside_of_any_slide_are_the_last_resort(): void
    {
        $path = $this->pptPath();
        $this->writePptStream($path, $this->pptMaster() . $this->pptText('Loose text') . $this->pptTags());

        $this->assertSame(['slide-1' => ['Loose text']], $this->parsePpt($path));
    }

    public function test_a_presentation_without_slides_is_empty(): void
    {
        $path = $this->pptPath();
        $this->writePpt($path, [1 => $this->pptDocument(''), 2 => $this->pptMaster()]);

        $this->assertSame([], $this->parsePpt($path));
    }
}
