<?php

declare(strict_types=1);

namespace Paperdoc\Support\Ole2;

/**
 * OLE2 Compound Binary File writer (Microsoft Structured Storage).
 *
 * Produces valid [MS-CFB] files with 512-byte sectors.
 * Used by DocRenderer, XlsRenderer, and PptRenderer
 * to wrap format-specific binary streams.
 */
class Ole2Writer
{
    private const MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const SECTOR_SIZE        = 512;
    private const ENTRIES_PER_SECTOR = 128; // 512 / 4
    private const DIRS_PER_SECTOR    = 4;   // 512 / 128

    private const MINI_SECTOR_SIZE    = 64;
    private const MINI_STREAM_CUTOFF  = 4096;

    private const ENDOFCHAIN = 0xFFFFFFFE;
    private const FREESECT   = 0xFFFFFFFF;
    private const FATSECT    = 0xFFFFFFFD;
    private const DIFSECT    = 0xFFFFFFFC;
    private const NOSTREAM   = 0xFFFFFFFF;

    private const HEADER_DIFAT_ENTRIES     = 109; // FAT sectors listed in the header
    private const DIFAT_ENTRIES_PER_SECTOR = 127; // a DIFAT sector ends with the id of the next one

    private const COLOR_RED   = 0;
    private const COLOR_BLACK = 1;

    /** @var array<int, array{name: string, data: string}> */
    private array $streams = [];

    public function addStream(string $name, string $data): self
    {
        $this->streams[] = ['name' => $name, 'data' => $data];

        return $this;
    }

    /**
     * Build the complete OLE2 binary file and return it as a string.
     */
    public function build(): string
    {
        $layout = $this->planLayout();

        // Sectors are emitted in index order — sector N must sit at
        // 512 + N * 512 — so this order mirrors planLayout()'s allocation.
        $output = $this->buildHeader($layout);

        foreach ($this->streams as $i => $stream) {
            if ($layout['isMini'][$i] || $stream['data'] === '') {
                continue;
            }

            $output .= $this->padToSector($stream['data']);
        }

        if ($layout['miniStream'] !== '') {
            $output .= $this->padToSector($layout['miniStream']);
        }

        if ($layout['miniFatBin'] !== '') {
            $output .= $this->padToSector($layout['miniFatBin'], "\xFF");
        }

        $output .= $this->buildDirectoryData($layout);

        $fatBin = '';
        foreach ($layout['fat'] as $entry) {
            $fatBin .= pack('V', $entry);
        }
        $output .= str_pad($fatBin, $layout['numFatSectors'] * self::SECTOR_SIZE, "\xFF");

        return $output . $this->buildDifatSectors($layout);
    }

    private function padToSector(string $data, string $pad = "\x00"): string
    {
        $len = (int) ceil(strlen($data) / self::SECTOR_SIZE) * self::SECTOR_SIZE;

        return str_pad($data, $len, $pad);
    }

    /* =============================================================
     | Layout Planning
     |============================================================= */

    /**
     * Streams shorter than 4096 bytes must live in the mini-stream, chained
     * through the mini-FAT — [MS-CFB] 2.6.1. A conformant reader routes any
     * such stream through the mini-stream, so storing it in a normal sector
     * makes it read back as empty.
     *
     * @return array{streamStarts: int[], isMini: bool[], miniStream: string,
     *               miniFatBin: string, miniStreamStart: int, miniFatStart: int,
     *               numMiniFatSectors: int, dirStart: int, fatStart: int,
     *               numDirSectors: int, numFatSectors: int, difatStart: int,
     *               numDifatSectors: int, fat: int[]}
     */
    private function planLayout(): array
    {
        $streamStarts = [];
        $isMini       = [];
        $miniStream   = '';
        $miniFat      = [];

        // 1. Small streams: pack into the mini-stream, chain in the mini-FAT.
        foreach ($this->streams as $i => $stream) {
            $len = strlen($stream['data']);
            $isMini[$i] = $len > 0 && $len < self::MINI_STREAM_CUTOFF;

            if (! $isMini[$i]) {
                continue;
            }

            $numMini = (int) ceil($len / self::MINI_SECTOR_SIZE);
            $first   = intdiv(strlen($miniStream), self::MINI_SECTOR_SIZE);

            $streamStarts[$i] = $first;

            for ($s = 0; $s < $numMini; $s++) {
                $miniFat[] = ($s < $numMini - 1) ? $first + $s + 1 : self::ENDOFCHAIN;
            }

            $miniStream .= str_pad($stream['data'], $numMini * self::MINI_SECTOR_SIZE, "\x00");
        }

        // 2. Normal sectors, in the order build() emits them.
        $sectorIdx = 0;

        foreach ($this->streams as $i => $stream) {
            if ($isMini[$i]) {
                continue;
            }

            if ($stream['data'] === '') {
                $streamStarts[$i] = self::ENDOFCHAIN;

                continue;
            }

            $streamStarts[$i] = $sectorIdx;
            $sectorIdx += (int) ceil(strlen($stream['data']) / self::SECTOR_SIZE);
        }

        $miniStreamStart      = self::ENDOFCHAIN;
        $numMiniStreamSectors = 0;

        if ($miniStream !== '') {
            $numMiniStreamSectors = (int) ceil(strlen($miniStream) / self::SECTOR_SIZE);
            $miniStreamStart      = $sectorIdx;
            $sectorIdx += $numMiniStreamSectors;
        }

        $miniFatBin        = '';
        $miniFatStart      = self::ENDOFCHAIN;
        $numMiniFatSectors = 0;

        if ($miniFat !== []) {
            foreach ($miniFat as $entry) {
                $miniFatBin .= pack('V', $entry);
            }

            $numMiniFatSectors = (int) ceil(strlen($miniFatBin) / self::SECTOR_SIZE);
            $miniFatStart      = $sectorIdx;
            $sectorIdx += $numMiniFatSectors;
        }

        $numDirEntries = 1 + count($this->streams); // root + streams
        $numDirSectors = max(1, (int) ceil($numDirEntries / self::DIRS_PER_SECTOR));
        $dirStart = $sectorIdx;
        $sectorIdx += $numDirSectors;

        // The FAT also describes the sectors that hold it, and those of the
        // DIFAT, which lists the FAT sectors the header has no room for.
        $numFatSectors   = 1;
        $numDifatSectors = 0;
        while (($sectorIdx + $numFatSectors + $numDifatSectors) > $numFatSectors * self::ENTRIES_PER_SECTOR) {
            $numFatSectors++;
            $numDifatSectors = (int) ceil(
                max(0, $numFatSectors - self::HEADER_DIFAT_ENTRIES) / self::DIFAT_ENTRIES_PER_SECTOR,
            );
        }
        $fatStart = $sectorIdx;
        $difatStart = $fatStart + $numFatSectors;
        $totalSectors = $difatStart + $numDifatSectors;

        // 3. FAT chains for everything held in normal sectors.
        $fat = array_fill(0, $totalSectors, self::FREESECT);

        $chain = static function (int $start, int $count) use (&$fat): void {
            for ($s = 0; $s < $count; $s++) {
                $fat[$start + $s] = ($s < $count - 1) ? $start + $s + 1 : self::ENDOFCHAIN;
            }
        };

        foreach ($this->streams as $i => $stream) {
            if ($isMini[$i] || $stream['data'] === '') {
                continue;
            }

            $chain($streamStarts[$i], (int) ceil(strlen($stream['data']) / self::SECTOR_SIZE));
        }

        if ($numMiniStreamSectors > 0) {
            $chain($miniStreamStart, $numMiniStreamSectors);
        }

        if ($numMiniFatSectors > 0) {
            $chain($miniFatStart, $numMiniFatSectors);
        }

        $chain($dirStart, $numDirSectors);

        for ($s = 0; $s < $numFatSectors; $s++) {
            $fat[$fatStart + $s] = self::FATSECT;
        }

        for ($s = 0; $s < $numDifatSectors; $s++) {
            $fat[$difatStart + $s] = self::DIFSECT;
        }

        return [
            'streamStarts'      => $streamStarts,
            'isMini'            => $isMini,
            'miniStream'        => $miniStream,
            'miniFatBin'        => $miniFatBin,
            'miniStreamStart'   => $miniStreamStart,
            'miniFatStart'      => $miniFatStart,
            'numMiniFatSectors' => $numMiniFatSectors,
            'dirStart'          => $dirStart,
            'fatStart'          => $fatStart,
            'numDirSectors'     => $numDirSectors,
            'numFatSectors'     => $numFatSectors,
            'difatStart'        => $numDifatSectors > 0 ? $difatStart : self::ENDOFCHAIN,
            'numDifatSectors'   => $numDifatSectors,
            'fat'               => $fat,
        ];
    }

    /* =============================================================
     | Header (512 bytes)
     |============================================================= */

    /**
     * @param array{streamStarts: int[], isMini: bool[], miniStream: string,
     *               miniFatBin: string, miniStreamStart: int, miniFatStart: int,
     *               numMiniFatSectors: int, dirStart: int, fatStart: int,
     *               numDirSectors: int, numFatSectors: int, difatStart: int,
     *               numDifatSectors: int, fat: int[]} $layout
     */
    private function buildHeader(array $layout): string
    {
        $h  = self::MAGIC;
        $h .= str_repeat("\x00", 16);               // CLSID — [MS-CFB] 2.2, offset 8
        $h .= pack('v', 0x003E);                   // minor version
        $h .= pack('v', 0x0003);                   // major version 3
        $h .= pack('v', 0xFFFE);                   // byte order (little-endian)
        $h .= pack('v', 9);                         // sector size power (2^9 = 512)
        $h .= pack('v', 6);                         // mini-sector size power (2^6 = 64)
        $h .= str_repeat("\x00", 6);                // reserved
        $h .= pack('V', 0);                         // total dir sectors (must be 0 for v3)
        $h .= pack('V', $layout['numFatSectors']);  // total FAT sectors
        $h .= pack('V', $layout['dirStart']);        // first directory sector SID
        $h .= pack('V', 0);                         // transaction signature
        $h .= pack('V', self::MINI_STREAM_CUTOFF);  // mini-stream cutoff (4096)
        $h .= pack('V', $layout['miniFatStart']);    // first mini-FAT sector
        $h .= pack('V', $layout['numMiniFatSectors']);
        $h .= pack('V', $layout['difatStart']);      // first DIFAT sector
        $h .= pack('V', $layout['numDifatSectors']);

        for ($i = 0; $i < self::HEADER_DIFAT_ENTRIES; $i++) {
            $h .= pack('V', ($i < $layout['numFatSectors'])
                ? $layout['fatStart'] + $i
                : self::FREESECT);
        }

        return $h;
    }

    /* =============================================================
     | DIFAT (locations of the FAT sectors beyond the 109th)
     |============================================================= */

    /**
     * @param array{streamStarts: int[], isMini: bool[], miniStream: string,
     *               miniFatBin: string, miniStreamStart: int, miniFatStart: int,
     *               numMiniFatSectors: int, dirStart: int, fatStart: int,
     *               numDirSectors: int, numFatSectors: int, difatStart: int,
     *               numDifatSectors: int, fat: int[]} $layout
     */
    private function buildDifatSectors(array $layout): string
    {
        $data = '';

        for ($d = 0; $d < $layout['numDifatSectors']; $d++) {
            $first = self::HEADER_DIFAT_ENTRIES + $d * self::DIFAT_ENTRIES_PER_SECTOR;

            for ($i = $first; $i < $first + self::DIFAT_ENTRIES_PER_SECTOR; $i++) {
                $data .= pack('V', ($i < $layout['numFatSectors']) ? $layout['fatStart'] + $i : self::FREESECT);
            }

            $data .= pack('V', ($d + 1 < $layout['numDifatSectors'])
                ? $layout['difatStart'] + $d + 1
                : self::ENDOFCHAIN);
        }

        return $data;
    }

    /* =============================================================
     | Directory
     |============================================================= */

    /**
     * @param array{streamStarts: int[], isMini: bool[], miniStream: string,
     *               miniFatBin: string, miniStreamStart: int, miniFatStart: int,
     *               numMiniFatSectors: int, dirStart: int, fatStart: int,
     *               numDirSectors: int, numFatSectors: int, difatStart: int,
     *               numDifatSectors: int, fat: int[]} $layout
     */
    private function buildDirectoryData(array $layout): string
    {
        $data = '';
        $tree = $this->buildSiblingTree();

        // Root Entry — owns the mini-stream: its sector chain and byte length
        // are how a reader locates the storage backing every small stream.
        $data .= $this->packDirEntry(
            'Root Entry',
            5,
            $layout['miniStreamStart'],
            strlen($layout['miniStream']),
            $tree['root'],
        );

        foreach ($this->streams as $i => $stream) {
            $data .= $this->packDirEntry(
                $stream['name'],
                2, // TYPE_STREAM
                $layout['streamStarts'][$i],
                strlen($stream['data']),
                self::NOSTREAM,
                $tree['left'][$i],
                $tree['right'][$i],
                $tree['color'][$i],
            );
        }

        // Unallocated entries are zeroed except for their three links:
        // 0 there would be the id of the root entry — [MS-CFB] 2.6.1.
        $free = str_repeat("\x00", 68) . str_repeat("\xFF", 12) . str_repeat("\x00", 48);

        return $data . str_repeat($free, $layout['numDirSectors'] * self::DIRS_PER_SECTOR - 1 - count($this->streams));
    }

    /**
     * Links the streams as the red-black tree through which a conformant
     * reader looks them up — [MS-CFB] 2.6.4: shorter names first, then by
     * upper-cased UTF-16 code units. Directory ids stay in insertion order
     * (stream $i is entry $i + 1).
     *
     * @return array{root: int, left: array<int, int>, right: array<int, int>, color: array<int, int>}
     */
    private function buildSiblingTree(): array
    {
        $keys = [];

        foreach ($this->streams as $i => $stream) {
            $upper = mb_convert_case($stream['name'], MB_CASE_UPPER_SIMPLE, 'UTF-8');
            $keys[$i] = [
                strlen(mb_convert_encoding($stream['name'], 'UTF-16BE', 'UTF-8')),
                mb_convert_encoding($upper, 'UTF-16BE', 'UTF-8'),
            ];
        }

        $order = array_keys($keys);
        usort($order, static fn (int $a, int $b): int => $keys[$a][0] <=> $keys[$b][0]
            ?: strcmp($keys[$a][1], $keys[$b][1]));

        // Split at the median, only the deepest level of the tree can be
        // incomplete: making it red gives every path as many black nodes.
        $fullLevels = 0;
        while ((2 << $fullLevels) - 1 <= count($order)) {
            $fullLevels++;
        }

        $tree = ['root' => self::NOSTREAM, 'left' => [], 'right' => [], 'color' => []];
        $tree['root'] = $this->linkSiblings($order, $fullLevels, $tree);

        return $tree;
    }

    /**
     * @param list<int> $order  indexes of the streams of a subtree, sorted by name
     * @param array{root: int, left: array<int, int>, right: array<int, int>, color: array<int, int>} $tree
     *
     * @return int directory id of the root of the subtree
     */
    private function linkSiblings(array $order, int $blackLevels, array &$tree): int
    {
        if ($order === []) {
            return self::NOSTREAM;
        }

        $middle = intdiv(count($order), 2);
        $stream = $order[$middle];

        $tree['color'][$stream] = $blackLevels > 0 ? self::COLOR_BLACK : self::COLOR_RED;
        $tree['left'][$stream]  = $this->linkSiblings(array_slice($order, 0, $middle), $blackLevels - 1, $tree);
        $tree['right'][$stream] = $this->linkSiblings(array_slice($order, $middle + 1), $blackLevels - 1, $tree);

        return $stream + 1;
    }

    /**
     * Pack a single 128-byte directory entry.
     */
    private function packDirEntry(
        string $name,
        int $type,
        int $startSector,
        int $size,
        int $child = self::NOSTREAM,
        int $leftSibling = self::NOSTREAM,
        int $rightSibling = self::NOSTREAM,
        int $color = self::COLOR_BLACK,
    ): string {
        $nameUtf16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8') . "\x00\x00";
        $nameSize  = min(strlen($nameUtf16), 64);

        $d  = str_pad(substr($nameUtf16, 0, 64), 64, "\x00");
        $d .= pack('v', $nameSize);
        $d .= pack('C', $type);
        $d .= pack('C', $color);
        $d .= pack('V', $leftSibling);
        $d .= pack('V', $rightSibling);
        $d .= pack('V', $child);
        $d .= str_repeat("\x00", 16);          // CLSID
        $d .= pack('V', 0);                    // state bits
        $d .= str_repeat("\x00", 16);          // timestamps
        $d .= pack('V', $startSector & 0xFFFFFFFF);
        $d .= pack('V', $size);
        $d .= pack('V', 0);                    // padding

        return $d;
    }
}
