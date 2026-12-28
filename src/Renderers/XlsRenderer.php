<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Ole2\Ole2Writer;
use Paperdoc\Support\Spreadsheet\{CellValue, SheetNames};

/**
 * Renderer XLS natif (Excel 97-2003 BIFF8).
 *
 * Produit des fichiers .xls valides conformes à [MS-XLS]
 * en utilisant des enregistrements BIFF8 dans un flux OLE2 « Workbook ».
 * Pas de dépendance tierce.
 */
class XlsRenderer extends AbstractRenderer
{
    private const RECORD_BOF        = 0x0809;
    private const RECORD_EOF        = 0x000A;
    private const RECORD_CODEPAGE   = 0x0042;
    private const RECORD_WINDOW1    = 0x003D;
    private const RECORD_FONT       = 0x0031;
    private const RECORD_XF         = 0x00E0;
    private const RECORD_STYLE      = 0x0293;
    private const RECORD_BOUNDSHEET = 0x0085;
    private const RECORD_DIMENSION  = 0x0200;
    private const RECORD_SST        = 0x00FC;
    private const RECORD_CONTINUE   = 0x003C;
    private const RECORD_LABELSST   = 0x00FD;
    private const RECORD_NUMBER     = 0x0203;

    /** Largest payload of a record ([MS-XLS] 2.1.4); its length is a 16-bit field. */
    private const MAX_RECORD_DATA = 8224;

    /** Rows of a BIFF8 sheet: the row index of a cell is a 16-bit field. */
    private const MAX_ROWS = 65536;

    /** Columns of a BIFF8 sheet (A to IV). */
    private const MAX_COLUMNS = 256;

    /** Characters (UTF-16 code units) Excel accepts in one cell. */
    private const MAX_CELL_LENGTH = 32767;


    public function getFormat(): string { return 'xls'; }

    public function render(DocumentInterface $document): string
    {
        return $this->buildXls($document);
    }

    public function save(DocumentInterface $document, string $filename): void
    {
        $this->ensureDirectoryWritable($filename);
        $this->writeFile($filename, $this->buildXls($document));
    }

    /* =============================================================
     | Builder
     |============================================================= */

    /**
     * @throws RendererException
     */
    private function buildXls(DocumentInterface $document): string
    {
        $sheets = $this->collectSheets($document);
        $sst    = $this->buildSst($sheets);

        $workbook = $this->buildWorkbookGlobals($sheets, $sst);

        foreach ($sheets as $sheet) {
            $workbook .= $this->buildSheet($sheet, $sst);
        }

        $writer = new Ole2Writer();
        $writer->addStream('Workbook', $workbook);

        return $writer->build();
    }

    /* =============================================================
     | Sheet Collection
     |============================================================= */

    /**
     * @return array<int, array{name: string, rows: array<int, array<int, string>>}>
     *
     * @throws RendererException
     */
    private function collectSheets(DocumentInterface $document): array
    {
        $sheets = [];
        $names = new SheetNames();

        foreach ($document->getSections() as $section) {
            $rows = [];

            // A sheet has rows and nothing else: headings, list items,
            // code lines and quoted paragraphs each take one, like
            // paragraphs do.
            foreach ($this->flattenBlocks($section->getElements()) as $element) {
                if ($element instanceof Table) {
                    foreach ($element->getRows() as $row) {
                        $cells = [];
                        foreach ($row->getCells() as $cell) {
                            $cells[] = $this->textOfCell($cell);
                        }
                        $rows[] = $cells;
                    }
                } elseif ($element instanceof Paragraph) {
                    $text = $element->getPlainText();
                    if (trim($text) !== '') {
                        $rows[] = [$text];
                    }
                }
            }

            if (! empty($rows)) {
                $name = $names->add($section->getName(), count($sheets) + 1);
                $this->assertSheetFits($name, $rows);
                $sheets[] = ['name' => $name, 'rows' => $rows];
            }
        }

        if (empty($sheets)) {
            $sheets[] = ['name' => 'Sheet1', 'rows' => [['']]];
        }

        return $sheets;
    }

    /**
     * Refuses what a BIFF8 sheet cannot hold. Its row, column and length
     * fields are 16 bits wide (8 for the column of some records): written
     * anyway, a value beyond them wraps around, and row 65 537 silently
     * replaces row 1.
     *
     * @param array<int, array<int, string>> $rows
     *
     * @throws RendererException
     */
    private function assertSheetFits(string $name, array $rows): void
    {
        if (count($rows) > self::MAX_ROWS) {
            throw RendererException::forFormat('xls', sprintf(
                'sheet "%s" has %d rows, the format holds %d per sheet',
                $name,
                count($rows),
                self::MAX_ROWS,
            ));
        }

        foreach ($rows as $rowIdx => $row) {
            if (count($row) > self::MAX_COLUMNS) {
                throw RendererException::forFormat('xls', sprintf(
                    'row %d of sheet "%s" has %d cells, the format holds %d columns',
                    $rowIdx + 1,
                    $name,
                    count($row),
                    self::MAX_COLUMNS,
                ));
            }

            foreach ($row as $value) {
                // UTF-8 never takes fewer bytes than UTF-16 takes code
                // units: only a long text needs to be measured.
                if (strlen($value) > self::MAX_CELL_LENGTH && $this->utf16Length($value) > self::MAX_CELL_LENGTH) {
                    throw RendererException::forFormat('xls', sprintf(
                        'a cell in row %d of sheet "%s" has %d characters, the format holds %d per cell',
                        $rowIdx + 1,
                        $name,
                        $this->utf16Length($value),
                        self::MAX_CELL_LENGTH,
                    ));
                }
            }
        }
    }

    /* =============================================================
     | SST (Shared String Table)
     |============================================================= */

    /**
     * Build SST index map: unique string → SST index.
     *
     * @param array<int, array{name: string, rows: array<int, array<int, string>>}> $sheets
     * @return array{strings: list<string>, index: array<int|string, int>}
     */
    private function buildSst(array $sheets): array
    {
        /** @var list<string> $strings */
        $strings = [];
        /** @var array<int|string, int> $index (PHP turns the key "12" into the integer 12) */
        $index   = [];

        foreach ($sheets as $sheet) {
            foreach ($sheet['rows'] as $row) {
                foreach ($row as $value) {
                    if (! CellValue::isNumber($value) && ! isset($index[$value])) {
                        $index[$value] = count($strings);
                        $strings[] = $value;
                    }
                }
            }
        }

        return ['strings' => $strings, 'index' => $index];
    }

    /* =============================================================
     | Workbook Globals
     |============================================================= */

    /**
     * @param array<int, array{name: string, rows: array<int, array<int, string>>}> $sheets
     * @param array{strings: list<string>, index: array<int|string, int>} $sst
     */
    private function buildWorkbookGlobals(array $sheets, array $sst): string
    {
        $data = '';

        // BOF — workbook globals
        $data .= $this->biffRecord(self::RECORD_BOF,
            pack('v', 0x0600) . pack('v', 0x0005) . pack('v', 0x0DBB) . pack('v', 0x07CC)
            . str_repeat("\x00", 6)
        );

        // CODEPAGE — UTF-16
        $data .= $this->biffRecord(self::RECORD_CODEPAGE, pack('v', 0x04B0));

        // WINDOW1 (minimal)
        $data .= $this->biffRecord(self::RECORD_WINDOW1,
            pack('v', 0) . pack('v', 0) . pack('v', 0x3A98) . pack('v', 0x1B58)
            . pack('v', 0x0038) . pack('v', 0) . pack('v', 0) . pack('v', 1)
        );

        // 5 default FONTs
        for ($i = 0; $i < 5; $i++) {
            $fontName = 'Calibri';
            $data .= $this->biffRecord(self::RECORD_FONT,
                pack('v', 200)          // dyHeight (10pt * 20)
                . pack('v', 0)          // grbit
                . pack('v', 0x7FFF)     // icv (default)
                . pack('v', 400)        // bls (normal weight)
                . pack('v', 0)          // sss
                . pack('C', 0)          // uls
                . pack('C', 0)          // bFamily
                . pack('C', 0)          // bCharSet
                . pack('C', 0)          // reserved
                . $this->biffString($fontName)
            );
        }

        // 21 default XF records (minimum for Excel to open cleanly)
        for ($i = 0; $i < 21; $i++) {
            $data .= $this->biffRecord(self::RECORD_XF,
                pack('v', 0)            // ifnt
                . pack('v', 0)          // ifmt
                . pack('v', ($i < 16) ? 0xFFF5 : 0x0001) // fLocked/hidden/style
                . pack('v', 0x20)       // alignment
                . pack('v', 0)          // rotation
                . pack('v', 0)          // text properties
                . pack('V', 0)          // borders
                . pack('V', 0)          // more borders
                . pack('V', 0x20C0)     // pattern/colours
            );
        }

        // STYLE for default (index 0)
        $data .= $this->biffRecord(self::RECORD_STYLE,
            pack('v', 0x8000) . pack('C', 0) . pack('C', 0xFF)
        );

        // BOUNDSHEET records (offsets patched after building)
        $boundsheetPositions = [];
        foreach ($sheets as $sheet) {
            $boundsheetPositions[] = strlen($data);
            $data .= $this->biffRecord(self::RECORD_BOUNDSHEET,
                pack('V', 0)            // lbPlyPos — placeholder, patched later
                . pack('C', 0)          // visibility
                . pack('C', 0)          // sheet type (worksheet)
                . $this->biffString($sheet['name'])
            );
        }

        // SST record
        $totalRefs = 0;
        foreach ($sheets as $sheet) {
            foreach ($sheet['rows'] as $row) {
                foreach ($row as $value) {
                    if (! CellValue::isNumber($value)) {
                        $totalRefs++;
                    }
                }
            }
        }

        $data .= $this->buildSstRecords($sst['strings'], $totalRefs);

        // EOF
        $data .= $this->biffRecord(self::RECORD_EOF, '');

        $globalsLen = strlen($data);

        // Patch BOUNDSHEET offsets
        $sheetOffset = $globalsLen;
        foreach ($sheets as $i => $sheet) {
            $pos = $boundsheetPositions[$i] + 4; // skip record header
            $data = substr_replace($data, pack('V', $sheetOffset), $pos, 4);
            $sheetOffset += strlen($this->buildSheet($sheet, $sst));
        }

        return $data;
    }

    /* =============================================================
     | Sheet Data
     |============================================================= */

    /**
     * @param array{name: string, rows: array<int, array<int, string>>} $sheet
     * @param array{strings: list<string>, index: array<int|string, int>} $sst
     */
    private function buildSheet(array $sheet, array $sst): string
    {
        $data = '';

        // BOF — worksheet
        $data .= $this->biffRecord(self::RECORD_BOF,
            pack('v', 0x0600) . pack('v', 0x0010) . pack('v', 0x0DBB) . pack('v', 0x07CC)
            . str_repeat("\x00", 6)
        );

        // DIMENSION
        $rows = $sheet['rows'];
        $maxCol = 0;
        foreach ($rows as $row) {
            $maxCol = max($maxCol, count($row));
        }

        $data .= $this->biffRecord(self::RECORD_DIMENSION,
            pack('V', 0)                    // first row
            . pack('V', count($rows))       // last row + 1
            . pack('v', 0)                  // first col
            . pack('v', $maxCol)            // last col + 1
            . pack('v', 0)                  // reserved
        );

        // Cell records
        foreach ($rows as $rowIdx => $cells) {
            foreach ($cells as $colIdx => $value) {
                if (CellValue::isNumber($value)) {
                    // NUMBER record
                    $data .= $this->biffRecord(self::RECORD_NUMBER,
                        pack('v', $rowIdx)
                        . pack('v', $colIdx)
                        . pack('v', 0)      // XF index
                        . pack('d', (float) $value)
                    );
                } else {
                    // LABELSST record
                    $sstIdx = $sst['index'][$value] ?? 0;
                    $data .= $this->biffRecord(self::RECORD_LABELSST,
                        pack('v', $rowIdx)
                        . pack('v', $colIdx)
                        . pack('v', 0)      // XF index
                        . pack('V', $sstIdx)
                    );
                }
            }
        }

        // EOF
        $data .= $this->biffRecord(self::RECORD_EOF, '');

        return $data;
    }

    /* =============================================================
     | BIFF8 Helpers
     |============================================================= */

    /**
     * @throws RendererException
     */
    private function biffRecord(int $type, string $data): string
    {
        // Past the limit a reader rejects the record; past 65 535 bytes
        // the length wraps around and every following record is read
        // from the wrong place.
        if (strlen($data) > self::MAX_RECORD_DATA) {
            throw RendererException::forFormat('xls', sprintf(
                'record 0x%04X of %d bytes exceeds the %d bytes of a BIFF8 record',
                $type,
                strlen($data),
                self::MAX_RECORD_DATA,
            ));
        }

        return pack('v', $type) . pack('v', strlen($data)) . $data;
    }

    /**
     * The shared string table: an SST record followed by as many
     * CONTINUE records as the strings need ([MS-XLS] 2.4.265).
     *
     * A record may end between two strings or inside the characters of
     * one, never inside the 3-byte header of a string; characters that
     * resume in the next record are preceded by their option byte again
     * ([MS-XLS] 2.5.293).
     *
     * @param list<string> $strings
     *
     * @throws RendererException
     */
    private function buildSstRecords(array $strings, int $totalRefs): string
    {
        $records = '';
        $type    = self::RECORD_SST;
        $payload = pack('V', $totalRefs) . pack('V', count($strings));

        foreach ($strings as $str) {
            $isAscii = mb_check_encoding($str, 'ASCII');
            $chars   = $isAscii ? $str : mb_convert_encoding($str, 'UTF-16LE', 'UTF-8');
            $unit    = $isAscii ? 1 : 2;
            $flags   = pack('C', $isAscii ? 0x00 : 0x01);
            $length  = strlen($chars);

            // Room for the header and the first character, which takes 4
            // bytes when it is a surrogate pair.
            if (strlen($payload) + 3 + min($length, $isAscii ? 1 : 4) > self::MAX_RECORD_DATA) {
                $records .= $this->biffRecord($type, $payload);
                $type     = self::RECORD_CONTINUE;
                $payload  = '';
            }

            // The length is a number of UTF-16 code units, not of
            // characters: an emoji counts for two.
            $payload .= pack('v', intdiv($length, $unit)) . $flags;

            for ($offset = 0; $offset < $length;) {
                $room  = self::MAX_RECORD_DATA - strlen($payload);
                $room -= $room % $unit;

                // The two halves of a surrogate pair stay in one record.
                if ($unit === 2 && $room >= 2 && $offset + $room < $length
                    && (ord($chars[$offset + $room - 1]) & 0xFC) === 0xD8) {
                    $room -= 2;
                }

                if ($room <= 0) {
                    $records .= $this->biffRecord($type, $payload);
                    $type     = self::RECORD_CONTINUE;
                    $payload  = $flags;

                    continue;
                }

                $payload .= substr($chars, $offset, $room);
                $offset  += $room;
            }
        }

        return $records . $this->biffRecord($type, $payload);
    }

    /**
     * BIFF8 byte string (used for sheet names, font names).
     * Format: charCount(1 byte) + flags(1 byte) + chars
     */
    private function biffString(string $str): string
    {
        $len = strlen($str);

        if ($len <= 255 && mb_check_encoding($str, 'ASCII')) {
            return pack('C', $len) . pack('C', 0x00) . $str;
        }

        $utf16 = mb_convert_encoding($str, 'UTF-16LE', 'UTF-8');

        return pack('C', intdiv(strlen($utf16), 2)) . pack('C', 0x01) . $utf16;
    }

    /**
     * Length of a text in UTF-16 code units, the unit of every length
     * field of the format.
     */
    private function utf16Length(string $str): int
    {
        return intdiv(strlen(mb_convert_encoding($str, 'UTF-16LE', 'UTF-8')), 2);
    }
}
