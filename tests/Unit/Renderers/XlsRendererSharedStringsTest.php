<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table};
use Paperdoc\Renderers\XlsRenderer;
use Paperdoc\Tests\Support\BuildsBiffWorkbooks;

/**
 * The shared string table of a workbook: a record holds 8224 bytes at
 * most, and its length is a 16-bit field. A longer table goes on in
 * CONTINUE records, cut where [MS-XLS] allows it.
 */
class XlsRendererSharedStringsTest extends TestCase
{
    use BuildsBiffWorkbooks;

    public function test_table_longer_than_a_length_field_can_say(): void
    {
        $rows = [];

        for ($i = 0; $i < 3000; $i++) {
            $rows[] = [sprintf('Customer name number %05d', $i), sprintf('Référence é-%05d', $i)];
        }

        $xls = $this->render($rows);
        $records = $this->biffRecordsOf($xls);

        $this->assertGreaterThan(65535, array_sum(array_map(
            static fn (array $record): int => in_array($record['type'], [0x00FC, 0x003C], true) ? strlen($record['data']) : 0,
            $records,
        )));
        $this->assertRecordsFit($records);
        $this->assertSame(array_merge(...$rows), $this->sharedStringsOf($records));
        $this->assertSame(['S' => $rows], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_short_table_stays_in_one_record(): void
    {
        $records = $this->biffRecordsOf($this->render([['a', 'b'], ['é', 'a']]));

        $this->assertNotContains(0x003C, array_column($records, 'type'));

        $sst = array_values(array_filter($records, static fn (array $r): bool => $r['type'] === 0x00FC))[0]['data'];
        $this->assertSame(
            pack('VV', 4, 3) . pack('vC', 1, 0) . 'a' . pack('vC', 1, 0) . 'b' . pack('vC', 1, 1) . "\xE9\x00",
            $sst,
        );
    }

    public function test_table_cut_at_every_position_of_a_string(): void
    {
        // The filler pushes the end of the first record through every byte
        // of the strings around it: inside a header, inside 8-bit and
        // 16-bit characters, inside a surrogate pair, between two strings.
        $strings = ['plain ascii', 'accentué', '😀😀😀', 'x', '文字😀', 'last'];
        $length = 0;

        foreach ($strings as $string) {
            $length += 3 + (mb_check_encoding($string, 'ASCII')
                ? strlen($string)
                : strlen(mb_convert_encoding($string, 'UTF-16LE', 'UTF-8')));
        }

        for ($shift = -2; $shift <= $length + 2; $shift++) {
            $filler = str_repeat('f', self::BIFF_MAX_RECORD - 8 - 3 - $shift);
            $records = $this->biffRecordsOf($this->render(array_map(static fn (string $s): array => [$s], [$filler, ...$strings])));

            $this->assertRecordsFit($records);
            $this->assertSame([$filler, ...$strings], $this->sharedStringsOf($records), "Shifted by {$shift} bytes");
        }
    }

    public function test_surrogate_pair_is_not_cut_in_two(): void
    {
        // Two emojis fill the record but for 2 bytes, then for 0.
        foreach ([0, 1] as $extra) {
            $text = str_repeat('é', $extra) . str_repeat('😀', 2100);
            $records = $this->biffRecordsOf($this->render([[$text]]));
            $chunks = array_values(array_filter($records, static fn (array $r): bool => $r['type'] === 0x003C));

            $this->assertNotSame([], $chunks);
            $this->assertSame([$text], $this->sharedStringsOf($records));

            foreach ($chunks as $chunk) {
                // After the option byte comes a high surrogate (D83D).
                $this->assertSame("\x01\x3D\xD8", substr($chunk['data'], 0, 3));
            }
        }
    }

    public function test_string_longer_than_two_records(): void
    {
        $ascii = str_repeat('Lorem ipsum dolor sit amet. ', 700);
        $wide = str_repeat('Où êtes-vous 😀 ? ', 1000);
        $rows = [['head'], [$ascii], ['between'], [$wide], ['tail']];

        $xls = $this->render($rows);
        $records = $this->biffRecordsOf($xls);

        $this->assertRecordsFit($records);
        $this->assertSame(array_column($rows, 0), $this->sharedStringsOf($records));
        $this->assertSame(['S' => $rows], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    public function test_characters_outside_the_basic_plane_count_for_two(): void
    {
        $rows = [['task', 'status'], ['Ship release', 'Done 😀'], ['Write changelog', 'In progress']];

        $xls = $this->render($rows, 'Suivi 😀');
        $strings = $this->sharedStringsOf($this->biffRecordsOf($xls));

        $this->assertSame(['task', 'status', 'Ship release', 'Done 😀', 'Write changelog', 'In progress'], $strings);
        $this->assertSame(['Suivi 😀' => $rows], $this->sheetsOf($this->parseXlsBytes($xls)));
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    /**
     * @param list<list<string>> $rows
     */
    private function render(array $rows, string $sheet = 'S'): string
    {
        $table = Table::make();

        foreach ($rows as $row) {
            $table->addRowFromArray($row);
        }

        $section = Section::make($sheet);
        $section->addElement($table);

        return (new XlsRenderer())->render(Document::make('xls')->addSection($section));
    }

    /**
     * @param list<array{type: int, data: string}> $records
     */
    private function assertRecordsFit(array $records): void
    {
        $this->assertLessThanOrEqual(
            self::BIFF_MAX_RECORD,
            max(array_map(static fn (array $record): int => strlen($record['data']), $records)),
        );
    }
}
