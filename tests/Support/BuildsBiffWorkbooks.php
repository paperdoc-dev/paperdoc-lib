<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Table;
use Paperdoc\Parsers\XlsParser;
use Paperdoc\Support\Ole2\Ole2Reader;
use Paperdoc\Support\Ole2\Ole2Writer;

/**
 * Hand-written BIFF8 workbooks ([MS-XLS]) for the .xls tests, and the
 * reverse: the records of a workbook produced by the library.
 *
 * The fixtures are assembled record by record so that a test controls
 * exactly where a record ends — which the library's own writer does not
 * let it choose.
 */
trait BuildsBiffWorkbooks
{
    /** Largest payload of a BIFF8 record ([MS-XLS] 2.1.4). */
    private const BIFF_MAX_RECORD = 8224;

    private function biffRecord(int $type, string $data): string
    {
        return pack('vv', $type, strlen($data)) . $data;
    }

    /**
     * @param int $type 0x0005 workbook globals, 0x0010 worksheet, 0x0020 chart
     */
    private function biffBof(int $type): string
    {
        return $this->biffRecord(0x0809, pack('vvvv', 0x0600, $type, 0x0DBB, 0x07CC) . pack('VV', 0, 6));
    }

    private function biffEof(): string
    {
        return $this->biffRecord(0x000A, '');
    }

    /** BOUNDSHEET name: one byte of length, one of flags, the characters. */
    private function biffShortString(string $text): string
    {
        if (mb_check_encoding($text, 'ASCII')) {
            return pack('CC', strlen($text), 0) . $text;
        }

        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        return pack('CC', intdiv(strlen($utf16), 2), 1) . $utf16;
    }

    private function biffNumber(int $row, int $col, float $value): string
    {
        return $this->biffRecord(0x0203, pack('vvv', $row, $col, 0) . pack('e', $value));
    }

    private function biffLabelSst(int $row, int $col, int $index): string
    {
        return $this->biffRecord(0x00FD, pack('vvvV', $row, $col, 0, $index));
    }

    /**
     * A whole .xls file.
     *
     * @param array<string, string> $sheets  sheet name → records between its BOF and EOF
     * @param string                $globals records of the globals substream placed after the BOUNDSHEETs (SST…)
     * @param array<string, string> $streams other streams of the file
     */
    private function biffWorkbook(array $sheets, string $globals = '', array $streams = []): string
    {
        $head = $this->biffBof(0x0005);
        $offsets = [];

        foreach (array_keys($sheets) as $name) {
            $offsets[] = strlen($head) + 4;
            $head .= $this->biffRecord(0x0085, pack('VCC', 0, 0, 0) . $this->biffShortString((string) $name));
        }

        $stream = $head . $globals . $this->biffEof();

        foreach (array_values($sheets) as $i => $body) {
            $stream = substr_replace($stream, pack('V', strlen($stream)), $offsets[$i], 4);
            $stream .= $this->biffBof(0x0010) . $body . $this->biffEof();
        }

        $file = (new Ole2Writer())->addStream('Workbook', $stream);

        foreach ($streams as $name => $content) {
            $file->addStream($name, $content);
        }

        return $file->build();
    }

    private function parseXlsBytes(string $bytes): DocumentInterface
    {
        $path = tempnam(sys_get_temp_dir(), 'paperdoc_biff_');
        self::assertIsString($path);

        try {
            file_put_contents($path, $bytes);

            return (new XlsParser())->parse($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return array<string, list<list<string>>> sheet name → rows → cell texts
     */
    private function sheetsOf(DocumentInterface $document): array
    {
        $sheets = [];

        foreach ($document->getSections() as $section) {
            $rows = [];

            foreach ($section->getElements() as $element) {
                if (! $element instanceof Table) {
                    continue;
                }

                foreach ($element->getRows() as $row) {
                    $cells = [];

                    foreach ($row->getCells() as $cell) {
                        $cells[] = $cell->getPlainText();
                    }

                    $rows[] = $cells;
                }
            }

            $sheets[$section->getName()] = $rows;
        }

        return $sheets;
    }

    /**
     * The records of the Workbook stream of an .xls file, in order.
     *
     * @return list<array{type: int, data: string}>
     */
    private function biffRecordsOf(string $xls): array
    {
        $stream = (new Ole2Reader($xls))->getStream('Workbook');
        $records = [];
        $pos = 0;

        while ($pos + 4 <= strlen($stream)) {
            $header = unpack('vtype/vlength', $stream, $pos);
            self::assertIsArray($header);
            self::assertLessThanOrEqual(strlen($stream), $pos + 4 + $header['length'], 'A record runs past the end of the stream');

            $records[] = ['type' => $header['type'], 'data' => substr($stream, $pos + 4, $header['length'])];
            $pos += 4 + $header['length'];
        }

        self::assertSame(strlen($stream), $pos, 'The stream does not end on a record boundary');

        return $records;
    }

    /**
     * The shared strings of a workbook, read as [MS-XLS] 2.4.265 and
     * 2.5.293 prescribe — independently of the library's parser.
     *
     * @param  list<array{type: int, data: string}> $records
     * @return list<string>
     */
    private function sharedStringsOf(array $records): array
    {
        $chunks = [];

        foreach ($records as $i => $record) {
            if ($record['type'] !== 0x00FC) {
                continue;
            }

            $chunks[] = $record['data'];

            for ($j = $i + 1; isset($records[$j]) && $records[$j]['type'] === 0x003C; $j++) {
                $chunks[] = $records[$j]['data'];
            }

            break;
        }

        self::assertNotSame([], $chunks, 'No SST record');

        $count = unpack('V', $chunks[0], 4);
        self::assertIsArray($count);

        $strings = [];
        $chunk = 0;
        $pos = 8;

        for ($n = 0; $n < $count[1]; $n++) {
            if ($pos === strlen($chunks[$chunk])) {
                $chunk++;
                $pos = 0;
            }

            self::assertArrayHasKey($chunk, $chunks, 'The SST ends before its last string');
            self::assertLessThanOrEqual(strlen($chunks[$chunk]), $pos + 3, 'A string header is split across two records');

            $header = unpack('vlength/Cflags', $chunks[$chunk], $pos);
            self::assertIsArray($header);
            $pos += 3;

            $wide = ($header['flags'] & 0x01) === 1;
            $left = $header['length'];
            $utf16 = '';

            while ($left > 0) {
                if ($pos === strlen($chunks[$chunk])) {
                    $chunk++;
                    self::assertArrayHasKey($chunk, $chunks, 'A string runs past the last CONTINUE record');
                    $wide = (ord($chunks[$chunk][0]) & 0x01) === 1;
                    $pos = 1;
                }

                $unit = $wide ? 2 : 1;
                $take = min($left, intdiv(strlen($chunks[$chunk]) - $pos, $unit));
                self::assertGreaterThan(0, $take, 'A 16-bit character is split across two records');

                $raw = substr($chunks[$chunk], $pos, $take * $unit);
                $utf16 .= $wide ? $raw : mb_convert_encoding($raw, 'UTF-16LE', 'ISO-8859-1');
                $pos += $take * $unit;
                $left -= $take;
            }

            $strings[] = mb_convert_encoding($utf16, 'UTF-8', 'UTF-16LE');
        }

        return $strings;
    }
}
