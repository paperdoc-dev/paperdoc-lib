<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};

/**
 * The header lists 109 FAT sectors, enough for 7 143 424 bytes. The
 * following ones are listed in DIFAT sectors ([MS-CFB] 2.5).
 */
class Ole2LargeFileTest extends TestCase
{
    private const ENDOFCHAIN = 0xFFFFFFFE;
    private const FATSECT = 0xFFFFFFFD;
    private const DIFSECT = 0xFFFFFFFC;

    public function test_header_is_enough_up_to_109_fat_sectors(): void
    {
        // 109 x 128 sectors: the data, one directory sector, the FAT.
        $data = $this->data(109 * 128 - 1 - 109);
        $bin = (new Ole2Writer())->addStream('Workbook', $data)->build();

        $this->assertSame(109, $this->uint32($bin, 44));
        $this->assertSame([self::ENDOFCHAIN, 0], [$this->uint32($bin, 68), $this->uint32($bin, 72)]);
        $this->assertTrue($data === (new Ole2Reader($bin))->getStream('Workbook'));
    }

    public function test_fat_sectors_beyond_the_109th_are_listed_in_a_difat_sector(): void
    {
        $data = $this->data(109 * 128 - 109);
        $bin = (new Ole2Writer())->addStream('Workbook', $data)->build();

        $this->assertSame(110, $this->uint32($bin, 44), 'number of FAT sectors');
        $this->assertSame(1, $this->uint32($bin, 72), 'number of DIFAT sectors');

        $difat = $this->uint32($bin, 68);
        $offset = 512 + $difat * 512;
        $firstFat = $this->uint32($bin, 76);

        $this->assertSame($firstFat + 109, $this->uint32($bin, $offset), '110th FAT sector');
        $this->assertSame(0xFFFFFFFF, $this->uint32($bin, $offset + 4), 'unused slot');
        $this->assertSame(self::ENDOFCHAIN, $this->uint32($bin, $offset + 127 * 4), 'last DIFAT sector');

        // The FAT describes the sectors that hold it, and the DIFAT ones.
        $fatEntry = fn (int $sector): int => $this->uint32($bin, 512 + ($firstFat + intdiv($sector, 128)) * 512 + ($sector % 128) * 4);
        $this->assertSame(self::FATSECT, $fatEntry($firstFat + 109));
        $this->assertSame(self::DIFSECT, $fatEntry($difat));

        // assertTrue: a failing assertSame() would dump 7 MB of binary.
        $this->assertTrue($data === (new Ole2Reader($bin))->getStream('Workbook'));
    }

    public function test_difat_sectors_are_chained(): void
    {
        // More than 109 + 127 FAT sectors: a second DIFAT sector.
        $data = $this->data(236 * 128);
        $bin = (new Ole2Writer())->addStream('Workbook', $data)->addStream('Tiny', 'mini-stream')->build();

        $this->assertSame(2, $this->uint32($bin, 72));

        $first = $this->uint32($bin, 68);
        $this->assertSame($first + 1, $this->uint32($bin, 512 + $first * 512 + 127 * 4));
        $this->assertSame(self::ENDOFCHAIN, $this->uint32($bin, 512 + ($first + 1) * 512 + 127 * 4));

        $reader = new Ole2Reader($bin);
        $this->assertTrue($data === $reader->getStream('Workbook'));
        $this->assertSame('mini-stream', $reader->getStream('Tiny'));
    }

    /**
     * Sectors that all differ: a stream read from the wrong place shows.
     */
    private function data(int $sectors): string
    {
        $data = '';

        for ($i = 0; $i < $sectors; $i++) {
            $data .= str_repeat(pack('V', $i), 128);
        }

        return $data;
    }

    private function uint32(string $data, int $offset): int
    {
        $value = unpack('V', $data, $offset);
        $this->assertIsArray($value);
        $this->assertIsInt($value[1]);

        return $value[1];
    }
}
