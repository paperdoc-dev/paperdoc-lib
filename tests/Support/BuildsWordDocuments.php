<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Support\Ole2\Ole2Writer;

/**
 * Builds .doc files laid out as [MS-DOC] specifies, independently of
 * DocRenderer: a test that only reads back what the library wrote cannot
 * see a mistake made on both sides.
 */
trait BuildsWordDocuments
{
    /**
     * Word 97 FIB (nFib 0x00C1): FibBase (32 bytes), 14 uint16, 22 uint32,
     * then the 93 fc/lcb pairs of FibRgFcLcb97 starting at byte 154 and
     * cswNew. fcClx/lcbClx are pair 33 (byte 0x1A2), fcPlcfBtePapx /
     * lcbPlcfBtePapx pair 13. The text starts at byte 1024 of the
     * WordDocument stream, the piece table at byte 0 of 1Table.
     *
     * @param list<array{0: string, 1: bool}> $pieces       [UTF-8 text, stored compressed (one byte per character)?]
     * @param list<array{0: int, 1: string}>  $paragraphs   optional paragraph properties: [number of characters
     *                                                      of the paragraph (its mark included), grpprl]
     * @param array<string, string>           $extraStreams other streams of the compound file, by name
     */
    private function buildWordDocument(array $pieces, array $paragraphs = [], array $extraStreams = []): string
    {
        $textStart = 1024;
        $body = '';
        $cps = [0];
        $pcds = '';
        $cp = 0;
        $unit = 2;

        foreach ($pieces as [$text, $compressed]) {
            $offset = $textStart + strlen($body);

            if ($compressed) {
                $bytes = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
                $cp += strlen($bytes);
                $fc = ($offset * 2) | 0x40000000;   // FcCompressed: fCompressed + offset * 2
                $unit = 1;
            } else {
                $bytes = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
                $cp += intdiv(strlen($bytes), 2);
                $fc = $offset;
                $unit = 2;
            }

            $body .= $bytes;
            $cps[] = $cp;
            $pcds .= pack('v', 0) . pack('V', $fc) . pack('v', 0);
        }

        $plcPcd = implode('', array_map(static fn (int $c): string => pack('V', $c), $cps)) . $pcds;
        $table = "\x02" . pack('V', strlen($plcPcd)) . $plcPcd;   // Pcdt
        $lcbClx = strlen($table);

        $wordDocument = str_pad('', $textStart, "\x00") . $body;
        $fcPlcfBtePapx = 0;
        $lcbPlcfBtePapx = 0;

        if ($paragraphs !== []) {
            // One PAPX FKP — a 512-byte page of the WordDocument stream —
            // describes every paragraph; PlcBtePapx (table stream) points
            // to it by page number.
            $wordDocument = str_pad($wordDocument, (int) ceil(strlen($wordDocument) / 512) * 512, "\x00");
            $page = intdiv(strlen($wordDocument), 512);
            $wordDocument .= $this->buildPapxFkp($textStart, $unit, $paragraphs);

            $fcPlcfBtePapx = strlen($table);
            $plcBtePapx = pack('V', $textStart) . pack('V', $textStart + strlen($body)) . pack('V', $page);
            $lcbPlcfBtePapx = strlen($plcBtePapx);
            $table .= $plcBtePapx;
        }

        $fib  = pack('v', 0xA5EC) . pack('v', 0x00C1) . pack('v', 0) . pack('v', 0x0409) . pack('v', 0);
        $fib .= pack('v', 0x1200);                                    // fWhichTblStm (1Table) | fExtChar
        $fib .= pack('v', 0x00BF) . pack('V', 0) . "\x00\x00" . "\x00\x00\x00\x00";
        $fib .= pack('V', $textStart) . pack('V', $textStart + strlen($body));   // fcMin, fcMac
        $fib .= pack('v', 14) . str_repeat("\x00", 28);               // csw, FibRgW97

        $rgLw = str_repeat("\x00", 88);
        $rgLw = substr_replace($rgLw, pack('V', strlen($wordDocument)), 0, 4);   // cbMac
        $rgLw = substr_replace($rgLw, pack('V', $cp), 12, 4);                    // ccpText
        $fib .= pack('v', 22) . $rgLw;                                // cslw, FibRgLw97

        $rgFcLcb = str_repeat("\x00", 93 * 8);
        $rgFcLcb = substr_replace($rgFcLcb, pack('V', $fcPlcfBtePapx) . pack('V', $lcbPlcfBtePapx), 13 * 8, 8);
        $rgFcLcb = substr_replace($rgFcLcb, pack('V', 0) . pack('V', $lcbClx), 33 * 8, 8);
        $fib .= pack('v', 93) . $rgFcLcb . pack('v', 0);              // cbRgFcLcb, pairs, cswNew

        $writer = new Ole2Writer();
        $writer->addStream('1Table', $table);
        $writer->addStream('WordDocument', substr_replace($wordDocument, $fib, 0, strlen($fib)));

        foreach ($extraStreams as $name => $data) {
            $writer->addStream($name, $data);
        }

        return $writer->build();
    }

    /**
     * PapxFkp ([MS-DOC] 2.9.174): rgfc (one more than paragraphs), one
     * 13-byte BxPap per paragraph whose first byte is the offset, in
     * 16-bit words, of its PapxInFkp; the paragraph count is the last
     * byte of the page.
     *
     * @param list<array{0: int, 1: string}> $paragraphs
     */
    private function buildPapxFkp(int $fc, int $unit, array $paragraphs): string
    {
        $count = count($paragraphs);
        $rgfc = pack('V', $fc);
        $rgbx = '';
        $page = str_repeat("\x00", 512);
        $end = 510;

        foreach ($paragraphs as [$characters, $grpprl]) {
            $fc += $characters * $unit;
            $rgfc .= pack('V', $fc);

            if ($grpprl === '') {
                $rgbx .= str_repeat("\x00", 13);

                continue;
            }

            // cb = 0 then cb': the grpprl and its istd take 2 * cb' bytes.
            $grpprlAndIstd = pack('v', 0) . $grpprl;
            $grpprlAndIstd = str_pad($grpprlAndIstd, strlen($grpprlAndIstd) + (strlen($grpprlAndIstd) % 2), "\x00");
            $papx = "\x00" . chr(intdiv(strlen($grpprlAndIstd), 2)) . $grpprlAndIstd;

            $end -= strlen($papx);
            $page = substr_replace($page, $papx, $end, strlen($papx));
            $rgbx .= chr(intdiv($end, 2)) . str_repeat("\x00", 12);
        }

        $page = substr_replace($page, $rgfc . $rgbx, 0, strlen($rgfc . $rgbx));
        $page[511] = chr($count);

        return $page;
    }
}
