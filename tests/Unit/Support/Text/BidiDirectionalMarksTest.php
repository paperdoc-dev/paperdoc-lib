<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Text;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Text\Bidi;
use Paperdoc\Support\Text\BidiClass;

/**
 * Les marques directionnelles implicites — LRM (U+200E) et RLM (U+200F) —
 * sont des caractères forts sans dessin : elles existent pour corriger les
 * cas que l'algorithme implicite résout mal. Les sorties attendues sont
 * celles de fribidi.
 */
class BidiDirectionalMarksTest extends TestCase
{
    private const LRM = "\u{200E}";
    private const RLM = "\u{200F}";

    public function test_marks_are_strong_characters(): void
    {
        $this->assertSame(BidiClass::L, BidiClass::of(0x200E));
        $this->assertSame(BidiClass::R, BidiClass::of(0x200F));
    }

    /**
     * « C++ » dans de l'hébreu : sans marque les « + » passent devant le
     * « C » ; une LRM placée après eux les rattache au mot latin.
     */
    public function test_left_to_right_mark_keeps_trailing_symbols_with_the_latin_word(): void
    {
        $this->assertSame('הבוט ++C תפש', Bidi::reorder('שפת C++ טובה'));

        $this->assertSame(
            'הבוט C++' . self::LRM . ' תפש',
            Bidi::reorder('שפת C++' . self::LRM . ' טובה'),
        );

        $this->assertSame(
            '.C#' . self::LRM . '-ב בתכ אוה',
            Bidi::reorder('הוא כתב ב-C#' . self::LRM . '.'),
        );
    }

    /**
     * Règles P2/P3 : la marque est un caractère fort comme un autre, elle
     * fixe le sens du paragraphe quand elle vient en premier.
     */
    public function test_a_leading_mark_sets_the_paragraph_direction(): void
    {
        $this->assertSame(
            'ןקת אוה PDF 1.4' . self::RLM,
            Bidi::reorder(self::RLM . 'PDF 1.4 הוא תקן'),
        );

        $this->assertSame(
            self::LRM . 'גבא abc',
            Bidi::reorder(self::LRM . 'אבג abc'),
        );
    }

    /**
     * Une RLM peut être le seul caractère droite-à-gauche du texte : elle
     * ne doit pas échapper au filtre qui épargne l'algorithme au latin.
     */
    public function test_a_mark_alone_triggers_the_algorithm(): void
    {
        $this->assertSame(
            '!Hello world' . self::RLM,
            Bidi::reorder(self::RLM . 'Hello world!'),
        );

        // En fin de paragraphe gauche-à-droite, elle ne déplace rien.
        $this->assertSame(
            'Hello world!' . self::RLM,
            Bidi::reorder('Hello world!' . self::RLM),
        );
    }
}
