<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Pdf\TrueTypeFont;

/**
 * Décodage du texte et repli des formes contextuelles arabes.
 */
class TrueTypeCodepointsTest extends TestCase
{
    public function test_text_is_decoded_in_order(): void
    {
        $font = self::font([0x41]);

        $this->assertSame([], $font->codepoints(''));
        $this->assertSame([0x41], $font->codepoints('A'));
        $this->assertSame([0x41, 0xE9, 0x416, 0x4E2D, 0x1F600, 0], $font->codepoints("AéЖ中😀\0"));

        $long = str_repeat('Aé中😀', 5000);
        $this->assertSame(mb_ord('😀'), $font->codepoints($long)[19999]);
        $this->assertCount(20000, $font->codepoints($long));
    }

    /**
     * Un tableau d'entiers pèse au moins seize octets par caractère : le
     * résultat en est un, le décodage ne doit pas en monter d'autres.
     */
    public function test_a_long_text_is_decoded_without_intermediate_copies(): void
    {
        $font = self::font([0x41]);
        $text = str_repeat('lorem ipsum ', 100_000);
        $font->codepoints('A');

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $codepoints = $font->codepoints($text);
        $peak = memory_get_peak_usage() - $before;

        $this->assertCount(strlen($text), $codepoints);
        $this->assertLessThan(2 * (memory_get_usage() - $before), $peak);
    }

    /**
     * Un octet invalide donne le caractère de substitution de mbstring,
     * jamais une liste décalée.
     */
    public function test_invalid_utf8_does_not_shift_the_following_characters(): void
    {
        $codepoints = self::font([0x41])->codepoints("A\xFFB");

        $this->assertCount(3, $codepoints);
        $this->assertSame(0x41, $codepoints[0]);
        $this->assertSame(0x42, $codepoints[2]);
    }

    /**
     * Les formes de présentation sont facultatives dans une police : Noto
     * Kufi Arabic n'en a aucune, d'autres n'ont que celles de l'arabe.
     * La lettre de base, détachée mais lisible, vaut mieux qu'un carré.
     */
    public function test_a_missing_contextual_form_falls_back_to_its_letter(): void
    {
        // beh, veh et la forme initiale de beh.
        $font = self::font([0x0628, 0x06A4, 0xFE91]);

        $this->assertSame(3, $font->glyphForCodepoint(0xFE91), 'une forme présente reste employée');
        $this->assertSame(1, $font->glyphForCodepoint(0xFE92));
        $this->assertSame(2, $font->glyphForCodepoint(0xFB6C));
        $this->assertSame([3, 1, 2], $font->glyphsForText("\u{FE91}\u{FE92}\u{FB6B}"));
    }

    public function test_no_letter_stands_in_for_a_ligature_or_an_unknown_character(): void
    {
        $font = self::font([0x0627, 0x0644]);

        $this->assertSame(0, $font->glyphForCodepoint(0xFEFB), 'lam-alef : deux lettres, un seul glyphe');
        $this->assertSame(0, $font->glyphForCodepoint(0x0628));
        $this->assertSame(0, $font->glyphForCodepoint(0xFE92));
        $this->assertSame(0, $font->glyphForCodepoint(0x41));
    }

    /**
     * @param list<int> $codepoints
     */
    private static function font(array $codepoints): TrueTypeFont
    {
        return new TrueTypeFont(TrueTypeFixtures::file(TrueTypeFixtures::tables($codepoints)));
    }
}
