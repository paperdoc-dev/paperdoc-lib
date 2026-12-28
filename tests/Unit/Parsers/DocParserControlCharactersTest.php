<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Parsers\DocParser;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};
use Paperdoc\Tests\Support\BuildsWordDocuments;

/**
 * In the text of a .doc, control characters are structure ([MS-DOC]
 * 2.4.3, 2.8.25): 0x13/0x14/0x15 delimit the instruction and the result
 * of a field, 0x07 ends a table cell or a table row, 0x0B is a manual
 * line break, 0x0C a page or section break. Deleting them glued cells,
 * rows and the next paragraph together and left field instructions in
 * the text.
 */
class DocParserControlCharactersTest extends TestCase
{
    use BuildsWordDocuments;

    private const IN_TABLE = "\x16\x24\x01";               // sprmPFInTable = 1
    private const ROW_END  = "\x16\x24\x01\x17\x24\x01";   // sprmPFInTable = 1, sprmPFTtp = 1

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_doc_controls_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->tmpDir);
    }

    /* =============================================================
     | Fields
     |============================================================= */

    public function test_field_instruction_is_dropped_and_its_result_kept(): void
    {
        $elements = $this->parse($this->buildWordDocument([[
            "A paragraph with a \x13 HYPERLINK \"http://example.com/page\"\x01\x14link text\x15 inside.\r",
            false,
        ]]));

        $this->assertSame(['A paragraph with a link text inside.'], $elements);
    }

    public function test_nested_fields_and_fields_without_result(): void
    {
        $elements = $this->parse($this->buildWordDocument([[
            "Total: \x13 IF \x13 PAGE \x141\x15 = 1 \"one\" \"many\" \x14one page\x15."
            . "\x13 XE \"index entry\" \x15\r"
            . "\x13 TOC \\o \x14Chapter 1\t\x13 PAGEREF _Toc1 \x142\x15\rChapter 2\t\x13 PAGEREF _Toc2 \x145\x15\r\x15"
            . "Body.\r",
            false,
        ]]));

        $this->assertSame(['Total: one page.', "Chapter 1\t2", "Chapter 2\t5", 'Body.'], $elements);
    }

    public function test_unterminated_field_does_not_swallow_the_document(): void
    {
        $elements = $this->parse($this->buildWordDocument([[
            "Before.\rA \x13 DATE \x1412 March\rNext paragraph.\rLast paragraph.\r",
            false,
        ]]));

        $this->assertSame(['Before.', 'A 12 March', 'Next paragraph.', 'Last paragraph.'], $elements);
    }

    public function test_thousands_of_nested_fields_cost_no_more_than_their_text(): void
    {
        // 100 000 open fields in a 200 KB file: copying the text at each
        // level took hundreds of megabytes.
        $count = 100_000;
        $unterminated = $this->buildWordDocument([[str_repeat("\x13a", $count) . "\r", true]]);
        $nested = $this->buildWordDocument([[str_repeat("\x13XE\x14b", $count) . str_repeat("\x15", $count) . "\r", true]]);

        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertTrue([str_repeat('a', $count)] === $this->parse($unterminated));
        $this->assertTrue([str_repeat('b', $count)] === $this->parse($nested));
        $this->assertLessThan(50_000_000, memory_get_peak_usage() - $before);
    }

    /* =============================================================
     | Breaks and special characters
     |============================================================= */

    public function test_manual_line_break_stays_inside_its_paragraph(): void
    {
        $elements = $this->parse($this->buildWordDocument([["Line one\x0BLine two\rNext\r", false]]));

        $this->assertSame(["Line one\nLine two", 'Next'], $elements);
    }

    public function test_page_break_ends_the_paragraph(): void
    {
        $elements = $this->parse($this->buildWordDocument([["End of page one\x0CStart of page two\r", true]]));

        $this->assertSame(['End of page one', 'Start of page two'], $elements);
    }

    public function test_hyphens_and_object_anchors(): void
    {
        // 0x1E non-breaking hyphen, 0x1F optional hyphen, 0x01 picture,
        // 0x08 drawing, 0x02 footnote reference, 0x05 comment reference.
        $elements = $this->parse($this->buildWordDocument([[
            "non\x1Ebreaking, op\x1Ftional, picture\x01, drawing\x08, note\x02, comment\x05.\r",
            true,
        ]]));

        $this->assertSame(['non-breaking, optional, picture, drawing, note, comment.'], $elements);
    }

    /* =============================================================
     | Tables
     |============================================================= */

    public function test_table_rows_come_from_the_paragraph_properties(): void
    {
        $elements = $this->parse($this->buildWordDocument(
            [[
                "Before table.\r"
                . "Name\x07Age\x07City\x07\x07"
                . "Alice\x07\x07Paris\x07\x07"
                . "one\rtwo\x07\x07\x07\x07"
                . "After table.\r",
                false,
            ]],
            [
                [14, ''],
                [5, self::IN_TABLE], [4, self::IN_TABLE], [5, self::IN_TABLE], [1, self::ROW_END],
                [6, self::IN_TABLE], [1, self::IN_TABLE], [6, self::IN_TABLE], [1, self::ROW_END],
                [4, self::IN_TABLE], [4, self::IN_TABLE], [1, self::IN_TABLE], [1, self::IN_TABLE], [1, self::ROW_END],
                [13, ''],
            ],
        ));

        $this->assertSame([
            'Before table.',
            [
                ['Name', 'Age', 'City'],
                ['Alice', '', 'Paris'],          // the empty cell is not a row end
                [['one', 'two'], '', ''],
            ],
            'After table.',
        ], $elements);
    }

    public function test_table_in_single_byte_text_with_other_properties_around_the_flags(): void
    {
        // sprmPChgTabsPapx (one size byte) before the flags, sprmTDefTable
        // (two size bytes, counting one more than what follows) after
        // them: every operand has to be skipped by its own rule.
        $tabs = "\x0D\xC6\x03\x00\x01\x02";
        $tableDefinition = "\x08\xD6" . pack('v', 5) . "\x02\x00\x00\x00";
        $rowEnd = $tabs . self::ROW_END . $tableDefinition;

        $elements = $this->parse($this->buildWordDocument(
            [["café\x07thé\x07\x07\x07\x07\x07End.\r", true]],
            [
                [5, $tabs . self::IN_TABLE], [4, self::IN_TABLE], [1, $rowEnd],
                [1, self::IN_TABLE], [1, self::IN_TABLE], [1, $rowEnd],
                [5, ''],
            ],
        ));

        $this->assertSame([[['café', 'thé'], ['', '']], 'End.'], $elements);
    }

    public function test_row_properties_stored_in_the_data_stream(): void
    {
        // sprmPHugePapx: the properties did not fit in the page and live
        // in the Data stream, behind their 16-bit size.
        $data = str_repeat("\x00", 10) . pack('v', strlen(self::ROW_END)) . self::ROW_END;
        $huge = "\x46\x66" . pack('V', 10);

        $elements = $this->parse($this->buildWordDocument(
            [["A\x07\x07B\x07\x07\x07\x07Tail\r", false]],
            [
                [2, self::IN_TABLE], [1, self::IN_TABLE], [2, self::IN_TABLE], [1, $huge],
                [1, self::IN_TABLE], [1, $huge],
                [5, ''],
            ],
            ['Data' => $data],
        ));

        $this->assertSame([[['A', '', 'B'], ['']], 'Tail'], $elements);
    }

    public function test_two_tables_separated_by_a_paragraph(): void
    {
        $elements = $this->parse($this->buildWordDocument(
            [["A\x07\x07Between.\rB\x07\x07", false]],
            [[2, self::IN_TABLE], [1, self::ROW_END], [9, ''], [2, self::IN_TABLE], [1, self::ROW_END]],
        ));

        $this->assertSame([[['A']], 'Between.', [['B']]], $elements);
    }

    public function test_without_paragraph_properties_cells_and_rows_stay_apart(): void
    {
        $elements = $this->parse($this->buildWordDocument([[
            "Name\x07Age\x07City\x07\x07Alice\x0730\x07Paris\x07\x07After table paragraph.\r",
            false,
        ]]));

        $this->assertSame(["Name\tAge\tCity", "Alice\t30\tParis", 'After table paragraph.'], $elements);
    }

    public function test_stray_marker_characters_do_not_create_rows(): void
    {
        // 0x1C and 0x1D are not Word characters, but nothing prevents a
        // file from containing them.
        $elements = $this->parse($this->buildWordDocument(
            [["a\x1Cb\x1Dc\rX\x07\x07", false]],
            [[6, ''], [2, self::IN_TABLE], [1, self::ROW_END]],
        ));

        $this->assertSame(['abc', [['X']]], $elements);
    }

    public function test_stray_marker_characters_without_any_table(): void
    {
        $this->assertSame(['abc'], $this->parse($this->buildWordDocument([["a\x1Cb\x1Dc\r", false]])));
    }

    public function test_stray_marker_characters_in_text_found_without_a_piece_table(): void
    {
        // lcbClx = 0: the text is looked for behind the FIB.
        $bin = $this->buildWordDocument([["Text with a \x1C stray \x1D character in it.\r", false]]);
        $reader = new Ole2Reader($bin);
        $bin = (new Ole2Writer())
            ->addStream('1Table', $reader->getStream('1Table'))
            ->addStream('WordDocument', substr_replace($reader->getStream('WordDocument'), pack('V', 0), 0x1A6, 4))
            ->build();

        $this->assertSame(['Text with a  stray  character in it.'], $this->parse($bin));
    }

    public function test_tables_of_a_file_written_by_libreoffice(): void
    {
        $elements = $this->elements(
            (new DocParser())->parse(dirname(__DIR__, 2) . '/Fixtures/Doc/libreoffice-mixed-scripts.doc')
        );

        $this->assertSame([
            'Quarterly report — café déjà vu',
            'Привет, мир! Это абзац на русском языке.',
            '日本語のテキスト、中文文本。',
            'Second paragraph in English with a link text inside.',
            [
                ['Name', 'Age', 'City'],
                ['Alice', '', 'Paris'],
                ['', '30', 'Lyon'],
            ],
            'After table paragraph.',
            "Line one\nLine two",
        ], $elements);
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * @return list<string|list<list<string|list<string>>>>
     */
    private function parse(string $bin): array
    {
        $path = $this->tmpDir . '/' . uniqid('doc_', true) . '.doc';
        file_put_contents($path, $bin);

        return $this->elements((new DocParser())->parse($path));
    }

    /**
     * Paragraphs as their text, tables as rows of cells; a cell is its
     * text, or the list of its paragraphs when it has several.
     *
     * @return list<string|list<list<string|list<string>>>>
     */
    private function elements(\Paperdoc\Contracts\DocumentInterface $document): array
    {
        $elements = [];

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $elements[] = $element->getPlainText();

                    continue;
                }

                $this->assertInstanceOf(Table::class, $element);
                $rows = [];

                foreach ($element->getRows() as $row) {
                    $cells = [];

                    foreach ($row->getCells() as $cell) {
                        $paragraphs = [];

                        foreach ($cell->getElements() as $paragraph) {
                            $this->assertInstanceOf(Paragraph::class, $paragraph);
                            $paragraphs[] = $paragraph->getPlainText();
                        }

                        $cells[] = count($paragraphs) === 1 ? $paragraphs[0] : $paragraphs;
                    }

                    $rows[] = $cells;
                }

                $elements[] = $rows;
            }
        }

        return $elements;
    }
}
