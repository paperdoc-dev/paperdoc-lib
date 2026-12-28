<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Text;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Text\ArabicShaper;

/**
 * Le chemin inverse du façonnage : retrouver le texte saisi à partir des
 * formes dessinées, pour qu'un PDF reste cherchable.
 */
class ArabicShaperBaseLettersTest extends TestCase
{
    public function test_shaped_words_give_back_the_typed_letters(): void
    {
        foreach (['السلام', 'شيء', 'ڤيديو', 'خانۀ', 'ئۇيغۇر', 'تىلى', 'مُحَمَّد', 'کتاب ۱۲۳'] as $word) {
            $letters = [];

            foreach (mb_str_split(ArabicShaper::shape($word)) as $char) {
                array_push($letters, ...ArabicShaper::baseCodepoints(mb_ord($char)));
            }

            $this->assertSame($word, implode('', array_map(mb_chr(...), $letters)));
        }
    }

    /**
     * Aucune forme n'est partagée par deux lettres : l'inverse serait
     * ambigu et rendrait un texte faux.
     */
    public function test_every_contextual_form_comes_from_a_single_letter(): void
    {
        foreach (range(0x0621, 0x06D3) as $codepoint) {
            $letter = mb_chr($codepoint);

            foreach ([$letter, 'ب' . $letter, $letter . 'ب', 'ب' . $letter . 'ب'] as $context) {
                $letters = [];

                foreach (mb_str_split(ArabicShaper::shape($context)) as $char) {
                    array_push($letters, ...ArabicShaper::baseCodepoints(mb_ord($char)));
                }

                $this->assertSame($context, implode('', array_map(mb_chr(...), $letters)));
            }
        }
    }

    public function test_a_lam_alef_ligature_gives_two_letters_in_logical_order(): void
    {
        $this->assertSame([0x0644, 0x0627], ArabicShaper::baseCodepoints(0xFEFB));
        $this->assertSame([0x0644, 0x0627], ArabicShaper::baseCodepoints(0xFEFC));
        $this->assertSame([0x0644, 0x0622], ArabicShaper::baseCodepoints(0xFEF6));
    }

    public function test_any_other_character_is_returned_unchanged(): void
    {
        foreach ([0x41, 0x0628, 0x0640, 0x064E, 0x06C2, 0x200D, 0x1F600] as $codepoint) {
            $this->assertSame([$codepoint], ArabicShaper::baseCodepoints($codepoint));
        }
    }
}
