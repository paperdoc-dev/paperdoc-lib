<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\TestCase;

/**
 * Exponents, indices and footnote marks have a baseline of their own but
 * belong to the line they are attached to; a line of text never does.
 *
 * Widths used below (Helvetica, 1/1000 em): E 667, H 722, O 778, m 833,
 * c 500, "=" 584, space 278, digits 556.
 */
class PdfParserRaisedTextTest extends TestCase
{
    use BuildsPdfFiles;

    public function test_exponent_and_index_stay_in_their_sentence(): void
    {
        // As Dompdf writes them: text objects of their own, 9.8 pt at +3.7
        // and -4.5 on an 11 pt line.
        $this->assertSame(['E = mc2 and H2O.'], $this->pdfLines($this->pdfPage(
            $this->at(56, 700, 11, 'E = mc')
            . $this->at(91.44, 703.7, 9.8, '2')
            . $this->at(96.89, 700, 11, ' and H')
            . $this->at(129.31, 695.5, 9.8, '2')
            . $this->at(134.76, 700, 11, 'O.'),
        )));
    }

    public function test_raised_letters_of_the_latex_logo(): void
    {
        $this->assertSame(['inside LATEX environments'], $this->pdfLines($this->pdfPage(
            'BT /F1 10 Tf 56 700 Td (inside L) Tj /F1 7 Tf 29.8 2 Td (A) Tj /F1 10 Tf 3.2 -2 Td (T) Tj'
            . ' 4.4 -2.14 Td (E) Tj 5.4 2.14 Td (X environments) Tj ET',
        )));
    }

    public function test_several_marks_after_one_word(): void
    {
        $this->assertSame(['a word1, 2 goes on'], $this->pdfLines($this->pdfPage(
            $this->at(56, 700, 12, 'a word')
            . $this->at(91.36, 704.5, 8, '1,')
            . $this->at(98.03, 704.5, 8, ' 2')
            . $this->at(104.7, 700, 12, ' goes on'),
        )));
    }

    public function test_mark_before_the_note_it_numbers(): void
    {
        $this->assertSame(['The page above.', '1See the appendix.'], $this->pdfLines($this->pdfPage(
            $this->at(56, 120, 11, 'The page above.')
            . $this->at(56, 103.5, 6, '1')
            . $this->at(59.34, 100, 9, 'See the appendix.'),
        )));
    }

    public function test_marks_of_a_turned_line(): void
    {
        $this->assertSame(['E = mc2 here'], $this->pdfLines($this->pdfPage(
            'BT /F1 11 Tf 0 1 -1 0 300 100 Tm (E = mc) Tj ET'
            . ' BT /F1 9.8 Tf 0 1 -1 0 296.3 135.44 Tm (2) Tj ET'
            . ' BT /F1 11 Tf 0 1 -1 0 300 140.89 Tm ( here) Tj ET',
        )));
    }

    /* -------------------------------------------------------------
     | Lines that are close to one another
     | ------------------------------------------------------------- */

    public function test_small_line_under_a_large_title_is_a_line_of_its_own(): void
    {
        // Starts right where the title ends, 11 pt below it.
        $this->assertSame(['Annual report', 'by the finance team'], $this->pdfLines($this->pdfPage(
            $this->at(56, 700, 24, 'Annual report') . $this->at(196, 689, 9, 'by the finance team'),
        )));
    }

    public function test_line_wrapped_at_the_end_of_the_previous_one(): void
    {
        $this->assertSame(['First column', 'next line'], $this->pdfLines($this->pdfPage(
            $this->at(56, 700, 10, 'First column') . $this->at(112, 690, 10, 'next line'),
        )));
    }

    public function test_long_line_of_small_text_before_larger_text_is_not_cut_in_two(): void
    {
        $small = '';
        $words = [];

        for ($i = 0; $i < 60; $i++) {
            $words[] = "w{$i}";
            $small .= $this->at(50 + 8 * $i, 703, 4, "w{$i}");
        }

        $lines = $this->pdfLines($this->pdfPage($small . $this->at(50 + 8 * 60, 700, 12, 'Large')));

        $this->assertCount(2, $lines);
        $this->assertContains('Large', $lines);
        $this->assertContains(implode('', $words), str_replace(' ', '', $lines));
    }

    public function test_small_text_in_the_margin_is_not_attached(): void
    {
        $this->assertSame(['7', 'A sentence of the page'], $this->pdfLines($this->pdfPage(
            $this->at(56, 700, 12, 'A sentence of the page') . $this->at(300, 704, 8, '7'),
        )));
    }

    private function at(float $x, float $y, float $size, string $text): string
    {
        return sprintf('BT /F1 %F Tf %F %F Td (%s) Tj ET ', $size, $x, $y, addcslashes($text, '()\\'));
    }
}
