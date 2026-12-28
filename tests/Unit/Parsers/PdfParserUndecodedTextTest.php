<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text a page shows is never left out for the way it looks; only character
 * codes nobody could read are, once they turn out to be noise.
 */
class PdfParserUndecodedTextTest extends TestCase
{
    use BuildsPdfFiles;

    private const TWO_BYTE_CMAP = 'beginbfrange <0020> <007E> <0020> endbfrange';

    #[DataProvider('figuresAndSigns')]
    public function test_short_values_figures_and_signs_are_kept(string $text): void
    {
        $shown = 'BT /F1 11 Tf 56 700 Td (' . addcslashes($text, '()\\') . ') Tj ET';

        $this->assertSame([$text], $this->pdfLines($this->pdfPage($shown)), 'WinAnsi font');
        $this->assertSame([$text], $this->pdfLines($this->pdfPage(
            $shown,
            ['F1' => '<< /Type /Font /Subtype /TrueType /BaseFont /AAAAAA+Arial /ToUnicode 100 0 R >>'],
            [100 => $this->pdfCMap('beginbfrange <20> <7E> <0020> endbfrange')],
        )), 'font with a ToUnicode CMap');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function figuresAndSigns(): array
    {
        $texts = [
            '+2.5', '9.1%', '$8.3', '<0.1', '3,5 %', 'x=1,y=2', '(a) (b) (c)', '3 + 4 = 7', 'Q & A', 'A - Z',
            '1 / 2', '0.0 0.5 1.0 1.5', '1.1 . . . . . . . . . . 3', '+ y = 0.5,', '- - - - - -', '* * *', '......',
        ];

        return array_combine($texts, array_map(static fn (string $text): array => [$text], $texts));
    }

    /**
     * @param list<string> $figures
     */
    #[DataProvider('rowsOfFigures')]
    public function test_figures_placed_one_by_one_on_a_line_are_kept(array $figures): void
    {
        $content = '';

        foreach ($figures as $i => $figure) {
            $content .= 'BT /F1 10 Tf ' . (56 + 40 * $i) . " 700 Td ({$figure}) Tj ET ";
        }

        $this->assertSame([implode(' ', $figures)], $this->pdfLines($this->pdfPage($content)));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function rowsOfFigures(): array
    {
        return [
            'row of a table' => [['North', '1200', '+2.5', '9.1%', '$8.3', '<0.1']],
            'ticks of an axis' => [['4.5', '3.8', '4.1', '4.9']],
        ];
    }

    public function test_table_of_short_values_survives_a_round_trip(): void
    {
        $rows = [
            ['Region', 'Q1', 'Q2', 'Growth', 'Share', 'Price'],
            ['North', '1200', '1350', '+2.5', '9.1%', '$8.3'],
            ['South', '1217', '1351', '-1.5', '1.5%', '$9.5'],
            ['Centre', '0.5', '<0.1', '-3.3', '2.1%', '12.50'],
        ];

        $this->assertSame(
            array_map(static fn (array $row): string => implode(' ', $row), $rows),
            str_replace(' | ', ' ', $this->pdfLines($this->pdfOfTable($rows))),
        );
    }

    /* -------------------------------------------------------------
     | Codes without a known meaning
     | ------------------------------------------------------------- */

    public function test_glyph_numbers_of_an_unexplained_subset_font_are_left_out(): void
    {
        $lines = $this->pdfLines($this->pdfPage(
            'BT /F1 12 Tf 56 700 Td (Readable) Tj ET'
            . ' BT /F2 12 Tf 56 650 Td (\001\002\003\004\005\006\007\010) Tj ET'
            . ' BT /F2 12 Tf 56 630 Td (\003\002) Tj ET',
            ['F1' => self::PDF_HELVETICA, 'F2' => $this->unexplainedFont()],
            $this->embeddedDescriptor(),
        ));

        $this->assertSame(['Readable'], $lines);
    }

    public function test_noise_is_judged_over_all_the_text_of_the_font(): void
    {
        // Two characters are too few to tell; the rest of the font is not.
        $lines = $this->pdfLines($this->pdfPage(
            'BT /F2 12 Tf 56 700 Td (~^) Tj ET BT /F2 12 Tf 56 650 Td (#@ %% && ** ~~ ^^ ##) Tj ET',
            ['F2' => $this->unexplainedFont()],
            $this->embeddedDescriptor(),
        ));

        $this->assertSame([], $lines);
    }

    /**
     * @param list<string> $texts
     */
    #[DataProvider('unexplainedFigures')]
    public function test_figures_of_an_unexplained_font_are_no_noise(array $texts): void
    {
        $content = '';

        foreach ($texts as $i => $text) {
            $content .= 'BT /F2 12 Tf 56 ' . (700 - 40 * $i) . ' Td (' . addcslashes($text, '()\\') . ') Tj ET ';
        }

        $this->assertSame($texts, $this->pdfLines($this->pdfPage(
            $content,
            ['F2' => $this->unexplainedFont()],
            $this->embeddedDescriptor(),
        )));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function unexplainedFigures(): array
    {
        return [
            'numbered list' => [['1.', '2.', '3.', '4.', '5.', '6.']],
            'lettered list' => [['(a)', '(b)', '(c)', '(d)']],
            'signed figures' => [['+2.5', '-1.5', '+0.4', '9 %', '$8.3']],
            'bullets' => [['*', '*', '*', '*', '*', '*']],
            'operators' => [['=', '+', '-', '=', '<', '=']],
        ];
    }

    #[DataProvider('declaredEncodings')]
    public function test_figures_are_kept_whatever_way_the_encoding_is_declared(string $font): void
    {
        $pdf = $this->pdfPage(
            'BT /F1 12 Tf 56 700 Td (+2.5) Tj ET BT /F1 12 Tf 56 660 Td (9.1%) Tj ET BT /F1 12 Tf 56 620 Td (\225 \200 5) Tj ET',
            ['F1' => $font],
            [100 => '/WinAnsiEncoding', 101 => '<< /Type /Encoding /BaseEncoding /WinAnsiEncoding >>'],
        );

        $this->assertSame(['+2.5', '9.1%', '• € 5'], $this->pdfLines($pdf));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function declaredEncodings(): array
    {
        $font = '<< /Type /Font /Subtype /TrueType /BaseFont /AAAAAA+Arial ';

        return [
            'by name' => [$font . '/Encoding /WinAnsiEncoding >>'],
            'name in an object of its own' => [$font . '/Encoding 100 0 R >>'],
            'base encoding, nothing else' => [$font . '/Encoding << /BaseEncoding /WinAnsiEncoding >> >>'],
            'dictionary in an object of its own' => [$font . '/Encoding 101 0 R >>'],
            'no difference listed' => [$font . '/Encoding << /BaseEncoding /WinAnsiEncoding /Differences [] >> >>'],
        ];
    }

    public function test_a_font_described_in_the_resources_is_read_like_any_other(): void
    {
        $bold = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $pdf = $this->pdfFile([
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . " /Resources << /Font << /F1 {$bold} /F2 10 0 R >> >> /Contents 4 0 R >>",
            4 => $this->pdfStream('BT /F1 12 Tf 56 700 Td (+2.5 \225 \200) Tj ET BT /F2 12 Tf 56 660 Td (plain) Tj ET'),
            10 => self::PDF_HELVETICA,
        ]);

        $runs = $this->pdfRuns($pdf);

        $this->assertSame(['+2.5 • €', 'plain'], array_map(static fn ($run): string => $run->getText(), $runs));
        $this->assertTrue($runs[0]->getStyle()?->isBold());
        $this->assertNotTrue($runs[1]->getStyle()?->isBold());
    }

    public function test_unexplained_codes_that_read_as_words_are_kept(): void
    {
        // Nothing says so, but the font does use its own ASCII codes.
        $lines = $this->pdfLines($this->pdfPage(
            'BT /F2 12 Tf 56 700 Td (Invoice total) Tj ET BT /F2 12 Tf 56 650 Td (+2.5) Tj ET',
            ['F2' => $this->unexplainedFont()],
            $this->embeddedDescriptor(),
        ));

        $this->assertSame(['Invoice total', '+2.5'], $lines);
    }

    public function test_decoded_text_is_kept_next_to_codes_the_cmap_does_not_mention(): void
    {
        $lines = $this->pdfLines($this->pdfPage(
            'BT /F1 12 Tf 56 700 Td <0031002F0032> Tj ET BT /F1 12 Tf 56 650 Td <F001F002F003F004F005F006> Tj ET',
            ['F1' => '<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+Some /Encoding /Identity-H /ToUnicode 100 0 R >>'],
            [100 => $this->pdfCMap(self::TWO_BYTE_CMAP)],
        ));

        $this->assertSame(['1/2'], $lines);
    }

    /** Subset font with codes of its own and nothing to explain them. */
    private function unexplainedFont(): string
    {
        return '<< /Type /Font /Subtype /TrueType /BaseFont /ABCDEF+Some /FontDescriptor 100 0 R >>';
    }

    /**
     * @return array<int, string>
     */
    private function embeddedDescriptor(): array
    {
        return [100 => '<< /Type /FontDescriptor /FontName /ABCDEF+Some /Flags 4 /FontFile2 101 0 R >>'];
    }
}
