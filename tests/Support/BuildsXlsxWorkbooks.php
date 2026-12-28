<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Table;
use Paperdoc\Parsers\XlsxParser;

/**
 * Hand-written .xlsx packages: a test writes the exact markup it is
 * about, which is often markup the library's own renderer never produces.
 */
trait BuildsXlsxWorkbooks
{
    private const XLSX_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /**
     * Writes a workbook.
     *
     * @param array<string, string> $sheets sheet name => its `<row>` elements
     * @param array<string, string> $parts  parts to add, or to write instead
     *                                      of the generated ones
     */
    private function writeXlsx(string $path, array $sheets, array $parts = []): void
    {
        $list = '';
        $rels = '';
        $generated = [];
        $n = 0;

        foreach ($sheets as $name => $rows) {
            $n++;
            $list .= "<sheet name=\"{$name}\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $rels .= $this->xlsxSheetRelationship("rId{$n}", "worksheets/sheet{$n}.xml");
            $generated["xl/worksheets/sheet{$n}.xml"] = $this->xlsxSheet($rows);
        }

        $generated['xl/workbook.xml'] = '<?xml version="1.0"?><workbook xmlns="' . self::XLSX_NS
            . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $list . '</sheets></workbook>';
        $generated['xl/_rels/workbook.xml.rels'] = $this->xlsxRelationships($rels);

        $this->writeZip($path, $parts + $generated);
    }

    /**
     * @param array<string, string> $entries
     */
    private function writeZip(string $path, array $entries): void
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    private function xlsxSheet(string $rows): string
    {
        return '<?xml version="1.0"?><worksheet xmlns="' . self::XLSX_NS . '"><sheetData>' . $rows . '</sheetData></worksheet>';
    }

    private function xlsxRelationships(string $relationships): string
    {
        return '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $relationships . '</Relationships>';
    }

    private function xlsxSheetRelationship(string $id, string $target): string
    {
        return "<Relationship Id=\"{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"{$target}\"/>";
    }

    /**
     * Writes a workbook, parses it and removes the file.
     *
     * @param array<string, string> $sheets
     * @param array<string, string> $parts
     */
    private function parseXlsx(array $sheets, array $parts = []): DocumentInterface
    {
        $path = sys_get_temp_dir() . '/paperdoc_xlsx_' . bin2hex(random_bytes(6)) . '.xlsx';

        try {
            $this->writeXlsx($path, $sheets, $parts);

            return (new XlsxParser())->parse($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Rows of a one-sheet workbook made of the given `<row>` elements.
     *
     * @param  array<string, string> $parts
     * @return list<list<string>>
     */
    private function parseXlsxRows(string $rows, array $parts = []): array
    {
        return $this->xlsxGrids($this->parseXlsx(['S' => $rows], $parts))['S'] ?? [];
    }

    /**
     * @return array<string, list<list<string>>> section name => cell texts of its tables, by row
     */
    private function xlsxGrids(DocumentInterface $document): array
    {
        $grids = [];

        foreach ($document->getSections() as $section) {
            $grid = [];

            foreach ($section->getElements() as $element) {
                if ($element instanceof Table) {
                    foreach ($element->getRows() as $row) {
                        $cells = [];
                        foreach ($row->getCells() as $cell) {
                            $cells[] = $cell->getPlainText();
                        }
                        $grid[] = $cells;
                    }
                }
            }

            $grids[$section->getName()] = $grid;
        }

        return $grids;
    }

    /**
     * Parts of a rendered workbook.
     *
     * @return array<string, string> part name => content
     */
    private function xlsxParts(string $xlsx): array
    {
        $path = tempnam(sys_get_temp_dir(), 'paperdoc_xlsx_');
        $this->assertIsString($path);

        try {
            file_put_contents($path, $xlsx);

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path, \ZipArchive::RDONLY));
            $parts = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $parts[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
            }

            $zip->close();
        } finally {
            unlink($path);
        }

        return $parts;
    }

    /**
     * Fails when the part is not well-formed XML.
     */
    private function xlsxXPath(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        $error = libxml_get_last_error();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertTrue($loaded, $error === false ? '' : trim($error->message));

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('s', self::XLSX_NS);

        return $xpath;
    }
}
