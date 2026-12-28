<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Table;
use Paperdoc\Parsers\CsvParser;
use Paperdoc\Support\DocumentManager;

/**
 * A document holds UTF-8 whatever the encoding of the file: Excel saves
 * "CSV" in the ANSI code page of Windows and "Unicode text" in UTF-16.
 */
class CsvParserEncodingTest extends TestCase
{
    private const ROWS = [['Prénom', 'Ville'], ['Zoé', 'Orléans'], ['François', 'Besançon']];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function encodings(): iterable
    {
        yield 'UTF-8' => ['UTF-8', ''];
        yield 'UTF-8 with a byte order mark' => ['UTF-8', "\xEF\xBB\xBF"];
        yield 'Windows-1252' => ['Windows-1252', ''];
        yield 'UTF-16 little-endian' => ['UTF-16LE', "\xFF\xFE"];
        yield 'UTF-16 big-endian' => ['UTF-16BE', "\xFE\xFF"];
    }

    #[DataProvider('encodings')]
    public function test_cells_are_read_in_utf_8(string $encoding, string $mark): void
    {
        $csv = "Prénom,Ville\r\nZoé,Orléans\r\nFrançois,Besançon\r\n";

        $this->assertSame(self::ROWS, $this->rows($mark . mb_convert_encoding($csv, $encoding, 'UTF-8')));
    }

    public function test_unicode_text_export_of_a_spreadsheet(): void
    {
        // UTF-16 and tabs, saved with the .csv extension.
        $csv = "Prénom\tVille\r\nZoé\tOrléans\r\nFrançois\tBesançon\r\n";

        $this->assertSame(self::ROWS, $this->rows("\xFF\xFE" . mb_convert_encoding($csv, 'UTF-16LE', 'UTF-8')));
    }

    public function test_quoted_cell_in_utf_16(): void
    {
        $csv = "a,b\n\"x, \"\"y\"\"\nz\",文字😀\n";

        $this->assertSame(
            [['a', 'b'], ["x, \"y\"\nz", '文字😀']],
            $this->rows("\xFF\xFE" . mb_convert_encoding($csv, 'UTF-16LE', 'UTF-8')),
        );
    }

    public function test_large_utf_16_file_is_not_damaged_where_it_is_cut(): void
    {
        // Read by blocks: with rows of an odd number of 16-bit characters
        // the block boundaries fall on both halves of the surrogate pairs.
        foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF"] as $encoding => $mark) {
            $expected = [];
            $csv = '';

            for ($i = 0; $i < 2000; $i++) {
                $row = [(string) $i, str_repeat('😀', 60) . str_repeat('x', $i % 3)];
                $expected[] = $row;
                $csv .= implode(',', $row) . "\n";
            }

            $this->assertSame($expected, $this->rows($mark . mb_convert_encoding($csv, $encoding, 'UTF-8')), $encoding);
        }
    }

    public function test_truncated_utf_16_file_still_gives_valid_text(): void
    {
        $bytes = "\xFF\xFE" . mb_convert_encoding("a,b\nc,😀", 'UTF-16LE', 'UTF-8');

        // Cut in the middle of the last surrogate pair.
        foreach ([1, 2, 3] as $missing) {
            $rows = $this->rows(substr($bytes, 0, -$missing));

            $this->assertSame(['a', 'b'], $rows[0]);
            $this->assertSame('c', $rows[1][0]);
            $this->assertTrue(mb_check_encoding($rows[1][1], 'UTF-8'));
        }
    }

    public function test_only_a_byte_order_mark(): void
    {
        $this->assertSame([], $this->rows("\xFF\xFE"));
        $this->assertSame([], $this->rows("\xEF\xBB\xBF"));
    }

    public function test_every_byte_value_gives_valid_text(): void
    {
        $bytes = '';
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $bytes .= chr($byte);
        }

        $rows = $this->rows("euro,all\n\x80 100," . $bytes . "\n");

        $this->assertSame('€ 100', $rows[1][0]);
        $this->assertTrue(mb_check_encoding($rows[1][1], 'UTF-8'));
        $this->assertStringEndsWith('ûüýþÿ', $rows[1][1]);
    }

    public function test_damaged_character_of_a_marked_utf_8_file_costs_only_itself(): void
    {
        // An export that cut the cell after so many bytes, in the middle
        // of an accented letter; the byte order mark says what the rest is.
        $cell = 'café brûlé, crème' . substr('é', 0, 1);
        $substitute = mb_substitute_character();

        $rows = $this->rows("\xEF\xBB\xBFnom,note\nHélène,\"{$cell}\"\n");

        $this->assertSame([['nom', 'note'], ['Hélène', "café brûlé, crème\u{FFFD}"]], $rows);
        $this->assertSame($substitute, mb_substitute_character());
    }

    public function test_legacy_file_can_be_exported_to_json(): void
    {
        $document = DocumentManager::open(
            $this->file(mb_convert_encoding("Nom,Ville\nZoé,Besançon\n", 'Windows-1252', 'UTF-8')),
            ['ocr' => false],
        );

        $this->assertStringContainsString('Zo\u00e9', json_encode($document, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<list<string>>
     */
    private function rows(string $bytes): array
    {
        $table = (new CsvParser())->parse($this->file($bytes))->getSections()[0]->getElements()[0];
        self::assertInstanceOf(Table::class, $table);
        $rows = [];

        foreach ($table->getRows() as $row) {
            $rows[] = array_map(static fn ($cell): string => $cell->getPlainText(), array_values($row->getCells()));
        }

        return $rows;
    }

    private function file(string $bytes): string
    {
        $path = sys_get_temp_dir() . '/paperdoc_csv_encoding_' . uniqid() . '.csv';
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return $path;
    }
}
