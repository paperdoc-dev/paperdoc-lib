<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Pdf\TrueTypeFont;

/**
 * Le coût de lecture d'une cmap est borné par la taille de l'espace des
 * codes, pas par ce que déclare l'en-tête : les segments d'une table valide
 * sont disjoints. Une police de quelques kilo-octets — ou un seul octet
 * abîmé — occupait sinon un processeur pendant des secondes.
 */
class TrueTypeCmapTest extends TestCase
{
    #[DataProvider('unboundedTables')]
    public function test_a_table_visiting_more_codes_than_exist_is_rejected(string $cmap): void
    {
        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('cmap corrompue');
        self::font($cmap);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unboundedTables(): iterable
    {
        yield 'segments superposés (format 4)' => [
            TrueTypeFixtures::cmap([[3, 1, TrueTypeFixtures::format4(array_fill(0, 50, [0, 0xFFFE, 1]))]]),
        ];

        yield 'groupes superposés (format 12)' => [
            TrueTypeFixtures::cmap([[3, 10, TrueTypeFixtures::format12(array_fill(0, 50, [0, 0x10FFFF, 1]))]]),
        ];

        $segments = [[0x41, 0x41, -0x40], [0xFFFF, 0xFFFF, 1]];
        $format4 = TrueTypeFixtures::format4($segments);

        // L'octet de poids fort de segCountX2 : la police réelle de l'audit.
        yield 'nombre de segments hors de la table (format 4)' => [
            TrueTypeFixtures::cmap([[3, 1, substr_replace($format4, pack('n', 0xC804), 6, 2)]]),
        ];

        yield 'nombre de groupes hors de la table (format 12)' => [
            TrueTypeFixtures::cmap([[3, 10, substr_replace(
                TrueTypeFixtures::format12([[0x41, 0x41, 1]]),
                pack('N', 0xFFFFFFFF),
                12,
                4,
            )]]),
        ];
    }

    /**
     * Déclarer mille fois la même sous-table multiplierait le travail
     * d'autant : un couple plateforme/encodage ne se lit qu'une fois.
     */
    public function test_a_repeated_encoding_record_is_read_once(): void
    {
        $first = TrueTypeFixtures::format4([[0x41, 0x41, 1 - 0x41], [0xFFFF, 0xFFFF, 1]]);
        $second = TrueTypeFixtures::format4([[0x41, 0x42, 2 - 0x41], [0xFFFF, 0xFFFF, 1]]);

        $font = self::font(TrueTypeFixtures::cmap([[3, 1, $first], [3, 1, $second]]));

        $this->assertSame(1, $font->glyphForCodepoint(0x41));
        $this->assertSame(0, $font->glyphForCodepoint(0x42));
    }

    /**
     * Un identifiant au-delà de numGlyphs ne désigne aucun contour : le
     * retenir dessinerait du vide sans signaler le glyphe manquant.
     */
    public function test_glyphs_the_font_does_not_have_are_not_mapped(): void
    {
        $format4 = self::font(TrueTypeFixtures::cmap([
            [3, 1, TrueTypeFixtures::format4([[0x41, 0x44, 1 - 0x41], [0xFFFF, 0xFFFF, 1]])],
        ]));
        $format12 = self::font(TrueTypeFixtures::cmap([
            [3, 10, TrueTypeFixtures::format12([[0x41, 0x44, 1], [0x1F600, 0x1F600, 70000]])],
        ]));

        foreach ([$format4, $format12] as $font) {
            $this->assertSame(1, $font->glyphForCodepoint(0x41));
            $this->assertSame(2, $font->glyphForCodepoint(0x42));
            $this->assertSame(0, $font->glyphForCodepoint(0x43));
            $this->assertSame(0, $font->glyphForCodepoint(0x44));
        }

        $this->assertSame(0, $format12->glyphForCodepoint(0x1F600));
    }

    /**
     * La borne n'écarte aucune table lisible : couverture complète du plan
     * de base, groupes dans le désordre, plages hors d'Unicode ignorées.
     */
    public function test_unusual_but_bounded_tables_are_still_read(): void
    {
        $fullPlane = self::font(TrueTypeFixtures::cmap([
            [0, 3, TrueTypeFixtures::format4([[0, 0xFFFE, 0], [0xFFFF, 0xFFFF, 1]])],
            [3, 1, TrueTypeFixtures::format4([[0, 0xFFFE, 0], [0xFFFF, 0xFFFF, 1]])],
        ]));

        $this->assertSame(1, $fullPlane->glyphForCodepoint(1));
        $this->assertSame(2, $fullPlane->glyphForCodepoint(2));

        $unsorted = self::font(TrueTypeFixtures::cmap([[3, 10, TrueTypeFixtures::format12([
            [0x1F600, 0x1F600, 2],
            [0x41, 0x41, 1],
            [0x42, 0xFFFFFFFF, 1],
            [0x50, 0x4F, 1],
        ])]]));

        $this->assertSame(1, $unsorted->glyphForCodepoint(0x41));
        $this->assertSame(2, $unsorted->glyphForCodepoint(0x1F600));
        $this->assertSame(0, $unsorted->glyphForCodepoint(0x42));
    }

    /** Police de trois glyphes portant la table cmap donnée. */
    private static function font(string $cmap): TrueTypeFont
    {
        return new TrueTypeFont(TrueTypeFixtures::file(
            ['cmap' => $cmap] + TrueTypeFixtures::tables([0x41, 0x42]),
        ));
    }
}
