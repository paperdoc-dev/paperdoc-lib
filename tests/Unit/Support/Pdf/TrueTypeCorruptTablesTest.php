<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Pdf\TrueTypeFont;
use Paperdoc\Support\Pdf\TrueTypeSubset;

/**
 * Une police de quelques kilo-octets peut décrire des gigaoctets : des
 * glyphes qui se recouvrent, un nom répété des milliers de fois. Le travail
 * doit rester proportionnel à la taille du fichier.
 */
class TrueTypeCorruptTablesTest extends TestCase
{
    /**
     * Un glyphe sur deux couvre toute la table glyf (loca décroissante),
     * et chacun est un composite qui cite tous les autres.
     */
    public function test_overlapping_outlines_are_rejected_when_the_subset_is_closed(): void
    {
        $subset = new TrueTypeSubset($this->fontWithOverlappingOutlines(40));

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('Table loca corrompue');
        $subset->closeOverComponents([0 => 0, 2 => 1]);
    }

    public function test_overlapping_outlines_are_not_copied_over_and_over(): void
    {
        $subset = new TrueTypeSubset($this->fontWithOverlappingOutlines(40));

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage('Table loca corrompue');
        $subset->build(array_combine(range(0, 38, 2), range(0, 19)));
    }

    /**
     * Tous les glyphes d'une police valide tiennent dans la borne, chaîne
     * de composants comprise.
     */
    public function test_every_glyph_of_a_valid_font_fits_in_the_subset(): void
    {
        $tables = TrueTypeFixtures::tables(range(0x41, 0x44));
        $simple = TrueTypeFixtures::rectangle(500);
        $offset = strlen($simple);

        // Le glyphe 4 cite le 3, qui cite le 2.
        $tables['glyf'] = $simple . $simple . $simple . $this->composite([2]) . $this->composite([3]);
        $tables['loca'] = pack('N6', 0, $offset, $offset * 2, $offset * 3, $offset * 3 + 16, $offset * 3 + 32);

        $subset = new TrueTypeSubset(new TrueTypeFont(TrueTypeFixtures::file($tables)));

        $map = $subset->closeOverComponents([0 => 0, 4 => 1]);
        $this->assertSame([0 => 0, 4 => 1, 3 => 2, 2 => 3], $map);

        $file = $subset->build($map);
        $this->assertStringContainsString($this->composite([2]) . $this->composite([3]) . $simple, $file);

        // La police entière tient exactement dans la borne.
        $everything = [0 => 0, 1 => 1, 2 => 2, 3 => 3, 4 => 4];
        $this->assertSame($everything, $subset->closeOverComponents($everything));
        $this->assertStringContainsString($tables['glyf'], $subset->build($everything));
    }

    /**
     * Un seul glyphe peut remplir la table glyf de composants. Réécrire
     * leurs numéros revient à les parcourir une fois de plus : la
     * comparaison au parcours seul ne dépend pas de la machine.
     */
    public function test_a_composite_filling_the_font_is_renumbered_in_one_pass(): void
    {
        $tables = TrueTypeFixtures::tables([0x41]);
        $tables['glyf'] = pack('n5', 0xFFFF, 0, 0, 0, 0) . str_repeat(pack('n3', 0x0020, 1, 0), 170_000);
        $tables['loca'] = pack('N3', 0, 0, strlen($tables['glyf']));
        $subset = new TrueTypeSubset(new TrueTypeFont(TrueTypeFixtures::file($tables)));

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $map = $subset->closeOverComponents([0 => 0, 1 => 0x0102]);
        $walk = hrtime(true) - $start;

        $start = hrtime(true);
        $file = $subset->build($map);
        $build = hrtime(true) - $start;

        $this->assertStringContainsString(str_repeat(pack('n3', 0x0020, 0x0102, 0), 170_000), $file);
        $this->assertLessThan(20 * $walk, $build);
        $this->assertLessThan(16 * strlen($file), memory_get_peak_usage() - $before);
    }

    /**
     * Un nom PDF est limité à 127 caractères : au-delà, la chaîne ne sert
     * qu'à faire convertir des mégaoctets pour rien.
     */
    public function test_the_postscript_name_is_bounded(): void
    {
        $font = new TrueTypeFont(TrueTypeFixtures::file(
            TrueTypeFixtures::tables([0x41], str_repeat('A', 5000)),
        ));

        $this->assertSame(str_repeat('A', 127), $font->getPostScriptName());
    }

    private function fontWithOverlappingOutlines(int $count): TrueTypeFont
    {
        $tables = TrueTypeFixtures::tables(range(0x41, 0x41 + $count - 2));
        $tables['glyf'] = $this->composite(range(0, $count - 1));
        $tables['loca'] = '';

        for ($i = 0; $i <= $count; $i++) {
            $tables['loca'] .= pack('N', $i % 2 === 0 ? 0 : strlen($tables['glyf']));
        }

        return new TrueTypeFont(TrueTypeFixtures::file($tables));
    }

    /**
     * @param list<int> $components
     */
    private function composite(array $components): string
    {
        $data = pack('n5', 0xFFFF, 0, 0, 0, 0);

        foreach ($components as $index => $glyph) {
            $data .= pack('n3', $index === array_key_last($components) ? 0 : 0x0020, $glyph, 0);
        }

        return $data;
    }
}
