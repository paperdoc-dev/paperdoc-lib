<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Document;
use Paperdoc\Document\Paragraph;
use Paperdoc\Document\Section;
use Paperdoc\Document\Table;
use Paperdoc\Document\TextRun;
use Paperdoc\Parsers\PdfParser;
use Paperdoc\Renderers\PdfRenderer;

/**
 * Hand-written PDF files for the parser tests: a test spells the content
 * stream and the font dictionaries exactly as the producer it stands for,
 * which the library's own writer does not let it do.
 */
trait BuildsPdfFiles
{
    protected const PDF_HELVETICA = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

    protected const PDF_HELVETICA_BOLD = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

    /**
     * One page.
     *
     * @param array<string, string> $fonts   resource name → font dictionary
     * @param array<int, string>    $objects further objects, numbered from 100
     */
    private function pdfPage(string $content, array $fonts = ['F1' => self::PDF_HELVETICA], array $objects = []): string
    {
        $names = '';
        $number = 10;

        foreach ($fonts as $name => $font) {
            $objects[$number] = $font;
            $names .= "/{$name} {$number} 0 R ";
            $number++;
        }

        return $this->pdfFile([
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . " /Resources << /Font << {$names}>> >> /Contents 4 0 R >>",
            4 => $this->pdfStream($content),
        ] + $objects);
    }

    /**
     * @param array<int, string> $objects object number → body; the catalog (1)
     *                                    and the page tree (2) are added
     */
    private function pdfFile(array $objects): string
    {
        $objects += [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        ];
        ksort($objects);

        $pdf = "%PDF-1.4\n";

        foreach ($objects as $number => $body) {
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        return $pdf . "trailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    private function pdfStream(string $data): string
    {
        return '<< /Length ' . strlen($data) . " >>\nstream\n{$data}\nendstream";
    }

    /**
     * ToUnicode CMap made of the given blocks.
     */
    private function pdfCMap(string $blocks): string
    {
        return $this->pdfStream("/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n{$blocks}\nendcmap\nend\nend");
    }

    /**
     * The library's own PDF of a table.
     *
     * @param non-empty-list<list<string>> $rows the first one is the header
     */
    private function pdfOfTable(array $rows): string
    {
        $table = Table::make();

        foreach ($rows as $i => $row) {
            $table->addRowFromArray($row, $i === 0);
        }

        $section = Section::make('page');
        $section->addElement($table);
        $document = new Document('pdf');
        $document->addSection($section);

        return (new PdfRenderer())->render($document);
    }

    private function parsePdf(string $pdf): DocumentInterface
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'paperdoc_pdf_');

        try {
            file_put_contents($path, $pdf);

            return (new PdfParser())->parse($path);
        } finally {
            unlink($path);
        }
    }

    /**
     * What a reader of the document sees, in order: one string per paragraph
     * and one per table row, its cells separated by " | ".
     *
     * @return list<string>
     */
    private function pdfLines(string $pdf): array
    {
        $lines = [];

        foreach ($this->parsePdf($pdf)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $lines[] = $element->getPlainText();
                } elseif ($element instanceof Table) {
                    foreach ($element->getRows() as $row) {
                        $lines[] = implode(' | ', array_map(
                            static fn ($cell): string => $cell->getPlainText(),
                            $row->getCells(),
                        ));
                    }
                }
            }
        }

        return $lines;
    }

    /**
     * @return list<TextRun>
     */
    private function pdfRuns(string $pdf): array
    {
        $runs = [];

        foreach ($this->parsePdf($pdf)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    array_push($runs, ...array_values($element->getRuns()));
                }
            }
        }

        return $runs;
    }
}
