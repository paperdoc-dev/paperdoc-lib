<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

/**
 * Polices fabriquées en mémoire pour les tests TrueType*Test : chaque
 * table peut être remplacée ou abîmée séparément, ce qu'une police du
 * système ne permet pas.
 */
final class TrueTypeFixtures
{
    /**
     * Tables d'une police TrueType valide : .notdef puis un glyphe
     * rectangulaire par point de code.
     *
     * @param list<int> $codepoints
     * @return array<string, string>
     */
    public static function tables(array $codepoints, string $postScriptName = 'PaperdocTest'): array
    {
        $count = count($codepoints) + 1;
        $glyph = self::rectangle(500);
        $glyf = str_repeat($glyph, $count);
        $loca = '';

        for ($i = 0; $i <= $count; $i++) {
            $loca .= pack('N', $i * strlen($glyph));
        }

        $segments = [];

        foreach ($codepoints as $index => $codepoint) {
            $segments[] = [$codepoint, $codepoint, $index + 1 - $codepoint];
        }

        $segments[] = [0xFFFF, 0xFFFF, 1];

        return [
            'cmap' => self::cmap([[3, 1, self::format4($segments)]]),
            'glyf' => $glyf,
            'head' => pack('N4', 0x00010000, 0x00010000, 0, 0x5F0F3CF5) . pack('n2', 0x000B, 1000)
                . str_repeat("\x00", 16) . pack('n9', 0, 0, 1000, 800, 0, 8, 2, 1, 0),
            'hhea' => pack('N', 0x00010000) . pack('n3', 800, 0xFFFF & -200, 0)
                . pack('n', 1000) . str_repeat("\x00", 22) . pack('n', $count),
            'hmtx' => str_repeat(pack('n2', 600, 50), $count),
            'loca' => $loca,
            'maxp' => pack('N', 0x00010000) . pack('n', $count) . str_repeat("\x00", 26),
            'name' => pack('n3', 0, 1, 18) . pack('n6', 1, 0, 0, 6, strlen($postScriptName), 0) . $postScriptName,
        ];
    }

    /**
     * Même jeu de tables, contours CFF : la bibliothèque ne lit pas la
     * table CFF, seule sa présence compte.
     *
     * @param list<int> $codepoints
     * @return array<string, string>
     */
    public static function cffTables(array $codepoints, string $cff, string $postScriptName = 'PaperdocTest'): array
    {
        $tables = self::tables($codepoints, $postScriptName);
        unset($tables['glyf'], $tables['loca']);

        return ['CFF ' => $cff] + $tables;
    }

    /**
     * Fichier .ttf ou .otf complet. `glyf` vient en dernier, comme dans la
     * plupart des polices réelles.
     *
     * @param array<string, string> $tables
     */
    public static function file(array $tables): string
    {
        ksort($tables);

        $physical = array_keys($tables);
        usort($physical, static fn (string $a, string $b): int => [$a === 'glyf', $a] <=> [$b === 'glyf', $b]);

        $offset = 12 + count($tables) * 16;
        $offsets = [];
        $body = '';

        foreach ($physical as $tag) {
            $padded = $tables[$tag] . str_repeat("\x00", (4 - strlen($tables[$tag]) % 4) % 4);
            $offsets[$tag] = $offset;
            $offset += strlen($padded);
            $body .= $padded;
        }

        $directory = '';

        foreach ($tables as $tag => $data) {
            $directory .= $tag . pack('N3', 0, $offsets[$tag], strlen($data));
        }

        return (isset($tables['CFF ']) ? 'OTTO' : pack('N', 0x00010000))
            . pack('n4', count($tables), 128, 3, 0) . $directory . $body;
    }

    /**
     * Collection ttcf : les décalages de tables y sont absolus.
     *
     * @param list<string> $files
     */
    public static function collection(array $files): string
    {
        $cursor = 12 + count($files) * 4;
        $offsets = '';
        $bodies = '';

        foreach ($files as $file) {
            $offsets .= pack('N', $cursor);

            for ($i = 0; $i < ord($file[5]); $i++) {
                $position = 12 + $i * 16 + 8;
                $file = substr_replace($file, pack('N', self::uint32($file, $position) + $cursor), $position, 4);
            }

            $bodies .= $file;
            $cursor += strlen($file);
        }

        return 'ttcf' . pack('N2', 0x00010000, count($files)) . $offsets . $bodies;
    }

    /**
     * @param list<array{int, int, string}> $subtables [plateforme, encodage, sous-table]
     */
    public static function cmap(array $subtables): string
    {
        $records = '';
        $body = '';

        foreach ($subtables as [$platform, $encoding, $subtable]) {
            $records .= pack('n2N', $platform, $encoding, 4 + count($subtables) * 8 + strlen($body));
            $body .= $subtable;
        }

        return pack('n2', 0, count($subtables)) . $records . $body;
    }

    /**
     * @param list<array{int, int, int}> $segments [premier code, dernier code, idDelta]
     */
    public static function format4(array $segments): string
    {
        $starts = $ends = $deltas = '';

        foreach ($segments as [$start, $end, $delta]) {
            $starts .= pack('n', $start);
            $ends .= pack('n', $end);
            $deltas .= pack('n', $delta & 0xFFFF);
        }

        $count = count($segments);

        return pack('n7', 4, min(0xFFFF, 16 + $count * 8), 0, $count * 2, 0, 0, 0)
            . $ends . pack('n', 0) . $starts . $deltas . str_repeat("\x00\x00", $count);
    }

    /**
     * @param list<array{int, int, int}> $groups [premier code, dernier code, premier glyphe]
     */
    public static function format12(array $groups): string
    {
        $data = pack('n2N3', 12, 0, 16 + count($groups) * 12, 0, count($groups));

        foreach ($groups as $group) {
            $data .= pack('N3', ...$group);
        }

        return $data;
    }

    public static function rectangle(int $width): string
    {
        return pack('n5', 1, 50, 0, 50 + $width, 700) . pack('n2', 3, 0) . str_repeat("\x01", 4)
            . pack('n4', 50, 0, $width, 0) . pack('n4', 0, 700, 0, 0xFFFF & -700) . "\x00\x00";
    }

    public static function uint32(string $data, int $offset): int
    {
        return (ord($data[$offset]) << 24) | (ord($data[$offset + 1]) << 16)
            | (ord($data[$offset + 2]) << 8) | ord($data[$offset + 3]);
    }
}
