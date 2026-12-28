<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Cast;
use Paperdoc\Support\Memory;
use Paperdoc\Support\Ole2\{Ole2Reader, SummaryInformation};

/**
 * Parser pour les fichiers .xls (Excel 97-2003, format BIFF8 binaire).
 *
 * Stratégie :
 * 1. Ouvrir le fichier OLE2 via le flux « Workbook » (ou « Book »)
 * 2. Lire les enregistrements BIFF8 séquentiellement
 * 3. Collecter les SST (Shared String Table)
 * 4. Collecter les cellules (LABELSST, LABEL, NUMBER, RK, MULRK, FORMULA)
 * 5. Organiser par feuille (BOUNDSHEET) et par ligne/colonne
 *
 * Référence : [MS-XLS] — Excel (.xls) Binary File Format
 */
class XlsParser extends AbstractParser implements ParserInterface
{
    private const RECORD_BOF        = 0x0809;
    private const RECORD_EOF        = 0x000A;
    private const RECORD_BOUNDSHEET = 0x0085;
    private const RECORD_SST        = 0x00FC;
    private const RECORD_CONTINUE   = 0x003C;
    private const RECORD_LABELSST   = 0x00FD;
    private const RECORD_LABEL      = 0x0204;
    private const RECORD_NUMBER     = 0x0203;
    private const RECORD_RK         = 0x027E;
    private const RECORD_MULRK      = 0x00BD;
    private const RECORD_FORMULA    = 0x0006;
    private const RECORD_STRING     = 0x0207;
    private const RECORD_BOOLERR    = 0x0205;

    /** Type, in its BOF record, of a substream holding a chart. */
    private const SUBSTREAM_CHART = 0x0020;

    /** Index of the last column of a BIFF8 sheet (IV); the field holds 16 bits. */
    private const MAX_COLUMN = 255;

    /**
     * Positions a sheet may occupy once laid out as a table for each cell
     * holding a value; the ones beyond that are padding.
     */
    private const MAX_POSITIONS_PER_CELL = 16;

    /**
     * Padding all the sheets of a workbook may take together before the
     * blank columns of the next ones are left out: small sheets keep
     * their exact layout however few cells hold a value, but neither one
     * cell in the last column nor a long list of such sheets makes
     * millions of blank cells.
     */
    private const MAX_PADDING = 50_000;

    /**
     * Padding allowed for the sheets that stay sparse without their blank
     * columns, when PHP has no memory limit to compare them with (about
     * 1 GiB).
     */
    private const MAX_PADDING_WITHOUT_MEMORY_LIMIT = 1_000_000;

    /** The most memory a table cell takes, empty or not (measured: 750 to 832 bytes). */
    private const BYTES_PER_TABLE_CELL = 832;

    /** The same for a row, its cells apart (measured: 340 to 370 bytes). */
    private const BYTES_PER_TABLE_ROW = 384;

    /**
     * Memory never given to a table: at least 4 MiB, and an eighth of the
     * limit. PHP takes memory by blocks of 2 MiB, what earlier work left
     * free in them is counted as available but not always usable, and the
     * list PHP keeps of all objects is copied each time it doubles (up to
     * 6 % of what the cells take, in one piece).
     */
    private const MIN_MEMORY_RESERVE = 4 * 1024 * 1024;
    private const MEMORY_RESERVE_SHARE = 8;

    /** @var string[] */
    private array $sst = [];

    /** @var array<int, array<int, array<int, string>>> sheetIndex → row → col → value */
    private array $cellData = [];

    /** @var string[] Sheet names */
    private array $sheetNames = [];

    /** Padding taken so far by the sheets of the workbook. */
    private int $padding = 0;

    /** Whether a sheet of the workbook was given its blank columns. */
    private bool $hasBlankColumns = false;

    public function supports(string $extension): bool
    {
        return strtolower($extension) === 'xls';
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $ole = Ole2Reader::fromFile($filename);
        $document = new Document('xls');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        $streamName = $ole->hasStream('Workbook', false) ? 'Workbook' : 'Book';

        // Un document vide passerait pour le contenu du fichier.
        if (! $ole->hasStream($streamName, false)) {
            throw new ParserException("Flux Workbook introuvable : {$filename} n'est pas un classeur Excel");
        }

        $stream = $ole->getStream($streamName);
        $this->sst = [];
        $this->cellData = [];
        $this->sheetNames = [];

        try {
            $this->parseRecords($stream);
            $this->extractSummaryInfo($ole, $document);

            try {
                $sections = $this->buildSections(true);
            } catch (ParserException $e) {
                if (! $this->hasBlankColumns) {
                    throw $e;
                }

                // The blank columns of the first sheets may have taken the
                // room the values of this one need.
                $sections = $this->buildSections(false);
            }

            foreach ($sections as $section) {
                $document->addSection($section);
            }
        } finally {
            // The parser is kept by ParserFactory for the whole process:
            // a file it gave up on must not stay in memory with it.
            $this->sst = [];
            $this->cellData = [];
            $this->sheetNames = [];
        }

        return $document;
    }

    /* =============================================================
     | BIFF8 Record Parsing
     |============================================================= */

    private function parseRecords(string $stream): void
    {
        $pos = 0;
        $len = strlen($stream);
        $currentSheet = -1;
        $bofCount = 0;
        $depth = 0;
        $lastFormulaRow = -1;
        $lastFormulaCol = -1;
        $lastFormulaSheet = -1;

        while ($pos + 4 <= $len) {
            $recordType = $this->readUint16($stream, $pos);
            $recordLen = $this->readUint16($stream, $pos + 2);
            $pos += 4;

            if ($pos + $recordLen > $len) {
                break;
            }

            $data = substr($stream, $pos, $recordLen);

            // A substream opened inside a sheet is a chart drawn on it: the
            // cell records it holds are the cached values of its series,
            // not cells of the sheet.
            if ($depth > 1 && $recordType !== self::RECORD_BOF && $recordType !== self::RECORD_EOF) {
                $pos += $recordLen;

                continue;
            }

            switch ($recordType) {
                case self::RECORD_BOF:
                    // Nothing but a chart opens inside another substream:
                    // anything else means that the EOF of the previous one
                    // is missing.
                    if ($this->readUint16($data, 2) !== self::SUBSTREAM_CHART) {
                        $depth = 0;
                    }

                    $depth++;
                    if ($depth === 1) {
                        $bofCount++;
                        if ($bofCount > 1) {
                            $currentSheet++;
                        }
                    }
                    break;

                case self::RECORD_EOF:
                    $depth = max(0, $depth - 1);
                    break;

                case self::RECORD_BOUNDSHEET:
                    if ($recordLen >= 8) {
                        $this->sheetNames[] = $this->readShortBiffString($data, 6);
                    }
                    break;

                case self::RECORD_SST:
                    $this->parseSst($data, $stream, $pos + $recordLen);
                    break;

                case self::RECORD_LABELSST:
                    if ($recordLen >= 10 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $col = $this->readUint16($data, 2);
                        $sstIdx = $this->readUint32($data, 6);
                        $this->storeCell($currentSheet, $row, $col, $this->sst[$sstIdx] ?? '');
                    }
                    break;

                case self::RECORD_LABEL:
                    if ($recordLen >= 8 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $col = $this->readUint16($data, 2);
                        $text = $this->readBiffString($data, 6);
                        $this->storeCell($currentSheet, $row, $col, $text);
                    }
                    break;

                case self::RECORD_NUMBER:
                    if ($recordLen >= 14 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $col = $this->readUint16($data, 2);
                        $val = $this->unpackFloat(substr($data, 6, 8));
                        $this->storeCell($currentSheet, $row, $col, $this->formatNumber($val));
                    }
                    break;

                case self::RECORD_RK:
                    if ($recordLen >= 10 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $col = $this->readUint16($data, 2);
                        $val = $this->decodeRk($this->readUint32($data, 6));
                        $this->storeCell($currentSheet, $row, $col, $this->formatNumber($val));
                    }
                    break;

                case self::RECORD_MULRK:
                    if ($recordLen >= 6 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $firstCol = $this->readUint16($data, 2);
                        $numRks = (int) (($recordLen - 6) / 6);

                        for ($i = 0; $i < $numRks; $i++) {
                            $rkOffset = 4 + $i * 6 + 2;
                            if ($rkOffset + 4 <= $recordLen) {
                                $val = $this->decodeRk($this->readUint32($data, $rkOffset));
                                $this->storeCell($currentSheet, $row, $firstCol + $i, $this->formatNumber($val));
                            }
                        }
                    }
                    break;

                case self::RECORD_FORMULA:
                    if ($recordLen >= 20 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $col = $this->readUint16($data, 2);

                        $byte6 = ord($data[12]);
                        $byte7 = ord($data[13]);

                        if ($byte6 === 0xFF && $byte7 === 0xFF) {
                            $resultType = ord($data[6]);
                            if ($resultType === 0) {
                                $lastFormulaRow = $row;
                                $lastFormulaCol = $col;
                                $lastFormulaSheet = $currentSheet;
                            } elseif ($resultType === 1) {
                                $boolVal = ord($data[8]);
                                $this->storeCell($currentSheet, $row, $col, $boolVal ? 'TRUE' : 'FALSE');
                            }
                        } else {
                            $val = $this->unpackFloat(substr($data, 6, 8));
                            $this->storeCell($currentSheet, $row, $col, $this->formatNumber($val));
                        }
                    }
                    break;

                case self::RECORD_STRING:
                    if ($lastFormulaSheet >= 0) {
                        $text = $this->readBiffString($data, 0);
                        $this->storeCell($lastFormulaSheet, $lastFormulaRow, $lastFormulaCol, $text);
                        $lastFormulaSheet = -1;
                    }
                    break;

                case self::RECORD_BOOLERR:
                    if ($recordLen >= 8 && $currentSheet >= 0) {
                        $row = $this->readUint16($data, 0);
                        $col = $this->readUint16($data, 2);
                        $isError = ord($data[7]);

                        if ($isError === 0) {
                            $this->storeCell($currentSheet, $row, $col, ord($data[6]) ? 'TRUE' : 'FALSE');
                        }
                    }
                    break;
            }

            $pos += $recordLen;
        }
    }

    /**
     * Records a cell, unless its column is one the format does not have:
     * such a record is damaged or hostile, and the table built from the
     * sheet would be widened up to it.
     */
    private function storeCell(int $sheet, int $row, int $col, string $value): void
    {
        if ($col > self::MAX_COLUMN) {
            return;
        }

        $this->cellData[$sheet][$row][$col] = $value;
    }

    /* =============================================================
     | SST (Shared String Table)
     |============================================================= */

    private function parseSst(string $data, string $stream, int $nextPos): void
    {
        if (strlen($data) < 8) {
            return;
        }

        $totalStrings = $this->readUint32($data, 4);
        $pos = 8;
        $dataLen = strlen($data);

        for ($i = 0; $i < $totalStrings; $i++) {
            // A string always starts inside a record, but the formatting
            // runs and phonetic data closing the previous one may run past
            // the end of theirs: what is left to skip carries over to the
            // next CONTINUE record (and past it if need be).
            while ($pos >= $dataLen) {
                $continued = $this->readContinue($stream, $nextPos);

                if ($continued === null) {
                    return;
                }

                $pos -= $dataLen;
                $data = $continued['data'];
                $dataLen = strlen($data);
                $nextPos = $continued['nextPos'];
            }

            if ($pos + 3 > $dataLen) {
                return;
            }

            $charCount = $this->readUint16($data, $pos);
            $flags = ord($data[$pos + 2]);
            $pos += 3;

            $isUnicode = ($flags & 0x01) !== 0;
            $hasExtRst = ($flags & 0x04) !== 0;
            $hasRichText = ($flags & 0x08) !== 0;

            $richTextRuns = 0;
            $extRstSize = 0;

            if ($hasRichText && $pos + 2 <= $dataLen) {
                $richTextRuns = $this->readUint16($data, $pos);
                $pos += 2;
            }

            if ($hasExtRst && $pos + 4 <= $dataLen) {
                $extRstSize = $this->readUint32($data, $pos);
                $pos += 4;
            }

            $byteCount = $isUnicode ? $charCount * 2 : $charCount;

            if ($pos + $byteCount <= $dataLen) {
                $raw = substr($data, $pos, $byteCount);
                $pos += $byteCount;

                if ($isUnicode) {
                    $this->sst[] = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
                } else {
                    $this->sst[] = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
                }
            } else {
                // The characters go on in one or several CONTINUE records.
                // They are gathered as UTF-16 and converted once, so that a
                // surrogate pair cut between two records is put back together.
                $utf16 = '';
                $remaining = $charCount;

                while ($remaining > 0) {
                    if ($pos >= $dataLen) {
                        $continued = $this->readContinue($stream, $nextPos);

                        if ($continued === null) {
                            break;
                        }

                        $data = $continued['data'];
                        $dataLen = strlen($data);
                        $nextPos = $continued['nextPos'];
                        $pos = 0;

                        if ($dataLen === 0) {
                            continue;
                        }

                        // Character data resumes with an option byte of its
                        // own ([MS-XLS] 2.5.293): from there on the string
                        // may be stored with the other character width.
                        $isUnicode = (ord($data[0]) & 0x01) !== 0;
                        $pos = 1;
                    }

                    $unit = $isUnicode ? 2 : 1;
                    $take = min($remaining, intdiv($dataLen - $pos, $unit));

                    if ($take === 0) {
                        // Half a 16-bit character left: the record is damaged.
                        $pos = $dataLen;

                        continue;
                    }

                    $chunk = substr($data, $pos, $take * $unit);
                    $utf16 .= $isUnicode ? $chunk : mb_convert_encoding($chunk, 'UTF-16LE', 'Windows-1252');
                    $pos += $take * $unit;
                    $remaining -= $take;
                }

                $this->sst[] = mb_convert_encoding($utf16, 'UTF-8', 'UTF-16LE');
            }

            $pos += $richTextRuns * 4;
            $pos += $extRstSize;
        }
    }

    /**
     * @return array{data: string, nextPos: int}|null
     */
    private function readContinue(string $stream, int $pos): ?array
    {
        if ($pos + 4 > strlen($stream)) {
            return null;
        }

        $type = $this->readUint16($stream, $pos);
        $len = $this->readUint16($stream, $pos + 2);

        if ($type !== self::RECORD_CONTINUE || $pos + 4 + $len > strlen($stream)) {
            return null;
        }

        return [
            'data' => substr($stream, $pos + 4, $len),
            'nextPos' => $pos + 4 + $len,
        ];
    }

    /* =============================================================
     | Build Table from cell data
     |============================================================= */

    /**
     * One section per sheet holding a value.
     *
     * @return list<Section>
     *
     * @throws ParserException
     */
    private function buildSections(bool $keepBlankColumns): array
    {
        $this->padding = 0;
        $this->hasBlankColumns = false;
        $sections = [];

        foreach ($this->cellData as $sheetIdx => $rows) {
            $sheetName = $this->sheetNames[$sheetIdx] ?? 'Sheet' . ($sheetIdx + 1);
            $table = $this->buildTable($rows, $sheetName, $keepBlankColumns);

            if ($table !== null) {
                $section = new Section($sheetName);
                $section->addElement($table);
                $sections[] = $section;
            }
        }

        return $sections;
    }

    /**
     * @param array<int, array<int, string>> $rows
     *
     * @throws ParserException
     */
    private function buildTable(array $rows, string $sheetName, bool $keepBlankColumns): ?Table
    {
        if ($rows === []) {
            return null;
        }

        ksort($rows);

        // The columns holding a value.
        $columns = [];
        $cellCount = 0;

        foreach ($rows as $cols) {
            $columns += $cols;
            $cellCount += count($cols);
        }

        // Every row gets the same cells, one object per position.
        $width = $columns === [] ? 1 : max(array_keys($columns)) + 1;
        $padding = $this->paddingOf(count($rows) * $width, $cellCount);

        if ($keepBlankColumns && $this->padding + $padding <= self::MAX_PADDING && $this->fits(count($rows), $width)) {
            $layout = range(0, $width - 1);
            $this->hasBlankColumns = $this->hasBlankColumns || $width > count($columns);
        } else {
            // Too many blank cells to give every position one: only the
            // columns that hold a value are kept, in their order (rows
            // without a value are never part of the table).
            ksort($columns);
            $layout = array_keys($columns);
            $padding = $this->paddingOf(count($rows) * count($layout), $cellCount);

            // Values scattered so that no two share a column still need a
            // cell for every crossing.
            if (Memory::limit() === null && $this->padding + $padding > self::MAX_PADDING_WITHOUT_MEMORY_LIMIT) {
                throw $this->tooLarge($sheetName, $rows, $layout, $cellCount);
            }
        }

        $this->padding += $padding;

        $table = new Table();
        $isFirst = true;

        foreach ($rows as $cols) {
            // Checked as the table grows: running out of memory is a fatal
            // error that no caller can catch, and an estimate made for the
            // whole sheet would refuse some that do fit.
            if (! $this->fits(1, count($layout))) {
                throw $this->tooLarge($sheetName, $rows, $layout, $cellCount);
            }

            $row = new TableRow();

            if ($isFirst) {
                $row->setHeader();
                $isFirst = false;
            }

            foreach ($layout as $c) {
                $cell = new TableCell();
                $text = $cols[$c] ?? '';
                $cell->addElement((new Paragraph())->addRun(new TextRun($text)));
                $row->addCell($cell);
            }

            $table->addRow($row);
        }

        return $table;
    }

    /**
     * Blank cells of a table beyond what its values allow it.
     */
    private function paddingOf(int $positions, int $cellCount): int
    {
        return max(0, $positions - self::MAX_POSITIONS_PER_CELL * $cellCount);
    }

    /**
     * Whether that many rows can be built with the memory that is left.
     */
    private function fits(int $rows, int $columns): bool
    {
        $available = Memory::available();

        if ($available === null) {
            return true;
        }

        $reserve = max(self::MIN_MEMORY_RESERVE, intdiv((int) Memory::limit(), self::MEMORY_RESERVE_SHARE));

        return $rows * ($columns * self::BYTES_PER_TABLE_CELL + self::BYTES_PER_TABLE_ROW) + $reserve <= $available;
    }

    /**
     * @param array<int, array<int, string>> $rows
     * @param list<int>                      $layout
     */
    private function tooLarge(string $sheetName, array $rows, array $layout, int $cellCount): ParserException
    {
        return new ParserException(sprintf(
            'Feuille « %s » trop étendue pour être lue comme un tableau : %d cellules réparties sur %d lignes et %d colonnes',
            $sheetName,
            $cellCount,
            count($rows),
            count($layout),
        ));
    }

    /* =============================================================
     | Metadata
     |============================================================= */

    private function extractSummaryInfo(Ole2Reader $ole, Document $document): void
    {
        if (! $ole->hasStream(SummaryInformation::STREAM, false)) {
            return;
        }

        try {
            $summary = SummaryInformation::fromStream($ole->getStream(SummaryInformation::STREAM));

            $title  = $summary->text(SummaryInformation::TITLE);
            $author = $summary->text(SummaryInformation::AUTHOR);
        } catch (\Throwable) {
            // Non-critical
            return;
        }

        if ($title !== null) {
            $document->setTitle($title);
        }

        if ($author !== null) {
            $document->setMetadata('author', $author);
        }
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    private function readBiffString(string $data, int $offset): string
    {
        if ($offset + 3 > strlen($data)) {
            return '';
        }

        $charCount = $this->readUint16($data, $offset);
        $flags = ord($data[$offset + 2]);
        $start = $offset + 3;

        $isUnicode = ($flags & 0x01) !== 0;
        $byteCount = $isUnicode ? $charCount * 2 : $charCount;

        if ($start + $byteCount > strlen($data)) {
            $byteCount = strlen($data) - $start;
        }

        $raw = substr($data, $start, $byteCount);

        if ($isUnicode) {
            return mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        }

        return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    /**
     * String whose length is held in one byte (ShortXLUnicodeString),
     * the form of a sheet name in BOUNDSHEET.
     */
    private function readShortBiffString(string $data, int $offset): string
    {
        if ($offset + 2 > strlen($data)) {
            return '';
        }

        $charCount = ord($data[$offset]);
        $isUnicode = (ord($data[$offset + 1]) & 0x01) !== 0;
        $raw = substr($data, $offset + 2, $isUnicode ? $charCount * 2 : $charCount);

        if ($isUnicode) {
            return mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        }

        return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    private function decodeRk(int $rk): float
    {
        $isDiv100 = ($rk & 0x01) !== 0;
        $isInt = ($rk & 0x02) !== 0;

        if ($isInt) {
            $val = (float) ($rk >> 2);

            if ($rk & 0x80000000) {
                $val -= 1073741824.0;
            }
        } else {
            $packed = pack('VV', 0, $rk & 0xFFFFFFFC);
            $val = $this->unpackFloat($packed);
        }

        return $isDiv100 ? $val / 100.0 : $val;
    }

    /**
     * Text of a number as a spreadsheet shows it: 15 significant digits,
     * which is what hides the binary noise of a double (1234567.89 is
     * stored as 1234567.8899999999), in plain notation as long as the
     * magnitude allows.
     *
     * The forms it gives are the ones XlsRenderer stores as numbers again,
     * integers of 16 digits or more apart.
     */
    private function formatNumber(float $val): string
    {
        // Spelled out: sprintf() drops the sign of -INF before PHP 8.4.
        if (! is_finite($val)) {
            return is_nan($val) ? 'NaN' : ($val > 0 ? 'INF' : '-INF');
        }

        $abs = abs($val);

        // Integers a double holds exactly (below 2^53). The range is checked
        // first: casting a larger float to int is undefined, and reported
        // as such from PHP 8.5 on.
        if ($abs < 9007199254740992.0 && floor($val) === $val) {
            return (string) (int) $val;
        }

        // "H" is "G" whatever the decimal separator of the locale.
        if ($abs >= 1e21 || $abs < 1e-10) {
            return sprintf('%.15H', $val);
        }

        // The digits that identify the double, then zeros: 18 digits typed
        // in a spreadsheet are 15 digits and three zeros, where the exact
        // value of the double ends with others (...344992 for ...345000).
        if ($abs >= 1e15) {
            $text = sprintf('%.*H', -1, $val);

            return preg_match('/^(-?\d)\.(\d+)E\+(\d+)$/D', $text, $m) === 1
                ? $m[1] . str_pad($m[2], (int) $m[3], '0')
                : $text;
        }

        $decimals = max(0, 14 - (int) floor(log10($abs)));
        $text = sprintf('%.' . $decimals . 'F', $val);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function unpackFloat(string $bin): float
    {
        $parts = unpack('d', $bin);
        if ($parts === false || ! isset($parts[1])) {
            return 0.0;
        }

        return Cast::asFloat($parts[1]);
    }

    private function readUint16(string $data, int $offset): int
    {
        if ($offset + 2 > strlen($data)) {
            return 0;
        }

        $parts = unpack('v', substr($data, $offset, 2));
        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            return 0;
        }

        return $parts[1];
    }

    private function readUint32(string $data, int $offset): int
    {
        if ($offset + 4 > strlen($data)) {
            return 0;
        }

        $parts = unpack('V', substr($data, $offset, 4));
        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            return 0;
        }

        return $parts[1];
    }
}
