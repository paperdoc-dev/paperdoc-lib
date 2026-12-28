<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};

/**
 * Structured storage implementations locate a stream by walking the
 * directory as a binary tree ordered by name — length first, then
 * upper-cased characters ([MS-CFB] 2.6.4). Ole2Reader scans it linearly
 * and cannot tell whether the tree is right, so it is walked here.
 */
class Ole2DirectoryTreeTest extends TestCase
{
    private const NOSTREAM = 0xFFFFFFFF;
    private const RED = 0;

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function streamNames(): iterable
    {
        yield 'no stream' => [[]];
        yield 'one stream' => [['Workbook']];
        yield 'DocRenderer' => [['WordDocument', '0Table']];
        yield 'PptRenderer' => [['PowerPoint Document', 'Current User']];
        yield 'same length, case ignored' => [['b', 'A', 'C']];
        yield 'word document' => [[
            'WordDocument', "\x05SummaryInformation", '1Table', 'Data', "\x01CompObj", "\x05DocumentSummaryInformation",
        ]];
        yield 'forty streams' => [array_map(static fn (int $i): string => str_repeat('s', $i % 5) . $i, range(1, 40))];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('streamNames')]
    public function test_every_stream_is_reachable_through_the_tree(array $names): void
    {
        $writer = new Ole2Writer();

        foreach ($names as $name) {
            $writer->addStream($name, "content of {$name}");
        }

        $bin = $writer->build();
        $entries = $this->directory($bin);

        foreach ($names as $name) {
            $this->assertSame($name, $this->lookup($entries, $name));
        }

        $this->assertNull($this->lookup($entries, 'Missing'));
        $this->assertSame($names, (new Ole2Reader($bin))->getStreamNames(), 'the entries keep the insertion order');

        if ($names !== []) {
            $this->assertNotSame(self::RED, $entries[$entries[0]['child']]['color'], 'black root');
            $this->blackHeight($entries, $entries[0]['child'], false);
        }
    }

    public function test_free_directory_entries_point_to_nothing(): void
    {
        // Root and 2 streams: the 4th entry of the directory sector is free.
        $bin = (new Ole2Writer())->addStream('WordDocument', 'a')->addStream('0Table', 'b')->build();
        $entries = $this->directory($bin);

        $this->assertCount(4, $entries);
        $this->assertSame(0, $entries[3]['type']);
        $this->assertSame(
            [self::NOSTREAM, self::NOSTREAM, self::NOSTREAM],
            [$entries[3]['left'], $entries[3]['right'], $entries[3]['child']],
        );
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * @return list<array{name: string, type: int, color: int, left: int, right: int, child: int}>
     */
    private function directory(string $bin): array
    {
        $entries = [];

        // The writer puts the directory in consecutive sectors, before
        // the FAT; its end is the ENDOFCHAIN of its chain.
        $sector = $this->uint32($bin, 48);
        $fat = 512 + $this->uint32($bin, 76) * 512;

        while ($sector < 0xFFFFFFFC) {
            foreach (str_split(substr($bin, 512 + $sector * 512, 512), 128) as $raw) {
                $length = ord($raw[64]) | ord($raw[65]) << 8;

                $entries[] = [
                    'name'  => mb_convert_encoding(substr($raw, 0, max(0, $length - 2)), 'UTF-8', 'UTF-16LE'),
                    'type'  => ord($raw[66]),
                    'color' => ord($raw[67]),
                    'left'  => $this->uint32($raw, 68),
                    'right' => $this->uint32($raw, 72),
                    'child' => $this->uint32($raw, 76),
                ];
            }

            $sector = $this->uint32($bin, $fat + $sector * 4);
        }

        return $entries;
    }

    /**
     * @param list<array{name: string, type: int, color: int, left: int, right: int, child: int}> $entries
     */
    private function lookup(array $entries, string $name): ?string
    {
        $id = $entries[0]['child'];

        while ($id !== self::NOSTREAM) {
            $entry = $entries[$id];
            $order = strlen($name) <=> strlen($entry['name']);

            if ($order === 0) {
                $order = strcmp(strtoupper($name), strtoupper($entry['name']));
            }

            if ($order === 0) {
                return $entry['name'];
            }

            $id = $order < 0 ? $entry['left'] : $entry['right'];
        }

        return null;
    }

    /**
     * A valid red-black tree has no two consecutive red nodes and the same
     * number of black nodes on every path ([MS-CFB] 2.6.4).
     *
     * @param list<array{name: string, type: int, color: int, left: int, right: int, child: int}> $entries
     */
    private function blackHeight(array $entries, int $id, bool $parentIsRed): int
    {
        if ($id === self::NOSTREAM) {
            return 0;
        }

        $isRed = $entries[$id]['color'] === self::RED;
        $this->assertFalse($isRed && $parentIsRed, 'two consecutive red nodes');

        $left = $this->blackHeight($entries, $entries[$id]['left'], $isRed);
        $this->assertSame($left, $this->blackHeight($entries, $entries[$id]['right'], $isRed), 'black height');

        return $left + ($isRed ? 0 : 1);
    }

    private function uint32(string $data, int $offset): int
    {
        $value = unpack('V', $data, $offset);
        $this->assertIsArray($value);
        $this->assertIsInt($value[1]);

        return $value[1];
    }
}
