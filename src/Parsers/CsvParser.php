<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Exceptions\ParserException;

/**
 * Parser CSV natif utilisant les fonctions fgetcsv de PHP.
 *
 * Stratégie : la première ligne est traitée comme en-tête,
 * le reste comme données tabulaires.
 */
class CsvParser extends AbstractParser implements ParserInterface
{
    private const MAX_ROWS = 10_000;

    /** Tried, in this order, on a file the comma does not split. */
    private const OTHER_DELIMITERS = [';', "\t", '|'];

    /** Rows read to tell which delimiter a file uses. */
    private const SAMPLE_ROWS = 5;

    private string $delimiter = ',';
    private bool   $delimiterIsSet = false;

    /** Extension that stands for the one of the file, see forExtension(). */
    private ?string $extension = null;
    private string $enclosure = '"';
    private bool   $firstRowIsHeader = true;
    private ?int   $maxRows = self::MAX_ROWS;

    /* -------------------------------------------------------------
     | Configuration
     |------------------------------------------------------------- */

    /**
     * Delimiter of the .csv files to come, whatever they look like.
     *
     * Left unset, it is the comma, unless a file is clearly split by
     * semicolons (Excel writes those wherever the comma is the decimal
     * separator), tabs or pipes. A .tsv file is always split by tabs.
     *
     * Only the first rows are looked at: a comma file whose rows do not
     * all have the same number of cells there, but do all have the same
     * number of semicolons, is taken for a semicolon file. Set the comma
     * when that can happen.
     */
    public function setDelimiter(string $delimiter): static
    {
        $this->delimiter = $delimiter;
        $this->delimiterIsSet = true;

        return $this;
    }

    public function setEnclosure(string $enclosure): static
    {
        $this->enclosure = $enclosure;

        return $this;
    }

    public function setFirstRowIsHeader(bool $v): static
    {
        $this->firstRowIsHeader = $v;

        return $this;
    }

    /**
     * Number of rows read from a file: 10 000 by default, null for all of
     * them. A table takes far more memory than the file it comes from.
     *
     * A document that does not hold every row of its file carries the
     * metadata `csv_truncated` (true) and `csv_max_rows` (the limit).
     *
     * @throws \InvalidArgumentException when the limit is lower than 1
     */
    public function setMaxRows(?int $maxRows): static
    {
        if ($maxRows !== null && $maxRows < 1) {
            throw new \InvalidArgumentException("Nombre maximal de lignes invalide : {$maxRows}");
        }

        $this->maxRows = $maxRows;

        return $this;
    }

    /* -------------------------------------------------------------
     | ParserInterface
     |------------------------------------------------------------- */

    /**
     * A copy that reads any file as one with this extension, for a caller
     * that knows the format better than the name of the file does.
     *
     * @internal
     */
    public function forExtension(string $extension): static
    {
        $parser = clone $this;
        $parser->extension = strtolower(ltrim($extension, '.'));

        return $parser;
    }

    public function supports(string $extension): bool
    {
        return in_array(strtolower($extension), ['csv', 'tsv'], true);
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $document = new Document('csv');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        $section = new Section('data');
        $table   = new Table();
        $isFirst = true;

        $handle = fopen($filename, 'r');

        if ($handle === false) {
            throw new ParserException("Impossible de lire le fichier : {$filename}");
        }

        $bom = (string) fread($handle, 3);
        $isUtf8 = $bom === "\xEF\xBB\xBF";
        $utf16 = match (substr($bom, 0, 2)) {
            "\xFF\xFE" => 'UTF-16LE',
            "\xFE\xFF" => 'UTF-16BE',
            default => null,
        };

        if ($utf16 !== null) {
            $handle = $this->transcodeUtf16($handle, $utf16);
        } elseif (! $isUtf8) {
            rewind($handle);
        }

        // Never stored: ParserFactory shares this parser between all the
        // files of a process, the next one has a delimiter of its own.
        $delimiter = match (true) {
            ($this->extension ?? strtolower(pathinfo($filename, PATHINFO_EXTENSION))) === 'tsv' => "\t",
            $this->delimiterIsSet => $this->delimiter,
            default => $this->detectDelimiter($handle),
        };

        $rowCount = 0;

        while (($data = fgetcsv($handle, 0, $delimiter, $this->enclosure, '')) !== false) {
            if ($this->maxRows !== null && ++$rowCount > $this->maxRows) {
                $document->setMetadata('csv_truncated', true);
                $document->setMetadata('csv_max_rows', $this->maxRows);

                break;
            }

            $row = new TableRow();

            if ($isFirst && $this->firstRowIsHeader) {
                $row->setHeader();
                $isFirst = false;
            }

            foreach ($data as $cellValue) {
                $cell = new TableCell();
                $cell->addElement(
                    (new Paragraph())->addRun(new TextRun($this->toUtf8((string) $cellValue, $isUtf8)))
                );
                $row->addCell($cell);
            }

            $table->addRow($row);
        }

        fclose($handle);

        $section->addElement($table);
        $document->addSection($section);

        return $document;
    }

    /**
     * Text of a cell in UTF-8. One that is not is taken for Windows-1252,
     * what Excel saves "CSV" files in (and what the other parsers assume);
     * delimiters and quotes have the same bytes in both.
     *
     * In a file whose byte order mark says UTF-8, such a cell is damaged,
     * not written in another encoding: what is not a character becomes
     * U+FFFD and the rest of the cell is kept.
     */
    private function toUtf8(string $value, bool $isUtf8): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (! $isUtf8) {
            return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }

        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);

        try {
            return mb_scrub($value, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    /**
     * UTF-8 copy of a UTF-16 file (the "Unicode text" of Excel), ready to
     * be read from its first character: fgetcsv() works on bytes, it does
     * not recognise a delimiter or a line break stored on two.
     *
     * @param resource              $handle   closed once copied
     * @param 'UTF-16LE'|'UTF-16BE' $encoding
     * @return resource
     *
     * @throws ParserException
     */
    private function transcodeUtf16($handle, string $encoding)
    {
        $copy = fopen('php://temp', 'r+');

        if ($copy === false) {
            throw new ParserException('Impossible d\'ouvrir le flux temporaire.');
        }

        $highByte = $encoding === 'UTF-16LE' ? 1 : 2;
        $pending = '';
        fseek($handle, 2);

        while (! feof($handle)) {
            $pending .= (string) fread($handle, 65536);
            $length = strlen($pending) - strlen($pending) % 2;

            // The first half of a surrogate pair waits for the second one.
            if ($length > 0 && (ord($pending[$length - $highByte]) & 0xFC) === 0xD8) {
                $length -= 2;
            }

            fwrite($copy, mb_convert_encoding(substr($pending, 0, $length), 'UTF-8', $encoding));
            $pending = substr($pending, $length);
        }

        // Half a character left: the file is truncated.
        if ($pending !== '') {
            fwrite($copy, mb_convert_encoding($pending, 'UTF-8', $encoding));
        }

        fclose($handle);
        rewind($copy);

        return $copy;
    }

    /**
     * Delimiter of a file that was given none: the default one whenever
     * it splits the first rows into the same number of cells, however
     * many semicolons or pipes the text also holds; otherwise the one
     * that does, and gives the most cells.
     *
     * @param resource $handle at the first row, where it is left
     */
    private function detectDelimiter($handle): string
    {
        $start = (int) ftell($handle);
        $detected = $this->delimiter;
        $most = $this->countCells($handle, $this->delimiter);

        if ($most < 2) {
            foreach (self::OTHER_DELIMITERS as $candidate) {
                fseek($handle, $start);
                $cells = $this->countCells($handle, $candidate);

                if ($cells > max($most, 1)) {
                    $detected = $candidate;
                    $most = $cells;
                }
            }
        }

        fseek($handle, $start);

        return $detected;
    }

    /**
     * Number of cells a delimiter gives in each of the next rows, or 0
     * when it is not the same in all of them. Read with fgetcsv() like the
     * table itself, so that a delimiter between quotes does not count.
     *
     * @param resource $handle
     */
    private function countCells($handle, string $delimiter): int
    {
        $cells = 0;
        $sampled = 0;

        while ($sampled < self::SAMPLE_ROWS && ($row = fgetcsv($handle, 0, $delimiter, $this->enclosure, '')) !== false) {
            // A blank line.
            if ($row === [null]) {
                continue;
            }

            if ($sampled++ > 0 && count($row) !== $cells) {
                return 0;
            }

            $cells = count($row);
        }

        return $cells;
    }
}
