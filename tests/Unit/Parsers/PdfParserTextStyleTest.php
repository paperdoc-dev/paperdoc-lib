<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Font family and highlight of the text that is read.
 */
class PdfParserTextStyleTest extends TestCase
{
    use BuildsPdfFiles;

    #[DataProvider('fontNames')]
    public function test_the_style_is_not_part_of_the_family(string $baseFont, string $family, bool $bold, bool $italic): void
    {
        $style = $this->pdfRuns($this->pdfPage(
            'BT /F1 14 Tf 56 700 Td (Text) Tj ET',
            ['F1' => "<< /Type /Font /Subtype /TrueType /BaseFont /{$baseFont} /Encoding /WinAnsiEncoding >>"],
        ))[0]->getStyle();

        $this->assertSame(
            [$family, $bold, $italic],
            [$style?->getFontFamily(), $style?->isBold(), $style?->isItalic()],
        );
    }

    /**
     * @return array<string, array{string, string, bool, bool}>
     */
    public static function fontNames(): array
    {
        $names = [
            ['Helvetica', 'Helvetica', false, false],
            ['Helvetica-Bold', 'Helvetica', true, false],
            ['Helvetica-Oblique', 'Helvetica', false, true],
            ['Courier-BoldOblique', 'Courier', true, true],
            ['Times-Roman', 'Times', false, false],
            ['Times-BoldItalic', 'Times', true, true],
            ['Arial,Bold', 'Arial', true, false],
            ['Arial,BoldItalic', 'Arial', true, true],
            ['ArialMT', 'Arial', false, false],
            ['ABCDEF+Arial-BoldMT', 'Arial', true, false],
            ['TimesNewRomanPSMT', 'TimesNewRomanPS', false, false],
            ['TimesNewRomanPS-BoldItalicMT', 'TimesNewRomanPS', true, true],
            ['LiberationSerif-Italic', 'LiberationSerif', false, true],
            ['MyriadPro-BoldIt', 'MyriadPro', true, true],
            ['Calibri', 'Calibri', false, false],
            // What the style cannot express stays in the name.
            ['Arial-Black', 'Arial-Black', false, false],
            ['Roboto-Light', 'Roboto-Light', false, false],
            ['Noto-Sans', 'Noto-Sans', false, false],
        ];

        return array_combine(array_column($names, 0), $names);
    }

    /* -------------------------------------------------------------
     | Highlights
     | ------------------------------------------------------------- */

    #[DataProvider('rectangles')]
    public function test_filled_rectangle_behind_text(string $rectangle, string $text, ?string $highlight): void
    {
        $runs = $this->pdfRuns($this->pdfPage("1 1 0 rg {$rectangle} re f 0 g BT /F1 {$text} (Marked) Tj ET"));

        $this->assertSame($highlight, $runs[0]->getStyle()?->getHighlight());
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function rectangles(): array
    {
        return [
            'as high as the line' => ['56 697 60 14', '12 Tf 56 700 Td', '#FFFF00'],
            'behind a line of a scaled text matrix' => ['56 697 60 14', '1 Tf 12 0 0 12 56 700 Tm', '#FFFF00'],
            'behind a turned line' => ['50 100 14 60', '12 Tf 0 1 -1 0 60 100 Tm', '#FFFF00'],
            'background of the page' => ['0 0 595 842', '12 Tf 56 700 Td', null],
            'banner' => ['0 680 595 60', '12 Tf 56 700 Td', null],
        ];
    }

    public function test_highlight_in_front_of_a_page_background(): void
    {
        $runs = $this->pdfRuns($this->pdfPage(
            '1 1 1 rg 0 0 595 842 re f 1 1 0 rg 56 697 60 14 re f 0 g'
            . ' BT /F1 12 Tf 56 700 Td (Marked) Tj ET BT /F1 12 Tf 56 600 Td (Plain) Tj ET',
        ));

        $this->assertSame(['#FFFF00', null], [
            $runs[0]->getStyle()?->getHighlight(),
            $runs[1]->getStyle()?->getHighlight(),
        ]);
    }

    public function test_highlight_annotation_has_no_height_limit(): void
    {
        // A viewer's marker is a highlight whatever its size.
        $runs = $this->pdfRuns($this->pdfFile([
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 10 0 R >> >>'
                . ' /Contents 4 0 R /Annots [5 0 R] >>',
            4 => $this->pdfStream('BT /F1 12 Tf 56 700 Td (Marked) Tj ET'),
            5 => '<< /Type /Annot /Subtype /Highlight /C [1 1 0] /Rect [50 640 200 720] >>',
            10 => self::PDF_HELVETICA,
        ]));

        $this->assertSame('#FFFF00', $runs[0]->getStyle()?->getHighlight());
    }
}
