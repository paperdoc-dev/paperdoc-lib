<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\ToUnicodeCMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ToUnicodeCMapTest extends TestCase
{
    public function test_single_codes(): void
    {
        $cmap = $this->parse("2 beginbfchar\n<01> <0048>\n<02> <00660066>\nendbfchar");

        $this->assertSame('H', $cmap->text(1));
        $this->assertSame('ff', $cmap->text(2));
        $this->assertNull($cmap->text(3));
    }

    public function test_a_code_is_a_value_whatever_the_digits_it_is_written_with(): void
    {
        // gropdf spells the one-byte codes of its Type 1 fonts on four digits.
        $cmap = $this->parse("beginbfchar <008b> <00660069> <41> <0041> endbfchar");

        $this->assertSame('fi', $cmap->text(0x8B));
        $this->assertSame('A', $cmap->text(0x41));
        $this->assertSame([2, 1], $cmap->codeLengths());
    }

    public function test_range_counts_from_its_first_code(): void
    {
        $cmap = $this->parse('beginbfrange <0010> <0012> <0041> <0020> <0021> [<0058> <0059005A>] endbfrange');

        $this->assertSame(['A', 'B', 'C', null], array_map($cmap->text(...), [0x10, 0x11, 0x12, 0x13]));
        $this->assertSame(['X', 'YZ'], array_map($cmap->text(...), [0x20, 0x21]));
    }

    public function test_only_the_last_unit_of_a_long_destination_is_incremented(): void
    {
        // Five UTF-16 units and more do not fit in an integer.
        $cmap = $this->parse(
            'beginbfrange <01> <02> <00660066006900780079> <03> <04> <D83DDC68200DD83DDC69> endbfrange',
        );

        $this->assertSame('ffixy', $cmap->text(1));
        $this->assertSame('ffixz', $cmap->text(2));
        $this->assertSame("\u{1F468}\u{200D}\u{1F469}", $cmap->text(3));
        $this->assertSame("\u{1F468}\u{200D}\u{1F46A}", $cmap->text(4));
    }

    public function test_code_points_that_are_no_characters_are_dropped(): void
    {
        $cmap = $this->parse('beginbfrange <0000> <FFFF> <0000> endbfrange');

        $this->assertSame('é', $cmap->text(0xE9));
        $this->assertSame('', $cmap->text(0));
        $this->assertSame('', $cmap->text(0xD800));
        $this->assertSame('', $cmap->text(0xFFFF));
        $this->assertNull($cmap->text(0x10000));
    }

    #[DataProvider('layouts')]
    public function test_white_space_carries_no_meaning(string $separator): void
    {
        $cmap = $this->parse(implode($separator, ['2 beginbfchar', '<00 01>', '<0048>', '<0002>', '<00 69>', 'endbfchar']));

        $this->assertSame('Hi', $cmap->text(1) . $cmap->text(2));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function layouts(): array
    {
        return ['line feeds' => ["\n"], 'carriage returns' => ["\r"], 'one line' => [' '], 'tabs' => ["\t"]];
    }

    public function test_damaged_bounds_cost_neither_time_nor_memory(): void
    {
        $before = memory_get_usage();
        $cmap = $this->parse(
            'beginbfrange <00> <2147483648F> <0000> <0000> <FFFFFFFF> <0041>'
            . ' <FFFFFFFFFFFFFFFFFFFF> <FFFFFFFFFFFFFFFFFFFFFF> <0041> <09> <01> <0041> endbfrange',
        );

        $this->assertSame('B', $cmap->text(1));
        $this->assertLessThan(200_000, memory_get_usage() - $before);
    }

    public function test_repeated_ranges_are_read_within_a_budget(): void
    {
        $cmap = $this->parse('beginbfrange ' . str_repeat('<0000> <FFFF> <0000> ', 1000) . 'endbfrange', 100);

        $this->assertSame(100, $cmap->entryCount());
        $this->assertSame('A', $cmap->text(0x41));
    }

    public function test_later_of_two_equal_ranges_wins(): void
    {
        $cmap = $this->parse('beginbfrange <00> <FF> <0000> <00> <FF> <0100> endbfrange');

        $this->assertSame("\u{141}", $cmap->text(0x41));
    }

    public function test_code_inside_a_wide_range_with_a_narrow_one_before_it(): void
    {
        $cmap = $this->parse('beginbfrange <0000> <FFFF> <0000> <0010> <0012> <0061> endbfrange');

        $this->assertSame('b', $cmap->text(0x11));
        $this->assertSame('A', $cmap->text(0x41));
    }

    public function test_lengths_told_apart_by_the_codespace_ranges(): void
    {
        $cmap = $this->parse(
            'begincodespacerange <00> <80> <8140> <9FFC> endcodespacerange beginbfchar <41> <0041> <8140> <3042> endbfchar',
        );

        $this->assertTrue($cmap->hasMixedCodespaces());
        $this->assertSame(1, $cmap->codeLengthAt("\x41\x81\x40", 0));
        $this->assertSame(2, $cmap->codeLengthAt("\x41\x81\x40", 1));
        $this->assertNull($cmap->codeLengthAt("\x41\x81", 1));
        $this->assertNull($cmap->codeLengthAt("\x81\x20", 0));
    }

    public function test_overlapping_codespace_ranges_tell_nothing(): void
    {
        $cmap = $this->parse(
            'begincodespacerange <00> <FF> <0000> <FFFF> endcodespacerange beginbfchar <0041> <0041> endbfchar',
        );

        $this->assertFalse($cmap->hasMixedCodespaces());
    }

    #[DataProvider('emptyStreams')]
    public function test_stream_without_a_mapping(string $stream): void
    {
        $this->assertNull(ToUnicodeCMap::parse($stream));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emptyStreams(): array
    {
        return [
            'nothing' => [''],
            'no block' => ['begincodespacerange <00> <FF> endcodespacerange'],
            'empty block' => ['0 beginbfchar endbfchar'],
            'block without an end' => ['beginbfchar <01> <0041>'],
            'names instead of strings' => ['beginbfrange <01> <02> /space endbfrange'],
        ];
    }

    private function parse(string $stream, int $maxEntries = ToUnicodeCMap::MAX_ENTRIES): ToUnicodeCMap
    {
        $cmap = ToUnicodeCMap::parse($stream, $maxEntries);
        $this->assertNotNull($cmap);

        return $cmap;
    }
}
