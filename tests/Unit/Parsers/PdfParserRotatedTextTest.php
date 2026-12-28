<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text set along a turned baseline is read along that baseline.
 */
class PdfParserRotatedTextTest extends TestCase
{
    use BuildsPdfFiles;

    private const EXPECTED = ['First line of text', 'Second line'];

    #[DataProvider('directions')]
    public function test_turned_page_reads_like_an_upright_one(string $matrix): void
    {
        // The words of a line are shown last one first, and the lines last
        // one first: only their positions put them in order.
        $content = "BT /F1 12 Tf {$matrix} Tm"
            . ' 36 -20 Td (line) Tj 0 20 Td (line of text) Tj -36 -20 Td (Seco) Tj 24.67 0 Td (nd ) Tj'
            . ' -24.67 20 Td (First ) Tj ET';

        $this->assertSame(
            self::EXPECTED,
            array_map(static fn (string $line): string => str_replace('  ', ' ', $line), $this->pdfLines($this->pdfPage($content))),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function directions(): array
    {
        return [
            'upright' => ['1 0 0 1 100 700'],
            'quarter turn, as Ghostscript stores a landscape page' => ['0 1 -1 0 100 100'],
            'half turn' => ['-1 0 0 -1 500 400'],
            'three quarter turn' => ['0 -1 1 0 100 700'],
            'forty-five degrees' => ['0.7071 0.7071 -0.7071 0.7071 200 200'],
            'slightly skewed scan' => ['0.9998 0.0175 -0.0175 0.9998 100 700'],
        ];
    }

    /**
     * The text layer of a scan: each word placed on its own, all of them
     * along the lines of a page that lay askew on the glass.
     */
    #[DataProvider('crookedPages')]
    public function test_words_of_a_crooked_page_stay_in_their_line(float $degrees, bool $alternating): void
    {
        $content = '';

        for ($line = 0; $line < 6; $line++) {
            foreach (['one', 'two', 'three', 'four'] as $column => $word) {
                // An OCR engine finds a slightly different angle each time.
                $angle = deg2rad($degrees + ($alternating ? ($column % 2 === 0 ? 0.2 : -0.2) : 0.0));
                [$cos, $sin] = [cos(deg2rad($degrees)), sin(deg2rad($degrees))];
                [$x, $y] = [60 + 130 * $column, 700 - 14 * $line];
                $content .= sprintf(
                    "BT /F1 11 Tf %.5F %.5F %.5F %.5F %.3F %.3F Tm (%s) Tj ET\n",
                    cos($angle),
                    sin($angle),
                    -sin($angle),
                    cos($angle),
                    $cos * $x - $sin * $y,
                    $sin * $x + $cos * $y,
                    $word . $line,
                );
            }
        }

        $expected = array_map(
            static fn (int $line): string => "one{$line} two{$line} three{$line} four{$line}",
            range(0, 5),
        );

        $this->assertSame($expected, str_replace(' | ', ' ', $this->pdfLines($this->pdfPage($content))));
    }

    /**
     * @return array<string, array{float, bool}>
     */
    public static function crookedPages(): array
    {
        return [
            'level' => [0.0, false],
            'level, words slanted both ways' => [0.0, true],
            'one degree' => [1.0, false],
            'one degree and a half, uneven' => [1.5, true],
            'the other way' => [-2.0, true],
            'very crooked' => [6.0, false],
            'on its side and crooked' => [91.5, false],
        ];
    }

    public function test_highlight_of_a_crooked_page(): void
    {
        $lines = '';

        foreach ([700, 680, 660] as $y) {
            $lines .= "BT /F1 11 Tf 1 0 0 1 400 {$y} Tm (line{$y}) Tj ET ";
        }

        $runs = $this->pdfRuns($this->pdfPage(
            'q 0.99939 0.0349 -0.0349 0.99939 0 0 cm 1 1 0 rg 398 677 60 12 re f 0 g ' . $lines . 'Q',
        ));

        $this->assertSame(
            [null, '#FFFF00', null],
            array_map(static fn ($run): ?string => $run->getStyle()?->getHighlight(), $runs),
        );
    }

    public function test_matrix_out_of_range_is_read_without_a_warning(): void
    {
        $huge = '1' . str_repeat('0', 300);

        $lines = $this->pdfLines($this->pdfPage(
            "{$huge} 0 0 {$huge} 0 0 cm {$huge} 0 0 {$huge} 0 0 cm BT /F1 12 Tf 1 1 1 1 0 0 Tm (kept) Tj ET",
        ));

        $this->assertSame(['kept'], $lines);
    }

    public function test_rotation_in_the_page_matrix(): void
    {
        $this->assertSame(self::EXPECTED, $this->pdfLines($this->pdfPage(
            '0 1 -1 0 500 0 cm BT /F1 12 Tf 100 200 Td (Second ) Tj (line) Tj ET'
            . ' BT /F1 12 Tf 135 220 Td (line of text) Tj ET BT /F1 12 Tf 100 220 Td (First) Tj ET',
        )));
    }

    public function test_turned_label_does_not_cut_through_the_lines_of_the_page(): void
    {
        $lines = $this->pdfLines($this->pdfPage(
            'BT /F1 9 Tf 0 1 -1 0 40 690 Tm (Revenue in ) Tj (euros) Tj ET'
            . ' BT /F1 12 Tf 56 740 Td (The first paragraph of the page) Tj ET'
            . ' BT /F1 12 Tf 56 700 Td (and the one after it.) Tj ET',
        ));

        $this->assertSame(['The first paragraph of the page', 'and the one after it.', 'Revenue in euros'], $lines);
    }

    public function test_table_on_a_landscape_page_is_detected(): void
    {
        $content = '';

        foreach ([['Item', 'Colour', 'Stock'], ['Widget', 'Red', '12'], ['Gadget', 'Blue', '7']] as $r => $row) {
            foreach ($row as $c => $cell) {
                $content .= sprintf('BT /F1 11 Tf 0 1 -1 0 %d %d Tm (%s) Tj ET ', 100 + 20 * $r, 80 + 120 * $c, $cell);
            }
        }

        $this->assertSame(
            ['Item | Colour | Stock', 'Widget | Red | 12', 'Gadget | Blue | 7'],
            $this->pdfLines($this->pdfPage($content)),
        );
    }

    public function test_negative_font_size_under_a_turned_matrix_is_upright(): void
    {
        $this->assertSame(['Upright text'], $this->pdfLines($this->pdfPage(
            'BT /F1 -12 Tf -1 0 0 -1 130 700 Tm (text) Tj ET BT /F1 -12 Tf -1 0 0 -1 80 700 Tm (Upright) Tj ET',
        )));
    }

    public function test_mirrored_page_keeps_the_order_of_its_lines(): void
    {
        $this->assertSame(['First line', 'Second line'], $this->pdfLines($this->pdfPage(
            '-1 0 0 1 595 0 cm BT /F1 12 Tf 56 700 Td (First line) Tj ET BT /F1 12 Tf 56 680 Td (Second line) Tj ET',
        )));
    }
}
