<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Paragraph;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\DocParser;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};
use Paperdoc\Tests\Support\BuildsWordDocuments;

/**
 * An embedded object is a storage of its own whose streams bear the same
 * names as those of a whole file. [MS-CFB] gives the directory entries no
 * order: only the tree tells which stream belongs to the file itself.
 */
class Ole2EmbeddedStreamsTest extends TestCase
{
    use BuildsWordDocuments;

    private const NONE = 0xFFFFFFFF;

    private ?string $path = null;

    protected function tearDown(): void
    {
        if ($this->path !== null && is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function test_stream_of_the_file_comes_before_the_one_of_an_embedded_object(): void
    {
        $reader = new Ole2Reader($this->container([
            ['Root Entry', 5, 'child' => 4],
            ['Same', 2, 'content' => 'from the embedded object'],
            ['Nested', 2, 'content' => 'only in the object', 'left' => 1],
            ['Object', 1, 'child' => 2],
            ['Alone', 2, 'content' => 'only in the file', 'left' => 5, 'right' => 3],
            ['Same', 2, 'content' => 'from the file'],
        ]));

        $this->assertSame('from the file', $reader->getStream('Same'));
        $this->assertSame('from the file', $reader->getStream('SAME'));
        $this->assertSame('only in the file', $reader->getStream('Alone'));
        $this->assertSame(['Same', 'Nested', 'Alone', 'Same'], $reader->getStreamNames());

        // A name that only an embedded object uses stays readable, and can
        // be told apart.
        $this->assertTrue($reader->hasStream('Nested'));
        $this->assertFalse($reader->hasStream('Nested', false));
        $this->assertSame('only in the object', $reader->getStream('Nested'));
        $this->assertTrue($reader->hasStream('Same', false));
        $this->assertFalse($reader->hasStream('Missing', false));
    }

    public function test_entries_the_tree_does_not_reach_are_found_by_name(): void
    {
        $reader = new Ole2Reader($this->container([
            ['Root Entry', 5],
            ['Lost', 2, 'content' => 'no link leads here'],
        ]));

        $this->assertTrue($reader->hasStream('Lost', false));
        $this->assertSame('no link leads here', $reader->getStream('Lost'));
    }

    public function test_links_that_loop_or_lead_nowhere_are_ignored(): void
    {
        $reader = new Ole2Reader($this->container([
            ['Root Entry', 5, 'child' => 1, 'left' => 0, 'right' => 0],
            ['A', 2, 'content' => 'a', 'left' => 2, 'right' => 1],
            ['B', 2, 'content' => 'b', 'left' => 1, 'right' => 0],
            ['Object', 1, 'child' => 3, 'left' => 999, 'right' => 1],
        ]));

        $this->assertSame(['a', 'b'], [$reader->getStream('A'), $reader->getStream('B')]);
        $this->assertTrue($reader->hasStream('A', false));
    }

    public function test_embedded_document_does_not_replace_the_text_of_the_host(): void
    {
        $host = new Ole2Reader($this->buildWordDocument([["Body of the host.\r", true]]));
        $object = new Ole2Reader($this->buildWordDocument([["Text of the embedded object.\r", true]]));

        $bin = $this->container([
            ['Root Entry', 5, 'child' => 5],
            ['1Table', 2, 'content' => $object->getStream('1Table'), 'right' => 2],
            ['WordDocument', 2, 'content' => $object->getStream('WordDocument')],
            ['_1234', 1, 'child' => 1],
            ['ObjectPool', 1, 'child' => 3],
            ['1Table', 2, 'content' => $host->getStream('1Table'), 'left' => 4, 'right' => 6],
            ['WordDocument', 2, 'content' => $host->getStream('WordDocument')],
        ]);

        $this->assertSame(['Body of the host.'], $this->parseDoc($bin));
    }

    public function test_embedded_document_does_not_make_the_file_a_word_document(): void
    {
        // A workbook, renamed to .doc, that contains a Word object.
        $object = new Ole2Reader($this->buildWordDocument([["Text of the embedded object.\r", true]]));

        $bin = $this->container([
            ['Root Entry', 5, 'child' => 1],
            ['Workbook', 2, 'content' => 'cells', 'right' => 2],
            ['MBD0001', 1, 'child' => 3],
            ['1Table', 2, 'content' => $object->getStream('1Table'), 'right' => 4],
            ['WordDocument', 2, 'content' => $object->getStream('WordDocument')],
        ]);

        $this->expectException(ParserException::class);
        $this->parseDoc($bin);
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /** @return list<string> */
    private function parseDoc(string $bin): array
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_ole2_embedded_' . uniqid() . '.doc';
        file_put_contents($this->path, $bin);
        $texts = [];

        foreach ((new DocParser())->parse($this->path)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $this->assertInstanceOf(Paragraph::class, $element);
                $texts[] = $element->getPlainText();
            }
        }

        return $texts;
    }

    /**
     * A compound file with the given directory, entry by entry. Ole2Writer
     * stores the content — it has no storages — and the directory entries
     * are then rewritten: same streams, other names, types and links.
     *
     * @param list<array{0: string, 1: int, content?: string, left?: int, right?: int, child?: int}> $entries
     */
    private function container(array $entries): string
    {
        $writer = new Ole2Writer();

        foreach ($entries as $id => $entry) {
            if ($id > 0) {
                $writer->addStream("s{$id}", $entry['content'] ?? '');
            }
        }

        $bin = $writer->build();

        foreach ($entries as $id => $entry) {
            $name = mb_convert_encoding($id === 0 ? 'Root Entry' : "s{$id}", 'UTF-16LE', 'UTF-8');
            $offset = strpos($bin, str_pad($name, 64, "\x00") . pack('v', strlen($name) + 2));
            $this->assertIsInt($offset);

            $newName = mb_convert_encoding($entry[0], 'UTF-16LE', 'UTF-8');
            $links = pack('V3', $entry['left'] ?? self::NONE, $entry['right'] ?? self::NONE, $entry['child'] ?? self::NONE);
            $bin = substr_replace(
                $bin,
                str_pad($newName, 64, "\x00") . pack('v', strlen($newName) + 2) . chr($entry[1]) . "\x01" . $links,
                $offset,
                80,
            );
        }

        return $bin;
    }
}
