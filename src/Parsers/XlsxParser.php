<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\{Archive, Memory};

/**
 * Parser XLSX natif utilisant ZipArchive + XML.
 *
 * Les fichiers .xlsx sont des archives ZIP contenant du XML
 * au format Office Open XML (SpreadsheetML).
 * Chaque feuille est stockée dans xl/worksheets/sheet{n}.xml.
 *
 * @phpstan-type Relationship array{type: string, target: string}
 * @phpstan-type SheetValues array{rowCount: int, cellCount: int, rows: array<int, non-empty-array<int, string>>}
 * @phpstan-type SheetShape array{name: string, rowCount: int, cellCount: int, rows: array<int, non-empty-array<int, string>>, width: int, columns: list<int>, padding: int}
 */
class XlsxParser extends AbstractParser implements ParserInterface
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var array<int, string> Shared strings table, without its empty strings */
    private array $sharedStrings = [];

    /** Entries of the shared strings table, empty ones included. */
    private int $sharedStringCount = 0;

    /**
     * Name of the shared strings part when the table could not be loaded:
     * the part is missing, empty, not well-formed or carries a DOCTYPE.
     */
    private ?string $missingSharedStrings = null;

    /** @var array<int, array{name: string, path: string}> */
    private array $sheets = [];

    public function supports(string $extension): bool
    {
        return in_array(strtolower($extension), ['xlsx'], true);
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $zip = $this->openArchive($filename, 'XLSX');

        $document = new Document('xlsx');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        try {
            $rels = $this->loadRelationships($zip, 'xl/_rels/workbook.xml.rels');

            $this->loadSharedStrings($zip, $this->sharedStringsPath($rels));
            $this->loadWorkbook($zip, $rels);
            $this->extractMetadata($zip, $document);

            foreach ($this->parseSheets($zip) as $section) {
                $document->addSection($section);
            }

            $this->extractImages($zip, $document);
        } finally {
            $zip->close();
            $this->sharedStrings = [];
            $this->sharedStringCount = 0;
            $this->missingSharedStrings = null;
            $this->sheets = [];
        }

        return $document;
    }

    /**
     * The workbook part, its relationships or a sheet; null when the
     * package has no such part.
     *
     * One that is there but empty, not well-formed or carrying a DOCTYPE
     * is not skipped like a missing one: the workbook would come back
     * without its sheets, or with one in the place of another, and look
     * intact.
     *
     * @throws ParserException
     */
    private function loadPart(\ZipArchive $zip, string $name): ?\DOMDocument
    {
        $dom = Archive::xml($zip, $name);

        if ($dom === null && Archive::has($zip, $name)) {
            throw $this->unreadablePart($name);
        }

        return $dom;
    }

    private function unreadablePart(string $name): ParserException
    {
        return new ParserException("Partie {$name} illisible dans le fichier XLSX");
    }

    /* =============================================================
     | Shared Strings (xl/sharedStrings.xml)
     |============================================================= */

    /**
     * Name of the shared strings part, which only the relationships of
     * the workbook know: xl/sharedStrings.xml is a habit, not a rule.
     *
     * @param array<string, Relationship> $rels
     */
    private function sharedStringsPath(array $rels): string
    {
        foreach ($rels as $rel) {
            // Two namespaces exist for the type (transitional and strict).
            if (str_ends_with($rel['type'], '/sharedStrings')) {
                return $this->resolveTarget($rel['target']);
            }
        }

        return 'xl/sharedStrings.xml';
    }

    private function loadSharedStrings(\ZipArchive $zip, string $path): void
    {
        $this->sharedStrings = [];
        $this->sharedStringCount = 0;
        $dom = Archive::xml($zip, $path);

        // A workbook of numbers does not need the part: that it is
        // missing or cannot be read is reported by the first cell that
        // refers to it.
        $this->missingSharedStrings = $dom === null ? $path : null;

        if ($dom === null || $dom->documentElement === null) {
            return;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('s', self::NS_MAIN);

        foreach ($this->childElements($dom->documentElement, 'si') as $si) {
            $text = $this->richText($xpath, $si);

            if ($text !== '') {
                $this->sharedStrings[$this->sharedStringCount] = $text;
            }

            $this->sharedStringCount++;
        }
    }

    /**
     * Text of a string item (`<si>`) or of an inline string (`<is>`): its
     * own `<t>`, or the `<t>` of each of its runs when it is formatted.
     *
     * The `<t>` of a phonetic run (`<rPh>`, the reading Excel records for
     * Japanese text) is a pronunciation aid, not part of the cell.
     */
    private function richText(\DOMXPath $xpath, \DOMElement $string): string
    {
        $text = '';

        foreach ($this->queryElements($xpath, 's:t | s:r/s:t', $string) as $t) {
            $text .= $t->textContent;
        }

        return $text;
    }

    /* =============================================================
     | Workbook (xl/workbook.xml) — discover sheets
     |============================================================= */

    /**
     * @param array<string, Relationship> $rels
     */
    private function loadWorkbook(\ZipArchive $zip, array $rels): void
    {
        $this->sheets = [];
        $dom = $this->loadPart($zip, 'xl/workbook.xml');

        if ($dom === null) {
            $this->findSheetsByName($zip);

            // Neither a workbook part nor a sheet: the archive is not a
            // spreadsheet, which an empty document would not tell.
            if ($this->sheets === []) {
                throw new ParserException('Fichier xl/workbook.xml introuvable dans le XLSX');
            }

            return;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('s', self::NS_MAIN);
        $xpath->registerNamespace('r', self::NS_REL);

        $nodes = $this->queryElements($xpath, '//s:sheets/s:sheet');

        foreach ($nodes as $i => $node) {
            $name = $node->getAttribute('name') ?: 'Sheet' . ($i + 1);
            $target = $rels[$node->getAttributeNS(self::NS_REL, 'id')]['target'] ?? null;

            if ($target === null) {
                // Only its relationship says which part holds a sheet: the
                // numbers in the part names do not follow the order of the
                // tabs, and guessing puts the data of one sheet under the
                // name of another. A workbook of one sheet leaves no doubt.
                if (count($nodes) > 1) {
                    continue;
                }

                $target = 'worksheets/sheet1.xml';
            }

            $this->sheets[] = ['name' => $name, 'path' => $this->resolveTarget($target)];
        }

        if ($this->sheets === [] && $nodes !== []) {
            throw $this->unreadablePart('xl/_rels/workbook.xml.rels');
        }

        if ($this->sheets === []) {
            $this->findSheetsByName($zip);
        }
    }

    /**
     * Sheets of a workbook that does not list any, found by their usual
     * part names.
     */
    private function findSheetsByName(\ZipArchive $zip): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $path = "xl/worksheets/sheet{$i}.xml";
            if (Archive::has($zip, $path)) {
                $this->sheets[] = ['name' => "Sheet{$i}", 'path' => $path];
            }
        }
    }

    /**
     * Name of the part a relationship of xl/workbook.xml points to.
     *
     * A target is a reference resolved against the part that holds the
     * relationship (Open Packaging Conventions, §8.3): one that starts
     * with "/" is counted from the root of the package — the form
     * openpyxl, and so pandas, write — any other from xl/, and "." and
     * ".." segments are resolved on the way.
     */
    private function resolveTarget(string $target): string
    {
        $path = str_starts_with($target, '/') ? $target : 'xl/' . $target;
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    /* =============================================================
     | Sheet Parsing
     |============================================================= */

    private const MAX_SHEET_SIZE = 50 * 1024 * 1024;

    /** Columns of a sheet: A to XFD. */
    private const MAX_COLUMNS = 16384;

    /**
     * Positions a sheet may occupy once laid out as a table for each cell
     * holding a value; the ones beyond that are padding.
     */
    private const MAX_POSITIONS_PER_CELL = 16;

    /**
     * Padding all the sheets of a workbook may take together before the
     * sparse ones lose their blank rows and columns: a fixed part, with
     * which small sheets keep their exact layout however few cells hold a
     * value, and a part for each of those cells, with which a workbook of
     * a year of ordinary sheets does. A file of a few hundred bytes gets
     * no more than the fixed part (about 40 MB), whether it has one cell
     * in column XFD or a long list of such sheets.
     */
    private const MAX_PADDING = 50_000;
    private const MAX_PADDING_PER_CELL = 8;

    /**
     * Padding allowed for the sheets that stay sparse without their blank
     * rows and columns, when PHP has no memory limit to compare them with
     * (about 1 GiB).
     */
    private const MAX_PADDING_WITHOUT_MEMORY_LIMIT = 1_000_000;

    /**
     * Memory it takes to turn a row of values into a row of a table: for
     * each cell, empty or not, and for the row itself (300 bytes, less
     * the array its values were in). Measured on PHP 8.2 and 8.5 with 1
     * to 16 384 columns, and rounded up by a few percent: running out of
     * memory is a fatal error, not an exception, and the last megabytes
     * cannot all be used.
     */
    private const BYTES_PER_TABLE_CELL = 815;
    private const BYTES_PER_TABLE_ROW = 200;

    /**
     * One section per sheet that has rows.
     *
     * Every sheet is read before the first table is built. Values take a
     * fraction of the memory of a table, and the tables have to be sized
     * together: decided one sheet after the other, the room for blank
     * cells runs out half-way, and sheets built alike come back with
     * their columns at different positions.
     *
     * @return list<Section>
     *
     * @throws ParserException when the tables cannot fit in memory
     */
    private function parseSheets(\ZipArchive $zip): array
    {
        $sheets = $this->readSheets($zip);
        $layouts = $this->chooseLayouts($sheets);

        if ($layouts === null) {
            // Named after the sheet that takes the most room.
            usort($sheets, static fn (array $a, array $b): int
                => count($b['rows']) * count($b['columns']) <=> count($a['rows']) * count($a['columns']));

            throw $this->sheetTooLarge($sheets[0]['name']);
        }

        $sections = [];

        foreach ($layouts as $i => $compact) {
            $sections[] = $this->buildSection($sheets[$i], $compact);
        }

        return $sections;
    }

    /**
     * The sheets that have rows, in the order of the workbook.
     *
     * @return list<SheetShape>
     *
     * @throws ParserException when their values alone make tables that
     *                         cannot fit in memory
     */
    private function readSheets(\ZipArchive $zip): array
    {
        $sheets = [];
        $bytes = 0;

        foreach ($this->sheets as $sheet) {
            $dom = $this->loadSheet($zip, $sheet['path']);

            if ($dom === null) {
                continue;
            }

            $available = $this->availableMemory();
            $values = $this->readRows($dom, $available === null ? null : $available - $bytes);
            unset($dom);

            if ($values === null) {
                throw $this->sheetTooLarge($sheet['name']);
            }

            if ($values['rowCount'] > 0) {
                $bytes += $this->tableBytes(count($values['rows']), $values['cellCount']);
                $sheets[] = $this->measureSheet($sheet['name'], $values);
            }
        }

        return $sheets;
    }

    private function loadSheet(\ZipArchive $zip, string $path): ?\DOMDocument
    {
        $stat = $zip->statName($path);

        if ($stat !== false && $stat['size'] > self::MAX_SHEET_SIZE) {
            return null;
        }

        return $this->loadPart($zip, $path);
    }

    /**
     * @param  SheetValues $values
     * @return SheetShape
     */
    private function measureSheet(string $name, array $values): array
    {
        // The columns holding a value.
        $columns = [];

        foreach ($values['rows'] as $cells) {
            $columns += $cells;
        }

        ksort($columns);
        $columns = array_keys($columns);

        // Every row gets the same cells, one object per position.
        $width = $columns === [] ? 1 : $columns[count($columns) - 1] + 1;

        return [
            'name' => $name,
            'width' => $width,
            'columns' => $columns,
            'padding' => $this->padding($values['rowCount'] * $width, $values['cellCount']),
        ] + $values;
    }

    private function padding(int $positions, int $cellCount): int
    {
        return max(0, $positions - self::MAX_POSITIONS_PER_CELL * $cellCount);
    }

    /**
     * Whether each sheet is compact, that is without its blank rows and
     * columns; null when the tables do not fit in memory even so.
     *
     * Only what a sheet looks like decides, never its place in the
     * workbook, so that sheets built alike get the same layout.
     *
     * @param  list<SheetShape> $sheets
     * @return list<bool>|null
     */
    private function chooseLayouts(array $sheets): ?array
    {
        $available = $this->availableMemory();
        $allowance = self::MAX_PADDING + self::MAX_PADDING_PER_CELL * array_sum(array_column($sheets, 'cellCount'));

        // What is done with the document next needs memory as well.
        if ($available !== null) {
            $allowance = min($allowance, intdiv($available, 2 * self::BYTES_PER_TABLE_CELL));
        }

        // Compact are, at first, the sheets that ask for more padding than
        // the workbook has; then those that ask for more than an equal
        // share of it; and all of them when that is still too much.
        foreach ([$allowance, intdiv($allowance, max(1, count($sheets))), -1] as $mostPadding) {
            $layouts = [];
            $fullPadding = 0;
            $compactPadding = 0;
            $bytes = 0;

            foreach ($sheets as $sheet) {
                $compact = $sheet['padding'] > $mostPadding;
                $rowCount = $compact ? count($sheet['rows']) : $sheet['rowCount'];
                $positions = $rowCount * ($compact ? count($sheet['columns']) : $sheet['width']);

                $layouts[] = $compact;
                $bytes += $this->tableBytes($rowCount, $positions);

                if ($compact) {
                    // Values scattered so that no two share a row or a
                    // column still need a cell for every crossing.
                    $compactPadding += $this->padding($positions, $sheet['cellCount']);
                } else {
                    $fullPadding += $sheet['padding'];
                }
            }

            $fits = $available === null
                ? $fullPadding + $compactPadding <= self::MAX_PADDING_WITHOUT_MEMORY_LIMIT
                : $bytes <= $available;

            if ($fits && $fullPadding <= $allowance) {
                return $layouts;
            }
        }

        return null;
    }

    /**
     * What tables may take, null without a memory limit. A sixteenth of the
     * limit is kept aside: PHP reserves more memory than it hands out, and
     * the last chunk that does not fit is a fatal error.
     */
    private function availableMemory(): ?int
    {
        $available = Memory::available();

        return $available === null ? null : max(0, $available - intdiv(Memory::limit() ?? 0, 16));
    }

    private function tableBytes(int $rowCount, int $cellCount): int
    {
        return $rowCount * self::BYTES_PER_TABLE_ROW + $cellCount * self::BYTES_PER_TABLE_CELL;
    }

    private function sheetTooLarge(string $name): ParserException
    {
        $limit = Memory::limit();

        return new ParserException($limit === null
            ? "Feuille « {$name} » trop étendue pour être lue comme un tableau : ses valeurs sont trop dispersées"
            : sprintf('Feuille « %s » trop étendue pour être lue dans la mémoire disponible (memory_limit : %s)', $name, ini_get('memory_limit')));
    }

    /**
     * @param SheetShape $sheet emptied of its values as they reach the
     *                          table, which needs the memory they take
     */
    private function buildSection(array &$sheet, bool $compact): Section
    {
        $rowNumbers = $compact ? array_keys($sheet['rows']) : range(0, $sheet['rowCount'] - 1);
        $columnNumbers = $compact ? $sheet['columns'] : range(0, $sheet['width'] - 1);

        $section = new Section($sheet['name']);
        $table = new Table();

        foreach ($rowNumbers as $index => $rowNumber) {
            $row = new TableRow();

            if ($index === 0) {
                $row->setHeader();
            }

            foreach ($columnNumbers as $column) {
                $cell = new TableCell();
                $cell->addElement((new Paragraph())->addRun(new TextRun($sheet['rows'][$rowNumber][$column] ?? '')));
                $row->addCell($cell);
            }

            unset($sheet['rows'][$rowNumber]);
            $table->addRow($row);
        }

        if (count($table->getRows()) > 0) {
            $section->addElement($table);
        }

        return $section;
    }

    /**
     * Number of rows of a sheet and, for those holding a value, the text
     * of their cells by column.
     *
     * Rows and cells are only what the markup says they are: nothing is
     * kept for the blank ones, which cost a few bytes each in the file.
     *
     * @param  int|null $room bytes the table may take, null when unlimited
     * @return SheetValues|null null as soon as the values alone make a
     *                          larger table: reading on could exhaust the
     *                          memory, which no caller can catch
     */
    private function readRows(\DOMDocument $dom, ?int $room): ?array
    {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('s', self::NS_MAIN);

        $rows = [];
        $rowCount = 0;
        $cellCount = 0;

        foreach ($this->queryElements($xpath, '//s:sheetData') as $sheetData) {
            foreach ($this->childElements($sheetData, 'row') as $rowNode) {
                $cells = [];
                $nextColumn = 0;

                foreach ($this->childElements($rowNode, 'c') as $cellNode) {
                    // The reference is optional (ECMA-376 §18.3.1.4): a cell
                    // without one comes right after the previous cell.
                    $column = $this->colRefToIndex($cellNode->getAttribute('r')) ?? $nextColumn;
                    $nextColumn = $column + 1;

                    if ($column >= self::MAX_COLUMNS) {
                        continue;
                    }

                    $value = $this->getCellValue($cellNode, $xpath);

                    // A cell that only carries a format has nothing to read
                    // and must not widen the table: whole rows and columns
                    // are commonly formatted up to the edge of the sheet.
                    if ($value !== null) {
                        $cells[$column] = $value;
                    }
                }

                if ($cells !== []) {
                    $rows[$rowCount] = $cells;
                    $cellCount += count($cells);

                    if ($room !== null && $this->tableBytes(count($rows), $cellCount) > $room) {
                        return null;
                    }
                }

                $rowCount++;
            }
        }

        return ['rowCount' => $rowCount, 'cellCount' => $cellCount, 'rows' => $rows];
    }

    /**
     * Text of a cell, or null when it holds no value (a cell written only
     * for its format).
     */
    private function getCellValue(\DOMElement $cell, \DOMXPath $xpath): ?string
    {
        $type = $cell->getAttribute('t');
        $vNode = $this->queryElement($xpath, 's:v', $cell);
        $isNode = $this->queryElement($xpath, 's:is', $cell);

        if ($isNode !== null) {
            return $this->richText($xpath, $isNode);
        }

        if ($vNode === null) {
            return null;
        }

        $value = $vNode->textContent;

        if ($type === 's' && $value !== '') {
            // The value is only the position of the text: returned as it
            // is, it would pass for a number that was in the cell.
            if ($this->missingSharedStrings !== null) {
                throw $this->unreadablePart($this->missingSharedStrings);
            }

            if ((int) $value >= 0 && (int) $value < $this->sharedStringCount) {
                return $this->sharedStrings[(int) $value] ?? '';
            }
        }

        if ($type === 'b') {
            return $value === '1' ? 'TRUE' : 'FALSE';
        }

        if ($type === '' || $type === 'n') {
            return $this->displayNumber($value);
        }

        return $value;
    }

    /**
     * A stored number as a spreadsheet shows it.
     *
     * A sheet keeps the 17 significant digits of a double, often in
     * exponent notation: 4.35 is saved as "4.3499999999999996" and 0.08
     * as "8.0000000000000002E-2". Those two forms — an exponent, or a
     * fraction written with more digits than the 15 a spreadsheet
     * displays — are the only ones rewritten; everything else, long
     * integers included, is returned as written.
     */
    private function displayNumber(string $value): string
    {
        if (preg_match('/^-?(\d+(?:\.(\d+))?)([eE][+-]?\d+)?$/D', $value, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return $value;
        }

        $digits = strlen(ltrim(str_replace('.', '', $m[1]), '0'));

        if ($m[3] === null && ($m[2] === null || $digits <= 15)) {
            return $value;
        }

        $number = (float) $value;

        if (! is_finite($number)) {
            return $value;
        }

        $abs = abs($number);

        if ($abs < 1e15 && floor($number) === $number) {
            return sprintf('%.0F', $number);
        }

        // Magnitudes a spreadsheet itself shows with an exponent. "H" is
        // "G" without the decimal comma of the current locale; both write
        // a whole mantissa as "1.0E+20".
        if ($abs >= 1e15 || $abs < 1e-9) {
            return str_replace('.0E', 'E', sprintf('%.15H', $number));
        }

        $decimals = max(0, 14 - (int) floor(log10($abs)));
        $text = sprintf('%.' . $decimals . 'F', $number);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * 0-based column of a cell reference like "C5", or null when the
     * reference names no column.
     *
     * XFD is the last column of a sheet, so a reference with more than
     * three letters lies outside of it whatever they are; it is reported
     * as such without being computed (sixteen letters overflow an int).
     */
    private function colRefToIndex(string $ref): ?int
    {
        $letters = preg_replace('/[^A-Z]/i', '', strtoupper($ref)) ?? '';

        if ($letters === '') {
            return null;
        }

        $len = strlen($letters);

        if ($len > 3) {
            return self::MAX_COLUMNS;
        }

        $index = 0;

        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }

    /* =============================================================
     | Images
     |============================================================= */

    private function extractImages(\ZipArchive $zip, Document $document): void
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if ($name === false || ! preg_match('#^xl/media/#i', $name)) {
                continue;
            }

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (! in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'emf', 'wmf'], true)) {
                continue;
            }

            $data = Archive::read($zip, $name);

            if ($data === null) {
                continue;
            }

            $mimeType = $this->guessMimeType($name);
            $image = Image::fromData($data, $mimeType);

            $sections = $document->getSections();
            $target = ! empty($sections) ? $sections[0] : null;

            if ($target === null) {
                $target = new Section('images');
                $document->addSection($target);
            }

            $target->addElement($image);
        }
    }

    /* =============================================================
     | Metadata (docProps/core.xml)
     |============================================================= */

    private function extractMetadata(\ZipArchive $zip, Document $document): void
    {
        $dom = Archive::xml($zip, 'docProps/core.xml');

        if ($dom === null) {
            return;
        }

        $titleNode = $dom->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'title')->item(0);

        if ($titleNode && trim($titleNode->textContent) !== '') {
            $document->setTitle(trim($titleNode->textContent));
        }

        $creatorNode = $dom->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'creator')->item(0);

        if ($creatorNode) {
            $document->setMetadata('author', trim($creatorNode->textContent));
        }
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * @return array<string, Relationship> by rId
     */
    private function loadRelationships(\ZipArchive $zip, string $relsPath): array
    {
        $rels = [];
        $dom = $this->loadPart($zip, $relsPath);

        if ($dom === null) {
            return $rels;
        }

        foreach ($dom->getElementsByTagName('Relationship') as $rel) {
            /** @var \DOMElement $rel */
            $id = $rel->getAttribute('Id');
            $target = $rel->getAttribute('Target');

            if ($id && $target) {
                $rels[$id] = ['type' => $rel->getAttribute('Type'), 'target' => $target];
            }
        }

        return $rels;
    }

    private function guessMimeType(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'gif'         => 'image/gif',
            'bmp'         => 'image/bmp',
            'webp'        => 'image/webp',
            'emf'         => 'image/x-emf',
            'wmf'         => 'image/x-wmf',
            default       => 'application/octet-stream',
        };
    }

    /**
     * @return list<\DOMElement>
     */
    private function queryElements(\DOMXPath $xpath, string $expression, ?\DOMNode $contextNode = null): array
    {
        $list = $xpath->query($expression, $contextNode);
        if ($list === false) {
            return [];
        }

        $elements = [];
        foreach ($list as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * Child elements of that name, one at a time: a query would make an
     * object for each of them up front, however little they contain.
     *
     * @return \Generator<int, \DOMElement>
     */
    private function childElements(\DOMElement $parent, string $name): \Generator
    {
        for ($node = $parent->firstElementChild; $node !== null; $node = $node->nextElementSibling) {
            if ($node->localName === $name && $node->namespaceURI === self::NS_MAIN) {
                yield $node;
            }
        }
    }

    private function queryElement(\DOMXPath $xpath, string $expression, ?\DOMNode $contextNode = null): ?\DOMElement
    {
        $elements = $this->queryElements($xpath, $expression, $contextNode);

        return $elements[0] ?? null;
    }
}
