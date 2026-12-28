<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Text\Bidi;

/**
 * Le sens d'un paragraphe (règles P2/P3 de [UAX #9]) se lit sur le
 * paragraphe entier : une fois celui-ci découpé en lignes, chaque ligne
 * doit être réordonnée avec ce sens-là, pas avec celui de son premier mot.
 */
class BidiParagraphDirectionTest extends TestCase
{
    public function test_first_strong_character_decides(): void
    {
        $this->assertFalse(Bidi::paragraphDirection('Hello שלום'));
        $this->assertTrue(Bidi::paragraphDirection('שלום Hello'));
        $this->assertTrue(Bidi::paragraphDirection('مرحبا world'));
    }

    /**
     * Chiffres, ponctuation et blancs ne sont pas des caractères forts.
     */
    public function test_weak_and_neutral_characters_are_skipped(): void
    {
        $this->assertTrue(Bidi::paragraphDirection('123 (…) שלום abc'));
        $this->assertTrue(Bidi::paragraphDirection('١٢٣ مرحبا'));
        $this->assertFalse(Bidi::paragraphDirection('42 % — total שלום'));
    }

    public function test_text_without_strong_character_has_no_direction(): void
    {
        $this->assertNull(Bidi::paragraphDirection(''));
        $this->assertNull(Bidi::paragraphDirection('123 (…) 45,6 %'));
    }

    public function test_directional_marks_count_as_strong_characters(): void
    {
        $this->assertTrue(Bidi::paragraphDirection("\u{200F}PDF 1.4"));
        $this->assertFalse(Bidi::paragraphDirection("\u{200E}אבג"));
    }

    /**
     * Le sens se lit sur chaque paragraphe rendu, latin compris : le lire
     * ne doit pas demander des dizaines de fois la taille du texte, qu'une
     * lettre se présente tout de suite ou jamais.
     */
    #[DataProvider('longParagraphs')]
    public function test_a_long_paragraph_is_not_decoded_at_once(string $pattern, ?bool $direction): void
    {
        $text = str_repeat($pattern, intdiv(2_000_000, strlen($pattern)));

        $before = memory_get_usage();
        memory_reset_peak_usage();

        $this->assertSame($direction, Bidi::paragraphDirection($text));
        $this->assertLessThan(1_000_000, memory_get_peak_usage() - $before);
    }

    /**
     * @return iterable<string, array{string, bool|null}>
     */
    public static function longParagraphs(): iterable
    {
        yield 'une lettre latine en tête' => ['lorem ipsum ', false];
        yield 'une lettre hébraïque en tête' => ['שלום ', true];
        yield 'aucun caractère fort' => ['1 234,56 € ', null];
    }

    /**
     * Où que tombe le premier caractère fort, et quoi qu'il le précède —
     * caractères de plusieurs octets ou octets isolés —, il est lu entier.
     */
    #[DataProvider('neutralPrefixes')]
    public function test_the_first_strong_character_is_found_at_any_distance(string $neutral): void
    {
        for ($length = 0; $length <= 5000; $length += $length < 80 ? 1 : 61) {
            $prefix = str_repeat($neutral, intdiv($length, strlen($neutral)))
                . str_repeat(' ', $length % strlen($neutral));

            $this->assertTrue(Bidi::paragraphDirection($prefix . '𐤀 abc'), "{$length} octets");
            $this->assertFalse(Bidi::paragraphDirection($prefix . '中 אבג'), "{$length} octets");
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function neutralPrefixes(): iterable
    {
        yield 'espaces' => [' '];
        yield 'trois octets par caractère' => ['€'];
        yield 'quatre octets par caractère' => ['😀'];
        yield 'octets de suite sans début' => ["\x80"];
        yield 'séquences incomplètes' => ["\xF0\x9F "];
    }

    /**
     * Le cas qui motive la méthode : la deuxième ligne d'un paragraphe
     * hébreu commence par un sigle latin. Réordonnée seule, elle passerait
     * pour une ligne gauche-à-droite et ses mots sortiraient à l'envers.
     */
    public function test_a_wrapped_line_is_reordered_with_the_direction_of_its_paragraph(): void
    {
        $paragraph = 'זהו מסמך בפורמט PDF תקני לחלוטין';
        $secondLine = 'PDF תקני לחלוטין';

        $direction = Bidi::paragraphDirection($paragraph);

        $this->assertTrue($direction);
        $this->assertFalse(Bidi::paragraphDirection($secondLine));
        $this->assertSame('ןיטולחל ינקת PDF', Bidi::reorder($secondLine, $direction));

        // Et l'inverse : un mot hébreu en tête de ligne d'un paragraphe anglais.
        $direction = Bidi::paragraphDirection('International שלום is a word');

        $this->assertFalse($direction);
        $this->assertSame('םולש is a word', Bidi::reorder('שלום is a word', $direction));
    }
}
