<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\TextRun;
use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\TestCase;

/**
 * The font and its size are part of the graphics state that q saves and Q
 * restores (ISO 32000-1 §8.4.1).
 */
class PdfParserFontStateTest extends TestCase
{
    use BuildsPdfFiles;

    private const FONTS = ['F1' => self::PDF_HELVETICA, 'F2' => self::PDF_HELVETICA_BOLD];

    public function test_q_restores_the_font_and_its_size(): void
    {
        $runs = $this->pdfRuns($this->pdfPage(
            '/F1 11 Tf q /F2 18 Tf BT 56 750 Td (Invoice) Tj ET Q BT 56 700 Td (Total due) Tj ET',
            self::FONTS,
        ));

        $this->assertSame(
            [['Invoice', 18.0, true], ['Total due', 11.0, false]],
            array_map($this->describe(...), $runs),
        );
    }

    public function test_text_after_a_group_is_not_read_with_the_cmap_of_the_group(): void
    {
        $lines = $this->pdfLines($this->pdfPage(
            '/F1 11 Tf q /F2 18 Tf BT 56 750 Td <00480069> Tj ET Q BT 56 700 Td (Invoice total: 1250.00) Tj ET',
            [
                'F1' => self::PDF_HELVETICA,
                'F2' => '<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+S /Encoding /Identity-H /ToUnicode 100 0 R >>',
            ],
            [100 => $this->pdfCMap('beginbfrange <0000> <FFFF> <0000> endbfrange')],
        ));

        $this->assertSame(['Hi', 'Invoice total: 1250.00'], $lines);
    }

    public function test_words_shown_in_pieces_after_a_smaller_group_stay_whole(): void
    {
        // mPDF: small capitals are drawn in a q … Q group of their own; with
        // their size still in force, the gaps between the next pieces would
        // be measured against the wrong width.
        $width = 0.0;
        $content = '/F1 12 Tf q /F1 6 Tf BT 56 750 Td (SMALL CAPS) Tj ET Q ';

        foreach (['Inter' => 25.33, 'national' => 0.0] as $piece => $advance) {
            $content .= sprintf('BT %F 700 Td (%s) Tj ET ', 56 + $width, $piece);
            $width += $advance;
        }

        $this->assertSame(['SMALL CAPS', 'International'], $this->pdfLines($this->pdfPage($content)));
    }

    public function test_a_font_selected_only_inside_a_group_stays_in_use(): void
    {
        // Nothing to go back to: exports that select the font once, inside a
        // group, would otherwise be left without any.
        $runs = $this->pdfRuns($this->pdfPage(
            'q /F2 14 Tf BT 56 750 Td (One) Tj ET Q BT 56 700 Td (Two) Tj ET'
            . ' q /F1 9 Tf BT 56 650 Td (Three) Tj ET Q BT 56 600 Td (Four) Tj ET',
            self::FONTS,
        ));

        $this->assertSame(
            [['One', 14.0, true], ['Two', 14.0, true], ['Three', 9.0, false], ['Four', 9.0, false]],
            array_map($this->describe(...), $runs),
        );
    }

    public function test_nested_groups(): void
    {
        $runs = $this->pdfRuns($this->pdfPage(
            'q /F1 10 Tf q /F2 20 Tf BT 56 750 Td (Inner) Tj ET Q BT 56 700 Td (Middle) Tj ET Q',
            self::FONTS,
        ));

        $this->assertSame([['Inner', 20.0, true], ['Middle', 10.0, false]], array_map($this->describe(...), $runs));
    }

    /**
     * @return array{string, float|null, bool}
     */
    private function describe(TextRun $run): array
    {
        return [$run->getText(), $run->getStyle()?->getFontSize(), $run->getStyle()?->isBold() ?? false];
    }
}
