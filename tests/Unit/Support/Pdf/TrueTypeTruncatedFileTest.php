<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Pdf\TrueTypeFont;
use Paperdoc\Support\Pdf\TrueTypeSubset;

/**
 * Un téléchargement interrompu laisse le répertoire de tables intact — il
 * est en tête de fichier — et perd les contours. Accepter une telle police
 * produit un PDF dont le texte est présent, sélectionnable et invisible.
 */
class TrueTypeTruncatedFileTest extends TestCase
{
    public function test_a_font_cut_anywhere_is_rejected(): void
    {
        $file = TrueTypeFixtures::file(TrueTypeFixtures::tables([0x41, 0x42, 0x43]));

        $this->assertSame(4, (new TrueTypeFont($file))->getNumGlyphs());

        for ($length = strlen($file) - 1; $length >= 12; $length--) {
            try {
                new TrueTypeFont(substr($file, 0, $length), 'police.ttf');
            } catch (RendererException $e) {
                $this->assertStringContainsString('Fichier TrueType tronqué', $e->getMessage());
                $this->assertStringContainsString('police.ttf', $e->getMessage());

                continue;
            }

            $this->fail("police coupée à {$length} octets sur " . strlen($file) . ' acceptée');
        }
    }

    /**
     * Les tables recopiées ou embarquées sans être lues comptent aussi :
     * une police CFF est embarquée entière.
     */
    #[DataProvider('tablesPastTheEnd')]
    public function test_a_needed_table_past_the_end_of_the_file_is_reported(string $tag, bool $cff): void
    {
        $file = self::fileWithTablePastTheEnd($tag, $cff);

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage("Fichier TrueType tronqué (table « {$tag} »)");
        new TrueTypeFont($file);
    }

    /**
     * D'une police à contours glyf, le PDF ne reçoit que les tables du
     * sous-ensemble : une table étrangère à celui-ci peut manquer sans que
     * rien ne change à la page.
     */
    #[DataProvider('unusedTables')]
    public function test_an_unused_table_past_the_end_of_the_file_is_ignored(string $tag): void
    {
        $intact = new TrueTypeFont(TrueTypeFixtures::file(TrueTypeFixtures::tables([0x41])));
        $font = new TrueTypeFont(self::fileWithTablePastTheEnd($tag, false));

        $this->assertNull($font->getTable($tag));
        $this->assertSame(1, $font->glyphForCodepoint(0x41));
        $this->assertSame(
            (new TrueTypeSubset($intact))->build([0 => 0, 1 => 1]),
            (new TrueTypeSubset($font))->build([0 => 0, 1 => 1]),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusedTables(): iterable
    {
        foreach (['GSUB', 'GPOS', 'DSIG'] as $tag) {
            yield $tag => [$tag];
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function tablesPastTheEnd(): iterable
    {
        foreach ([
            'head', 'hhea', 'maxp', 'hmtx', 'cmap', 'glyf', 'loca',
            'OS/2', 'post', 'name', 'cvt ', 'fpgm', 'prep', 'gasp',
        ] as $tag) {
            yield $tag => [$tag, false];
        }

        foreach (['CFF ', 'GPOS', 'DSIG'] as $tag) {
            yield trim($tag) . ' (contours CFF)' => [$tag, true];
        }
    }

    /**
     * Le bourrage qui suit la dernière table n'en fait pas partie : bien
     * des outils ne l'écrivent pas.
     */
    public function test_missing_padding_after_the_last_table_is_accepted(): void
    {
        $tables = TrueTypeFixtures::tables([0x41]);
        $tables['glyf'] = substr($tables['glyf'], 0, -1);
        $file = TrueTypeFixtures::file($tables);

        $this->assertSame(1, (new TrueTypeFont(substr($file, 0, -1)))->glyphForCodepoint(0x41));
    }

    /**
     * Sans loca, rien ne situe les contours : la police ne peut être ni
     * découpée ni affichée.
     */
    public function test_outlines_without_an_index_are_rejected(): void
    {
        $tables = TrueTypeFixtures::tables([0x41]);
        unset($tables['loca']);

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('Table TrueType « loca » absente');
        new TrueTypeFont(TrueTypeFixtures::file($tables));
    }

    private static function fileWithTablePastTheEnd(string $tag, bool $cff): string
    {
        $tables = $cff
            ? TrueTypeFixtures::cffTables([0x41], str_repeat('C', 40))
            : TrueTypeFixtures::tables([0x41]);
        $tables[$tag] ??= str_repeat("\x00", 16);
        $file = TrueTypeFixtures::file($tables);

        return substr_replace($file, pack('N', strlen($file)), (int) strpos($file, $tag) + 12, 4);
    }
}
