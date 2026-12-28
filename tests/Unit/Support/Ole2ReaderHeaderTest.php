<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};

/**
 * The header of a compound file says how to read the rest: both sector
 * sizes of [MS-CFB] 2.2 are understood, and values that contradict the
 * file cost neither time nor memory.
 */
class Ole2ReaderHeaderTest extends TestCase
{
    private const ENDOFCHAIN = 0xFFFFFFFE;
    private const FREESECT = 0xFFFFFFFF;

    private const SECTOR_SHIFT = 30;
    private const MINI_SECTOR_SHIFT = 32;
    private const FAT_SECTORS = 44;
    private const FIRST_DIFAT_SECTOR = 68;
    private const DIFAT_SECTORS = 72;

    /**
     * @return iterable<string, array{int}>
     */
    public static function sectorShifts(): iterable
    {
        yield 'version 3, 512-byte sectors' => [9];
        yield 'version 4, 4096-byte sectors' => [12];
    }

    #[DataProvider('sectorShifts')]
    public function test_streams_are_read_for_both_sector_sizes(int $shift): void
    {
        $large = implode('', array_map(static fn (int $i): string => sprintf('%08d', $i), range(1, 1200)));
        $small = 'A stream below 4096 bytes lives in the mini-stream, whatever the sector size is.';

        $reader = new Ole2Reader($this->container($shift, $large, $small));

        $this->assertSame(['Large', 'Small'], $reader->getStreamNames());
        $this->assertSame(sha1($large), sha1($reader->getStream('Large')));
        $this->assertSame($small, $reader->getStream('Small'));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function impossibleShifts(): iterable
    {
        foreach ([0, 31, 40, 62, 63, 64, 0xFFFF] as $shift) {
            yield "sector shift {$shift}" => [self::SECTOR_SHIFT, $shift];
        }

        foreach ([0, 40, 63, 64, 0xFFFF] as $shift) {
            yield "mini-sector shift {$shift}" => [self::MINI_SECTOR_SHIFT, $shift];
        }
    }

    #[DataProvider('impossibleShifts')]
    public function test_impossible_sector_sizes_are_refused(int $field, int $shift): void
    {
        $bin = (new Ole2Writer())->addStream('Workbook', 'content')->build();

        $this->expectException(ParserException::class);
        new Ole2Reader(substr_replace($bin, pack('v', $shift), $field, 2));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function difatFillers(): iterable
    {
        // Listed FAT sectors used to pile up until memory ran out; free
        // slots cost nothing but the 2^32 iterations the header promises.
        yield 'every slot names a FAT sector' => [0];
        yield 'every slot is free' => [self::FREESECT];
    }

    #[DataProvider('difatFillers')]
    public function test_difat_sector_that_follows_itself_is_read_once(int $slot): void
    {
        $bin = (new Ole2Writer())->addStream('Workbook', 'content')->build();
        $difat = intdiv(strlen($bin), 512) - 1;
        $bin .= str_repeat(pack('V', $slot), 127) . pack('V', $difat);
        $bin = $this->patch($bin, [self::FIRST_DIFAT_SECTOR => $difat, self::DIFAT_SECTORS => self::FREESECT]);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $reader = new Ole2Reader($bin);

        // The FAT is complete without that sector: the file is readable.
        $this->assertSame('content', $reader->getStream('Workbook'));
        $this->assertLessThan(1_000_000, memory_get_peak_usage() - $before);
    }

    public function test_useless_difat_pointer_past_the_end_does_not_hide_the_content(): void
    {
        $bin = (new Ole2Writer())->addStream('Workbook', 'content')->build();
        $bin = $this->patch($bin, [self::FIRST_DIFAT_SECTOR => 5000, self::DIFAT_SECTORS => 1]);

        $this->assertSame('content', (new Ole2Reader($bin))->getStream('Workbook'));
    }

    public function test_file_whose_fat_cannot_be_completed_is_refused(): void
    {
        // 110 FAT sectors, the last one listed in a DIFAT sector that the
        // file does not contain: its streams would come back cut short.
        $bin = (new Ole2Writer())->addStream('Workbook', str_repeat('x', (109 * 128 - 109) * 512))->build();
        $this->assertSame(pack('V', 110), substr($bin, self::FAT_SECTORS, 4));

        $this->expectException(ParserException::class);
        new Ole2Reader($this->patch($bin, [self::FIRST_DIFAT_SECTOR => 0x00FFFFFF]));
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * @param array<int, int> $fields header fields (uint32) by offset
     */
    private function patch(string $bin, array $fields): string
    {
        foreach ($fields as $offset => $value) {
            $bin = substr_replace($bin, pack('V', $value), $offset, 4);
        }

        return $bin;
    }

    /**
     * Compound file laid out by hand: FAT in sector 0, directory in
     * sector 1, mini-FAT in sector 2, mini-stream in sector 3, then the
     * large stream. The header takes a whole sector, whose size is
     * 2^$shift — Ole2Writer only writes 512-byte sectors.
     */
    private function container(int $shift, string $large, string $small): string
    {
        $size = 1 << $shift;
        $largeSectors = (int) ceil(strlen($large) / $size);
        $miniSectors = (int) ceil(strlen($small) / 64);

        $fat = [0xFFFFFFFD, self::ENDOFCHAIN, self::ENDOFCHAIN, self::ENDOFCHAIN];

        for ($i = 0; $i < $largeSectors; $i++) {
            $fat[] = $i + 1 < $largeSectors ? 5 + $i : self::ENDOFCHAIN;
        }

        $miniFat = [];

        for ($i = 0; $i < $miniSectors; $i++) {
            $miniFat[] = $i + 1 < $miniSectors ? $i + 1 : self::ENDOFCHAIN;
        }

        $directory = $this->entry('Root Entry', 5, 3, $miniSectors * 64, 1)
            . $this->entry('Large', 2, 4, strlen($large), self::FREESECT, 2)
            . $this->entry('Small', 2, 0, strlen($small), self::FREESECT);

        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 16)
            . pack('v5', 0x3E, $shift === 12 ? 4 : 3, 0xFFFE, $shift, 6) . str_repeat("\x00", 6)
            . pack('V9', $shift === 12 ? 1 : 0, 1, 1, 0, 4096, 2, 1, self::ENDOFCHAIN, 0)
            . pack('V', 0) . str_repeat(pack('V', self::FREESECT), 108);

        return str_pad($header, $size, "\x00")
            . str_pad(pack('V*', ...$fat), $size, "\xFF")
            . str_pad($directory, $size, "\x00")
            . str_pad(pack('V*', ...$miniFat), $size, "\xFF")
            . str_pad($small, $size, "\x00")
            . str_pad($large, $largeSectors * $size, "\x00");
    }

    private function entry(string $name, int $type, int $start, int $size, int $child, int $right = self::FREESECT): string
    {
        $utf16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8') . "\x00\x00";

        return str_pad($utf16, 64, "\x00") . pack('v', strlen($utf16)) . chr($type) . "\x01"
            . pack('V3', self::FREESECT, $right, $child) . str_repeat("\x00", 36)
            . pack('V3', $start, $size, 0);
    }
}
