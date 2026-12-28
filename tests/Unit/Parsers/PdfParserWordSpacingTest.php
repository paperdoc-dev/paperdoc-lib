<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a word ends: displacements inside, before and after a TJ array,
 * letter spacing written as displacements, cells of a single character.
 */
class PdfParserWordSpacingTest extends TestCase
{
    use BuildsPdfFiles;

    private const FONTS = ['F1' => self::PDF_HELVETICA, 'F2' => self::PDF_HELVETICA_BOLD];

    /* -------------------------------------------------------------
     | Letter spacing written with TJ
     | ------------------------------------------------------------- */

    #[DataProvider('spacedOutText')]
    public function test_the_same_displacement_after_every_letter_is_no_word_space(string $array, string $expected): void
    {
        $this->assertSame([$expected], $this->show("{$array} TJ"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function spacedOutText(): array
    {
        return [
            'LibreOffice: rounded to the unit' => [
                '[(T)-206(r)-208(a)-203(c)-206(k)-205(e)-206(d)-206( )-206(s)-204(u)-206(b)]',
                'Tracked sub',
            ],
            'mPDF: kerned pairs, wider spaces' => [
                '[(T)-250(A)-170(V)-250(E)-250(R)-250(N)-250( )-500(o)-250(f)-250( )-500(L)-250(e)-250(t)]',
                'TAVERN of Let',
            ],
            'word gaps without a space character' => [
                '[(T)-200(h)-200(e)-700(c)-200(a)-200(t)]',
                'The cat',
            ],
            'three letters' => ['[(T)-250(H)-250(E)]', 'THE'],
            'a year (LibreOffice)' => ['[(2)-285(0)-286(2)-285(4)]', '2024'],
            'a reference' => ['[(I)-250(N)-250(V)-250(-)-250(2)-250(0)-250(2)-250(4)]', 'INV-2024'],
            'an amount' => ['[(1)-220(,)-220(2)-220(3)-220(4)-220(.)-220(5)-220(0)]', '1,234.50'],
            'two characters' => ['[(A)-250(4)]', 'A4'],
            'letters and figures with a space' => ['[(N)-250(o)-250( )-250(4)-250(2)]', 'No 42'],
            'very wide, with real spaces' => ['[(A)-600(B)-600(C)-600( )-600(D)-600(E)]', 'ABC DE'],
        ];
    }

    #[DataProvider('separateCharacters')]
    public function test_separate_characters_stay_separate(string $array, string $expected): void
    {
        $this->assertSame([$expected], $this->show("{$array} TJ"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function separateCharacters(): array
    {
        return [
            'numbers far apart' => ['[(1)-500(2)-500(3)-500(4)]', '1 2 3 4'],
            'two words, one of a single letter' => ['[(a)-333(word)]', 'a word'],
            'initials centred in their cells' => ['[(L)-397(M)-303(M)-311(J)-427(V)-353(S)-327(D)]', 'L M M J V S D'],
            'words' => ['[(one)-333(two)-333(three)]', 'one two three'],
            'letters far apart' => ['[(a)-900(b)-900(c)-900(d)]', 'a b c d'],
        ];
    }

    public function test_a_long_line_of_small_displacements_is_read_in_linear_time(): void
    {
        $start = hrtime(true);
        $lines = $this->show(str_repeat('[-300(a)]TJ ', 40_000));

        $this->assertSame(['a' . str_repeat(' a', 39_999)], $lines);
        $this->assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
    }

    /* -------------------------------------------------------------
     | Displacements at either end of an array
     | ------------------------------------------------------------- */

    #[DataProvider('displacementsBetweenOperators')]
    public function test_a_word_space_may_stand_at_either_end_of_an_array(string $operators, string $expected): void
    {
        $this->assertSame([$expected], $this->show($operators));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function displacementsBetweenOperators(): array
    {
        return [
            'before a coloured link (pdfTeX)' => [
                '[(patch)-333(in)]TJ 0 0 1 rg [-333(PR#18164)]TJ 0 g [(.)]TJ',
                'patch in PR#18164.',
            ],
            'before a font change (cairo)' => [
                '[(with)]TJ /F2 12 Tf [()-250(bold w)10(ords)]TJ /F1 12 Tf [()-250(and more)]TJ',
                'with bold words and more',
            ],
            'after the last string' => ['[(Trailing)-250]TJ [(gap)]TJ', 'Trailing gap'],
            'half on each side' => ['[(split)-125]TJ [-125(gap)]TJ', 'split gap'],
            'in an array of its own' => ['(alone) Tj [-300]TJ (here) Tj', 'alone here'],
            'kerning is no space' => ['[(kern)-40]TJ [-40(ed)]TJ', 'kerned'],
            'next to a real space' => ['[(real )-250]TJ [(space)]TJ', 'real space'],
            'one word per array' => ['[(One)-250]TJ [(by)-250]TJ [(one)-250]TJ', 'One by one'],
            'letter spacing across two arrays' => [
                '[(D)-250(E)-250(P)-250]TJ [(A)-250(R)-250(T)]TJ',
                'DEPART',
            ],
            'letter spacing across two arrays, leading' => [
                '[(D)-250(E)-250(P)]TJ [-250(A)-250(R)-250(T)]TJ',
                'DEPART',
            ],
        ];
    }

    public function test_a_displacement_before_the_first_word_only_moves_it(): void
    {
        $this->assertSame(['Indented'], $this->show('[-2000(Indented)]TJ'));
    }

    /* -------------------------------------------------------------
     | Characters standing alone
     | ------------------------------------------------------------- */

    #[DataProvider('spacesOfAString')]
    public function test_spaces_of_a_string_are_kept(string $text): void
    {
        $this->assertSame([$text], $this->show("({$text}) Tj"));
    }

    /**
     * @return list<array{string}>
     */
    public static function spacesOfAString(): array
    {
        return [['Q & A'], ['1 2 3 4 5'], ['3 x 2'], ['a = z and H'], ['Plan A B C'], ['A 1 B 2']];
    }

    public function test_spaces_at_the_ends_of_a_string_are_kept(): void
    {
        $this->assertSame(['Result: a = z and H'], $this->show('(Result: a) Tj /F2 12 Tf ( = z ) Tj /F1 12 Tf (and H) Tj'));
    }

    public function test_letters_spelled_out_with_spaces_are_joined(): void
    {
        $this->assertSame(['Devis N°'], $this->show('(D e v i s   N \260) Tj'));
    }

    public function test_cells_of_a_single_character_do_not_merge(): void
    {
        $content = '';

        foreach (['1', '2', '3', '4', '5', '6', '7'] as $i => $cell) {
            $content .= 'BT /F1 10 Tf ' . (56 + 22 * $i) . " 700 Td ({$cell}) Tj ET ";
        }

        $this->assertSame(['1 2 3 4 5 6 7'], $this->pdfLines($this->pdfPage($content)));
    }

    /**
     * @return list<string>
     */
    private function show(string $operators): array
    {
        return $this->pdfLines($this->pdfPage("BT /F1 12 Tf 56 700 Td {$operators} ET", self::FONTS));
    }
}
