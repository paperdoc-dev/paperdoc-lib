<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Document;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * From the bytes of the file to the content of its pages.
 */
class PdfParserFileStructureTest extends TestCase
{
    use LimitsMemory;
    use BuildsPdfFiles;

    #[DataProvider('texts')]
    public function test_words_of_the_file_format_in_the_text_of_a_page(string $text): void
    {
        $this->assertSame([$text], $this->pdfLines($this->pdfPage("BT /F1 12 Tf 72 700 Td ({$text}) Tj ET")));
    }

    /**
     * @return list<array{string}>
     */
    public static function texts(): array
    {
        return [
            ['Object 3 0 obj is the page'],
            ['Every object is closed by endobj'],
            ['A stream is closed by endstream'],
            ['The /Encrypt 5 0 R entry'],
            ['Then comes the trailer << /Root 9 0 R >>'],
        ];
    }

    public function test_encrypted_file_is_refused(): void
    {
        $this->expectException(ParserException::class);

        $this->parsePdf("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R /Encrypt 5 0 R >>\n%%EOF");
    }

    /* -------------------------------------------------------------
     | Metadata
     | ------------------------------------------------------------- */

    #[DataProvider('titles')]
    public function test_title_as_written_by_other_producers(string $title, string $expected): void
    {
        $pdf = str_replace(
            'trailer',
            "90 0 obj\n<< /Title {$title} /Author {$title} >>\nendobj\ntrailer << /Info 90 0 R >>\ntrailer",
            $this->pdfPage('BT /F1 12 Tf 72 700 Td (Text) Tj ET'),
        );

        $document = $this->parsePdf($pdf);

        $this->assertSame($expected, $document->getTitle());
        $this->assertSame($expected, $document->getMetadata()['author'] ?? null);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function titles(): array
    {
        return [
            'nested parentheses' => ['(Report (final) 2024)', 'Report (final) 2024'],
            'escaped parenthesis' => ['(Report \\(final\\) 2024)', 'Report (final) 2024'],
            'unpaired parenthesis' => ['(a\\) b >> c)', 'a) b >> c'],
            'hexadecimal UTF-16 (LibreOffice)' => ["<FEFF00C9\n007400e9>", 'Été'],
            'UTF-16' => ["(\xFE\xFF\x04\x1F\x04\x40)", 'Пр'],
            'octal codes' => ['(R\\351sum\\351)', 'Résumé'],
            'PDFDocEncoding' => ["(a \x84 b \x90it\x90s)", 'a — b ’it’s'],
            'UTF-8' => ['(Résumé – été)', 'Résumé – été'],
            'letters set apart' => ['(A B C)', 'A B C'],
        ];
    }

    #[DataProvider('ownTitles')]
    public function test_own_metadata_is_read_back(string $title): void
    {
        $document = Document::make('pdf', $title);
        $document->openSection();

        $this->assertSame($title, $this->parsePdf((new PdfRenderer())->render($document))->getTitle());
    }

    /**
     * @return list<array{string}>
     */
    public static function ownTitles(): array
    {
        return [['Annual report (draft) 2024'], ['Budget – “2024”'], ['Отчёт'], ['50 % \\ 3) x']];
    }

    /* -------------------------------------------------------------
     | Contents
     | ------------------------------------------------------------- */

    #[DataProvider('contents')]
    public function test_contents_entry(string $contents): void
    {
        $pdf = $this->pdfFile([
            3 => "<< /Type /Page /Parent 2 0 R /Contents {$contents} /Resources << /Font << /F1 " . self::PDF_HELVETICA . ' >> >> >>',
            20 => $this->pdfStream('BT /F1 12 Tf 72 700 Td (One) Tj'),
            21 => $this->pdfStream('0 -30 Td (two) Tj ET'),
            22 => '[20 0 R 21 0 R]',
        ]);

        $this->assertSame(['One', 'two'], $this->pdfLines($pdf));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function contents(): array
    {
        return ['array' => ['[20 0 R 21 0 R]'], 'array in an object of its own' => ['22 0 R']];
    }

    public function test_file_cut_short_is_read_up_to_there(): void
    {
        $content = '';

        for ($i = 0; $i < 60; $i++) {
            $content .= 'BT /F1 9 Tf 72 ' . (780 - 12 * $i) . " Td (Line {$i} " . md5((string) $i) . ") Tj ET\n";
        }

        $data = (string) gzcompress($content);
        $pdf = $this->pdfFile([
            3 => '<< /Type /Page /Parent 2 0 R /Contents 20 0 R /Resources << /Font << /F1 ' . self::PDF_HELVETICA . ' >> >> >>',
            20 => '<< /Filter /FlateDecode /Length ' . strlen($data) . " >>\nstream\n{$data}\nendstream",
        ]);

        $lines = $this->pdfLines(substr($pdf, 0, -intdiv(strlen($data), 2)));

        $this->assertGreaterThan(20, count($lines));
        $this->assertSame('Line 0 ' . md5('0'), $lines[0]);
    }

    /* -------------------------------------------------------------
     | Limits
     | ------------------------------------------------------------- */

    public function test_stream_that_would_fill_the_memory_is_reported(): void
    {
        $data = (string) gzcompress(str_repeat(' ', 60_000_000));
        $limit = (string) ini_get('memory_limit');
        $this->leaveMemory(64);

        try {
            $this->expectException(ParserException::class);
            $this->parsePdf($this->pdfFile([
                3 => '<< /Type /Page /Parent 2 0 R /Contents 20 0 R >>',
                20 => '<< /Filter /FlateDecode /Length ' . strlen($data) . " >>\nstream\n{$data}\nendstream",
            ]));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function test_large_figures_are_not_all_kept_in_memory(): void
    {
        // A drawing of 2.5 MB on each of forty pages.
        $figure = 'BT /F1 12 Tf 72 700 Td (Figure) Tj ET ' . str_repeat("10.5 20.5 m 30.5 40.5 l S\n", 100_000);
        $data = (string) gzcompress($figure, 1);
        $objects = [5 => '<< /Font << /F1 ' . self::PDF_HELVETICA . ' >> >>'];
        $kids = '';

        for ($i = 0; $i < 40; $i++) {
            [$page, $form, $content] = [100 + $i, 200 + $i, 300 + $i];
            $kids .= "{$page} 0 R ";
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /Contents {$content} 0 R /Resources << /XObject << /Fm {$form} 0 R >> >> >>";
            $objects[$form] = '<< /Type /XObject /Subtype /Form /BBox [0 0 1 1] /Resources 5 0 R /Filter /FlateDecode /Length '
                . strlen($data) . " >>\nstream\n{$data}\nendstream";
            $objects[$content] = $this->pdfStream('/Fm Do');
        }

        $pdf = $this->pdfFile([2 => "<< /Type /Pages /Kids [{$kids}] /Count 40 >>"] + $objects);
        $limit = (string) ini_get('memory_limit');
        $this->leaveMemory(64);

        try {
            $this->assertSame(array_fill(0, 40, 'Figure'), $this->pdfLines($pdf));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function test_a_letter_head_is_read_on_every_page(): void
    {
        $head = 'BT /F1 12 Tf 72 700 Td (Head) Tj ET ' . str_repeat("0.5 0.5 m 1 1 l S\n", 1000);
        $kids = '';
        $objects = [
            5 => '<< /Font << /F1 ' . self::PDF_HELVETICA . ' >> /XObject << /Fm 6 0 R >> >>',
            6 => substr_replace($this->pdfStream($head), '<< /Type /XObject /Subtype /Form ', 0, 2),
            7 => $this->pdfStream('/Fm Do'),
        ];

        for ($i = 0; $i < 600; $i++) {
            $kids .= (100 + $i) . ' 0 R ';
            $objects[100 + $i] = '<< /Type /Page /Parent 2 0 R /Contents 7 0 R /Resources 5 0 R >>';
        }

        $lines = $this->pdfLines($this->pdfFile([2 => "<< /Type /Pages /Kids [{$kids}] /Count 600 >>"] + $objects));

        $this->assertSame(array_fill(0, 600, 'Head'), $lines);
    }

    public function test_pages_that_draw_the_same_thing_over_and_over(): void
    {
        $kids = '';
        $objects = [
            5 => '<< /Font << /F1 ' . self::PDF_HELVETICA . ' >> /XObject << /Fm 6 0 R >> >>',
            6 => substr_replace(
                $this->pdfStream('BT /F1 9 Tf 72 700 Td ' . str_repeat('5 0 Td (a) Tj ', 100) . 'ET'),
                '<< /Type /XObject /Subtype /Form ',
                0,
                2,
            ),
            7 => $this->pdfStream(str_repeat('/Fm Do ', 2000)),
        ];

        for ($i = 0; $i < 25; $i++) {
            $kids .= (100 + $i) . ' 0 R ';
            $objects[100 + $i] = '<< /Type /Page /Parent 2 0 R /Contents 7 0 R /Resources 5 0 R >>';
        }

        $start = hrtime(true);
        $document = $this->parsePdf($this->pdfFile([2 => "<< /Type /Pages /Kids [{$kids}] /Count 25 >>"] + $objects));

        $this->assertCount(25, $document->getSections());
        $this->assertNotSame([], $document->getSections()[24]->getElements());
        $this->assertLessThan(15.0, (hrtime(true) - $start) / 1e9);
    }

    public function test_page_of_shaded_cells(): void
    {
        $content = '';

        for ($i = 0; $i < 15_000; $i++) {
            [$x, $y] = [20 + 5 * ($i % 100), 20 + 5 * intdiv($i, 100)];
            $content .= "1 1 0 rg {$x} {$y} 4 4 re f 0 g BT /F1 4 Tf {$x} {$y} Td (x) Tj ET\n";
        }

        $start = hrtime(true);
        $runs = $this->pdfRuns($this->pdfPage($content));

        $this->assertNotSame([], $runs);
        $this->assertSame('#FFFF00', $runs[0]->getStyle()?->getHighlight());
        $this->assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
    }
}
