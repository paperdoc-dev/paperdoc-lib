<?php

declare(strict_types=1);

namespace Paperdoc\Support\Ole2;

/**
 * Textes du flux « \005SummaryInformation » des fichiers .doc, .xls et
 * .ppt (titre, auteur…), conformément à [MS-OLEPS].
 *
 * @internal
 */
final class SummaryInformation
{
    public const STREAM = "\x05SummaryInformation";

    public const TITLE    = 2;
    public const AUTHOR   = 4;
    public const COMMENTS = 6;

    private const CODE_PAGE = 1;

    private const VT_I2     = 2;
    private const VT_LPSTR  = 30;
    private const VT_LPWSTR = 31;

    /**
     * @param array<int, int> $offsets position de chaque propriété dans le flux
     * @param int|null $codePage page de code des VT_LPSTR, null si non déclarée
     */
    private function __construct(
        private readonly string $data,
        private readonly array $offsets,
        private readonly ?int $codePage,
    ) {}

    /**
     * Un flux tronqué ou incohérent ne lève pas d'erreur : les propriétés
     * illisibles sont absentes.
     */
    public static function fromStream(string $data): self
    {
        $offsets = [];

        // PropertySetStream : la position du premier jeu de propriétés est
        // à l'octet 44 ; le jeu commence par sa taille, le nombre de
        // propriétés, puis leurs paires (identifiant, position).
        $set = self::uint32($data, 44);
        $count = $set === null ? null : self::uint32($data, $set + 4);

        for ($i = 0; $count !== null && $i < $count; $i++) {
            $id = self::uint32($data, $set + 8 + $i * 8);
            $offset = self::uint32($data, $set + 12 + $i * 8);

            if ($id === null || $offset === null) {
                break;
            }

            $offsets[$id] ??= $set + $offset;
        }

        $codePage = null;
        $at = $offsets[self::CODE_PAGE] ?? null;

        if ($at !== null && self::uint32($data, $at) === self::VT_I2) {
            // VT_I2 est signé, la page de code ne l'est pas : 65001 (UTF-8)
            // y est rangé comme -535.
            $value = self::uint32($data, $at + 4);
            $codePage = $value === null ? null : $value & 0xFFFF;
        }

        return new self($data, $offsets, $codePage);
    }

    /**
     * Texte UTF-8 d'une propriété, null si elle est absente, vide ou d'un
     * autre type.
     */
    public function text(int $property): ?string
    {
        $at = $this->offsets[$property] ?? null;

        if ($at === null) {
            return null;
        }

        $type = self::uint32($this->data, $at);
        $length = self::uint32($this->data, $at + 4);

        if ($length === null) {
            return null;
        }

        if ($type === self::VT_LPSTR) {
            if ($at + 8 + $length > strlen($this->data)) {
                return null;
            }

            $text = $this->decode(substr($this->data, $at + 8, $length));
        } elseif ($type === self::VT_LPWSTR) {
            // La longueur d'un VT_LPWSTR se compte en caractères UTF-16.
            $text = mb_convert_encoding(substr($this->data, $at + 8, $length * 2), 'UTF-8', 'UTF-16LE');
        } else {
            return null;
        }

        // Le texte s'arrête à son zéro final ; ce qui suit est du remplissage.
        $text = trim(explode("\0", $text, 2)[0]);

        return $text === '' ? null : $text;
    }

    /**
     * Décode un VT_LPSTR selon la page de code du jeu de propriétés.
     */
    private function decode(string $bytes): string
    {
        // 1252 et 65001 (UTF-8) sont déclarées à tort l'une pour l'autre
        // par certains producteurs : la validité du texte y est plus sûre.
        if ($this->codePage !== null && $this->codePage !== 1252 && $this->codePage !== 65001) {
            $encoding = match ($this->codePage) {
                1200    => 'UTF-16LE',
                10000   => 'MACINTOSH',
                default => 'CP' . $this->codePage,
            };

            try {
                $text = mb_convert_encoding($bytes, 'UTF-8', $encoding);
            } catch (\ValueError) {
                // Page de code inconnue de mbstring (1250, 1253…).
                $text = function_exists('iconv') ? @iconv($encoding, 'UTF-8', $bytes) : false;
            }

            if ($text !== false) {
                return $text;
            }
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    private static function uint32(string $data, int $offset): ?int
    {
        if ($offset + 4 > strlen($data)) {
            return null;
        }

        $parts = unpack('V', $data, $offset);

        return is_array($parts) && is_int($parts[1]) ? $parts[1] : null;
    }
}
