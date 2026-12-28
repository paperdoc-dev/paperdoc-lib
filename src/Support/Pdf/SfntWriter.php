<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

/**
 * Assemble des tables TrueType/OpenType en un fichier de police : en-tête,
 * répertoire trié, tables alignées sur quatre octets.
 *
 * @internal
 */
final class SfntWriter
{
    /**
     * @param int                   $version 0x00010000 (contours TrueType) ou 'OTTO' (contours CFF)
     * @param array<string, string> $tables  étiquette → contenu
     */
    public static function assemble(int $version, array $tables): string
    {
        ksort($tables);

        $count = count($tables);
        $searchRange = 1;
        $entrySelector = 0;

        while ($searchRange * 2 <= $count) {
            $searchRange *= 2;
            $entrySelector++;
        }

        $searchRange *= 16;

        $header = pack('N', $version)
            . pack('n', $count)
            . pack('n', $searchRange)
            . pack('n', $entrySelector)
            . pack('n', $count * 16 - $searchRange);

        $directory = '';
        $body = '';
        $offset = 12 + $count * 16;

        foreach ($tables as $tag => $data) {
            $padded = $data . str_repeat("\x00", (4 - (strlen($data) % 4)) % 4);

            // La somme de head se calcule checkSumAdjustment à zéro : ce
            // champ dépend lui-même des sommes de toutes les tables.
            $summed = $tag === 'head' ? substr_replace($padded, "\x00\x00\x00\x00", 8, 4) : $padded;

            $directory .= substr(sprintf('%-4s', $tag), 0, 4)
                . pack('N', self::checksum($summed))
                . pack('N', $offset)
                . pack('N', strlen($data));

            $body .= $padded;
            $offset += strlen($padded);
        }

        return $header . $directory . $body;
    }

    private static function checksum(string $data): int
    {
        $sum = 0;

        // Par tranches : une police CJK pèse des mégaoctets, et la décoder
        // d'un bloc demanderait des dizaines de fois sa taille en mémoire.
        foreach (str_split($data, 8192) as $chunk) {
            foreach (unpack('N*', $chunk) ?: [] as $word) {
                $sum += is_int($word) ? $word : 0;
            }

            $sum &= 0xFFFFFFFF;
        }

        return $sum;
    }
}
