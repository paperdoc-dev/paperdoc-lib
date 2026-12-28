<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * Shared strings of a workbook whose table does not fit in one record:
 * Excel and LibreOffice continue it in CONTINUE records as soon as it
 * exceeds 8224 bytes, i.e. in any workbook with a few hundred text cells.
 */
class XlsParserSstContinueTest extends TestCase
{
    use BuildsBiffWorkbooks;

    public function test_string_cut_inside_its_characters(): void
    {
        $sst = $this->biffRecord(0x00FC, pack('VV', 3, 3) . $this->header('first') . 'first' . $this->header('second string') . 'second')
            . $this->biffRecord(0x003C, "\x00" . ' string' . $this->header('third') . 'third');

        $this->assertSame(['first', 'second string', 'third'], $this->parseStrings($sst, 3));
    }

    public function test_continued_characters_may_change_width(): void
    {
        $wide = static fn (string $text): string => mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        // "abcdef": 8-bit in the first record, 16-bit in the second.
        // "ghéjkl": 16-bit in the first record, 8-bit in the second.
        $sst = $this->biffRecord(0x00FC, pack('VV', 3, 3) . pack('vC', 6, 0) . 'abc')
            . $this->biffRecord(0x003C, "\x01" . $wide('def') . pack('vC', 6, 1) . $wide('ghé'))
            . $this->biffRecord(0x003C, "\x00" . 'jkl' . $this->header('end') . 'end');

        $this->assertSame(['abcdef', 'ghéjkl', 'end'], $this->parseStrings($sst, 3));
    }

    public function test_string_spanning_more_than_two_records(): void
    {
        $long = str_repeat('Lorem ipsum dolor sit amet. ', 700);
        $this->assertGreaterThan(2 * self::BIFF_MAX_RECORD, strlen($long));

        $sst = $this->sstRecords(['head', $long, 'tail'], self::BIFF_MAX_RECORD);

        $this->assertSame(['head', $long, 'tail'], $this->parseStrings($sst, 3));
    }

    public function test_surrogate_pair_cut_between_two_records(): void
    {
        $utf16 = mb_convert_encoding('ok 😀 done', 'UTF-16LE', 'UTF-8');
        // 3 BMP characters, then the high surrogate ends the record.
        $sst = $this->biffRecord(0x00FC, pack('VV', 2, 2) . pack('vC', intdiv(strlen($utf16), 2), 1) . substr($utf16, 0, 8))
            . $this->biffRecord(0x003C, "\x01" . substr($utf16, 8) . $this->header('next') . 'next');

        $this->assertSame(['ok 😀 done', 'next'], $this->parseStrings($sst, 2));
    }

    public function test_formatting_runs_overflowing_into_the_next_record(): void
    {
        // A rich-text string: 2 formatting runs (8 bytes) follow the
        // characters, 3 of them in the SST record and 5 in the CONTINUE.
        $runs = str_repeat("\xAA", 8);
        $sst = $this->biffRecord(0x00FC, pack('VV', 3, 3) . pack('vCv', 4, 0x08, 2) . 'rich' . substr($runs, 0, 3))
            . $this->biffRecord(0x003C, substr($runs, 3) . $this->header('after') . 'after' . $this->header('last') . 'last');

        $this->assertSame(['rich', 'after', 'last'], $this->parseStrings($sst, 3));
    }

    public function test_phonetic_data_skipped_across_a_whole_record(): void
    {
        // 20 bytes of phonetic data: 4 end the SST record, 10 fill a
        // CONTINUE record, 6 start the next one.
        $phonetic = str_repeat("\xBB", 20);
        $sst = $this->biffRecord(0x00FC, pack('VV', 2, 2) . pack('vCV', 3, 0x04, 20) . 'abc' . substr($phonetic, 0, 4))
            . $this->biffRecord(0x003C, substr($phonetic, 4, 10))
            . $this->biffRecord(0x003C, substr($phonetic, 14) . $this->header('next') . 'next');

        $this->assertSame(['abc', 'next'], $this->parseStrings($sst, 2));
    }

    public function test_table_of_many_strings_cut_at_every_possible_place(): void
    {
        $strings = [];

        for ($i = 0; $i < 120; $i++) {
            $strings[] = match ($i % 4) {
                0 => "row-{$i}-plain",
                1 => "ligne-{$i}-é-文字",
                2 => "emoji-{$i}-😀😀",
                default => str_repeat((string) ($i % 10), $i % 23),
            };
        }

        // Every record size shifts the boundaries to other positions.
        foreach ([20, 21, 22, 23, 37, 64] as $limit) {
            $sst = $this->sstRecords($strings, $limit);

            $this->assertSame($strings, $this->parseStrings($sst, count($strings)), "Records of {$limit} bytes");
        }
    }

    public function test_truncated_table_keeps_what_was_read(): void
    {
        // Announces 5 strings, the stream ends inside the second one.
        $sst = $this->biffRecord(0x00FC, pack('VV', 5, 5) . $this->header('whole') . 'whole' . pack('vC', 40, 0) . 'cut sh');

        $this->assertSame(['whole', 'cut sh', '', '', ''], $this->parseStrings($sst, 5));
    }

    /* -------------------------------------------------------------
     | Fixtures
     |------------------------------------------------------------- */

    private function header(string $ascii): string
    {
        return pack('vC', strlen($ascii), 0);
    }

    /**
     * SST + CONTINUE records as a conforming writer cuts them: never
     * inside a string header or a 16-bit character, and with the option
     * byte repeated when character data resumes.
     *
     * @param list<string> $strings
     */
    private function sstRecords(array $strings, int $limit): string
    {
        $out = '';
        $type = 0x00FC;
        $current = pack('VV', count($strings), count($strings));

        foreach ($strings as $string) {
            $wide = ! mb_check_encoding($string, 'ASCII');
            $chars = $wide ? mb_convert_encoding($string, 'UTF-16LE', 'UTF-8') : $string;
            $unit = $wide ? 2 : 1;
            $flag = chr($wide ? 1 : 0);

            if (strlen($current) + 3 + ($chars === '' ? 0 : $unit) > $limit) {
                $out .= $this->biffRecord($type, $current);
                $type = 0x003C;
                $current = '';
            }

            $current .= pack('v', intdiv(strlen($chars), $unit)) . $flag;

            for ($offset = 0; $offset < strlen($chars);) {
                $room = $limit - strlen($current);
                $room -= $room % $unit;

                if ($room <= 0) {
                    $out .= $this->biffRecord($type, $current);
                    $type = 0x003C;
                    $current = $flag;

                    continue;
                }

                $current .= substr($chars, $offset, $room);
                $offset += $room;
            }
        }

        return $out . $this->biffRecord($type, $current);
    }

    /**
     * Parses a workbook holding the given SST and one cell per string,
     * and returns the text of those cells.
     *
     * @return list<string>
     */
    private function parseStrings(string $sst, int $count): array
    {
        $cells = '';

        for ($i = 0; $i < $count; $i++) {
            $cells .= $this->biffLabelSst($i, 0, $i);
        }

        $sheets = $this->sheetsOf($this->parseXlsBytes($this->biffWorkbook(['S' => $cells], $sst)));

        return array_map(static fn (array $row): string => $row[0], $sheets['S'] ?? array_values($sheets)[0] ?? []);
    }
}
