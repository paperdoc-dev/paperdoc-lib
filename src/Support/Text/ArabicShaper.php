<?php

declare(strict_types=1);

namespace Paperdoc\Support\Text;

/**
 * Façonnage contextuel de l'arabe.
 *
 * Une lettre arabe change de forme selon ses voisines : isolée, initiale,
 * médiane ou finale. Les polices OpenType font ce travail via leurs tables
 * GSUB, mais un PDF adresse les glyphes directement — sans façonnage
 * préalable les lettres sortent toutes en forme isolée, détachées les unes
 * des autres, ce qu'un lecteur arabe lit très mal.
 *
 * Cette classe remplace chaque lettre par la forme de présentation
 * correspondante (blocs Arabic Presentation Forms-A et -B, U+FB50–U+FDFF
 * et U+FE70–U+FEFF), que la plupart des polices arabes exposent dans leur
 * cmap. Une police qui ne l'a pas se replie sur la lettre de base, voir
 * TrueTypeFont::glyphForCodepoint().
 *
 * À appliquer dans l'ordre logique, avant le réordonnancement bidi.
 */
final class ArabicShaper
{
    /** Ne se lie qu'à droite (pas de forme initiale ni médiane). */
    private const JOIN_RIGHT = 'R';

    /** Se lie des deux côtés. */
    private const JOIN_DUAL = 'D';

    /** Marques et diacritiques : ignorés pour déterminer le contexte. */
    private const JOIN_TRANSPARENT = 'T';

    /** Ne se lie d'aucun côté. */
    private const JOIN_NONE = 'U';

    /**
     * Formes de présentation : point de code → [isolée, finale, initiale, médiane].
     * Une entrée à 0 signifie que la forme n'existe pas pour cette lettre.
     *
     * @var array<int, array{int, int, int, int}>
     */
    private const FORMS = [
        0x0621 => [0xFE80, 0,      0,      0],      // hamza
        0x0622 => [0xFE81, 0xFE82, 0,      0],      // alef madda
        0x0623 => [0xFE83, 0xFE84, 0,      0],      // alef hamza above
        0x0624 => [0xFE85, 0xFE86, 0,      0],      // waw hamza
        0x0625 => [0xFE87, 0xFE88, 0,      0],      // alef hamza below
        0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C], // yeh hamza
        0x0627 => [0xFE8D, 0xFE8E, 0,      0],      // alef
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92], // beh
        0x0629 => [0xFE93, 0xFE94, 0,      0],      // teh marbuta
        0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98], // teh
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C], // theh
        0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0], // jeem
        0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4], // hah
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8], // khah
        0x062F => [0xFEA9, 0xFEAA, 0,      0],      // dal
        0x0630 => [0xFEAB, 0xFEAC, 0,      0],      // thal
        0x0631 => [0xFEAD, 0xFEAE, 0,      0],      // reh
        0x0632 => [0xFEAF, 0xFEB0, 0,      0],      // zain
        0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4], // seen
        0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8], // sheen
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC], // sad
        0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0], // dad
        0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4], // tah
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8], // zah
        0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC], // ain
        0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0], // ghain
        0x0640 => [0x0640, 0x0640, 0x0640, 0x0640], // tatweel
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4], // feh
        0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8], // qaf
        0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC], // kaf
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0], // lam
        0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4], // meem
        0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8], // noon
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC], // heh
        0x0648 => [0xFEED, 0xFEEE, 0,      0],      // waw
        0x0649 => [0xFEEF, 0xFEF0, 0xFBE8, 0xFBE9], // alef maksura
        0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4], // yeh
        0x0671 => [0xFB50, 0xFB51, 0,      0],      // alef wasla
        0x0679 => [0xFB66, 0xFB67, 0xFB68, 0xFB69], // tteh
        0x067A => [0xFB5E, 0xFB5F, 0xFB60, 0xFB61], // tteheh
        0x067B => [0xFB52, 0xFB53, 0xFB54, 0xFB55], // beeh
        0x067E => [0xFB56, 0xFB57, 0xFB58, 0xFB59], // peh
        0x067F => [0xFB62, 0xFB63, 0xFB64, 0xFB65], // teheh
        0x0680 => [0xFB5A, 0xFB5B, 0xFB5C, 0xFB5D], // beheh
        0x0683 => [0xFB76, 0xFB77, 0xFB78, 0xFB79], // nyeh
        0x0684 => [0xFB72, 0xFB73, 0xFB74, 0xFB75], // dyeh
        0x0686 => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D], // tcheh
        0x0687 => [0xFB7E, 0xFB7F, 0xFB80, 0xFB81], // tcheheh
        0x0688 => [0xFB88, 0xFB89, 0,      0],      // ddal
        0x068C => [0xFB84, 0xFB85, 0,      0],      // dahal
        0x068D => [0xFB82, 0xFB83, 0,      0],      // ddahal
        0x068E => [0xFB86, 0xFB87, 0,      0],      // dul
        0x0691 => [0xFB8C, 0xFB8D, 0,      0],      // rreh
        0x0698 => [0xFB8A, 0xFB8B, 0,      0],      // jeh
        0x06A4 => [0xFB6A, 0xFB6B, 0xFB6C, 0xFB6D], // veh
        0x06A6 => [0xFB6E, 0xFB6F, 0xFB70, 0xFB71], // peheh
        0x06A9 => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91], // keheh
        0x06AD => [0xFBD3, 0xFBD4, 0xFBD5, 0xFBD6], // ng
        0x06AF => [0xFB92, 0xFB93, 0xFB94, 0xFB95], // gaf
        0x06B1 => [0xFB9A, 0xFB9B, 0xFB9C, 0xFB9D], // ngoeh
        0x06B3 => [0xFB96, 0xFB97, 0xFB98, 0xFB99], // gueh
        0x06BA => [0xFB9E, 0xFB9F, 0,      0],      // noon ghunna
        0x06BB => [0xFBA0, 0xFBA1, 0xFBA2, 0xFBA3], // rnoon
        0x06BE => [0xFBAA, 0xFBAB, 0xFBAC, 0xFBAD], // heh doachashmee
        0x06C0 => [0xFBA4, 0xFBA5, 0,      0],      // heh with yeh above
        0x06C1 => [0xFBA6, 0xFBA7, 0xFBA8, 0xFBA9], // heh goal
        0x06C5 => [0xFBE0, 0xFBE1, 0,      0],      // kirghiz oe
        0x06C6 => [0xFBD9, 0xFBDA, 0,      0],      // oe
        0x06C7 => [0xFBD7, 0xFBD8, 0,      0],      // u
        0x06C8 => [0xFBDB, 0xFBDC, 0,      0],      // yu
        0x06C9 => [0xFBE2, 0xFBE3, 0,      0],      // kirghiz yu
        0x06CB => [0xFBDE, 0xFBDF, 0,      0],      // ve
        0x06CC => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF], // farsi yeh
        0x06D0 => [0xFBE4, 0xFBE5, 0xFBE6, 0xFBE7], // e
        0x06D2 => [0xFBAE, 0xFBAF, 0,      0],      // yeh barree
        0x06D3 => [0xFBB0, 0xFBB1, 0,      0],      // yeh barree hamza
    ];

    /**
     * Ligatures lam-alef : [isolée, finale]. Une séquence lam + alef doit
     * fusionner en un seul glyphe, c'est obligatoire en arabe.
     *
     * @var array<int, array{int, int}>
     */
    private const LAM_ALEF = [
        0x0622 => [0xFEF5, 0xFEF6],
        0x0623 => [0xFEF7, 0xFEF8],
        0x0625 => [0xFEF9, 0xFEFA],
        0x0627 => [0xFEFB, 0xFEFC],
    ];

    /**
     * Type de liaison de chaque caractère des blocs arabes, en plages
     * [début, fin] : propriété Joining_Type d'Unicode (ArabicShaping.txt,
     * version 14). Il vaut pour toute lettre, qu'elle ait ou non une forme
     * de présentation : une lettre laissée telle quelle se lie quand même à
     * ses voisines. Ce qui n'est pas listé dans ces blocs — hamza, chiffres,
     * ponctuation — ne se lie pas.
     *
     * @var array<string, list<array{int, int}>>
     */
    private const JOINING_RANGES = [
        // Le tatweel (U+0640) provoque la liaison sans être une lettre :
        // pour ses voisines, il se comporte comme une lettre liée des deux côtés.
        self::JOIN_DUAL => [
            [0x0620, 0x0620], [0x0626, 0x0626], [0x0628, 0x0628], [0x062A, 0x062E],
            [0x0633, 0x0647], [0x0649, 0x064A], [0x066E, 0x066F], [0x0678, 0x0687],
            [0x069A, 0x06BF], [0x06C1, 0x06C2], [0x06CC, 0x06CC], [0x06CE, 0x06CE],
            [0x06D0, 0x06D1], [0x06FA, 0x06FC], [0x06FF, 0x06FF], [0x0750, 0x0758],
            [0x075C, 0x076A], [0x076D, 0x0770], [0x0772, 0x0772], [0x0775, 0x0777],
            [0x077A, 0x077F], [0x0883, 0x0886], [0x0889, 0x088D], [0x08A0, 0x08A9],
            [0x08AF, 0x08B0], [0x08B3, 0x08B8], [0x08BA, 0x08C8],
        ],
        // Acceptent une forme finale mais coupent la liaison vers la suivante.
        self::JOIN_RIGHT => [
            [0x0622, 0x0625], [0x0627, 0x0627], [0x0629, 0x0629], [0x062F, 0x0632],
            [0x0648, 0x0648], [0x0671, 0x0673], [0x0675, 0x0677], [0x0688, 0x0699],
            [0x06C0, 0x06C0], [0x06C3, 0x06CB], [0x06CD, 0x06CD], [0x06CF, 0x06CF],
            [0x06D2, 0x06D3], [0x06D5, 0x06D5], [0x06EE, 0x06EF], [0x0759, 0x075B],
            [0x076B, 0x076C], [0x0771, 0x0771], [0x0773, 0x0774], [0x0778, 0x0779],
            [0x0870, 0x0882], [0x088E, 0x088E], [0x08AA, 0x08AC], [0x08AE, 0x08AE],
            [0x08B1, 0x08B2], [0x08B9, 0x08B9],
        ],
        self::JOIN_TRANSPARENT => [
            [0x0610, 0x061A], [0x061C, 0x061C], [0x064B, 0x065F], [0x0670, 0x0670],
            [0x06D6, 0x06DC], [0x06DF, 0x06E4], [0x06E7, 0x06E8], [0x06EA, 0x06ED],
            [0x0898, 0x089F], [0x08CA, 0x08E1], [0x08E3, 0x08FF],
        ],
    ];

    /** @var array<int, string> type de liaison, mémoïsé par point de code */
    private static array $joiningTypes = [];

    /** @var array<int, list<int>>|null forme de présentation → lettres d'origine */
    private static ?array $baseLetters = null;

    /**
     * Remplace les lettres arabes par leur forme contextuelle. Le texte
     * reste dans l'ordre logique ; c'est au réordonnancement bidi de le
     * mettre en ordre visuel.
     */
    public static function shape(string $text): string
    {
        if (! self::containsArabic($text)) {
            return $text;
        }

        $codepoints = self::applyLamAlefLigatures(self::codepoints($text));
        $types = array_map(self::joiningType(...), $codepoints);

        $shaped = [];
        $previous = self::JOIN_NONE;

        foreach ($codepoints as $i => $codepoint) {
            // Les marques sont transparentes : la liaison passe par-dessus,
            // seules leurs voisines déterminent le contexte.
            if ($types[$i] === self::JOIN_TRANSPARENT) {
                $shaped[] = $codepoint;

                continue;
            }

            $forms = self::FORMS[$codepoint] ?? null;

            if ($forms === null) {
                $shaped[] = $codepoint;
                $previous = $types[$i];

                continue;
            }

            for ($next = $i + 1; ($types[$next] ?? null) === self::JOIN_TRANSPARENT; $next++);

            $joinsRight = $previous === self::JOIN_DUAL;
            $joinsLeft  = in_array($types[$next] ?? null, [self::JOIN_DUAL, self::JOIN_RIGHT], true);

            $shaped[] = match (true) {
                $joinsRight && $joinsLeft => $forms[3] ?: ($forms[1] ?: $forms[0]),
                $joinsRight               => $forms[1] ?: $forms[0],
                $joinsLeft                => $forms[2] ?: $forms[0],
                default                   => $forms[0],
            };

            $previous = $types[$i];
        }

        return self::toUtf8($shaped);
    }

    public static function containsArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }

    /**
     * Lettres d'origine d'une forme produite par shape() : la lettre de base
     * d'une forme contextuelle, lam puis alef — dans l'ordre logique — pour
     * une ligature. Tout autre point de code est rendu tel quel.
     *
     * Un PDF dessine les formes de présentation ; c'est ce qui permet d'y
     * associer le texte tel qu'il a été saisi.
     *
     * @return list<int>
     */
    public static function baseCodepoints(int $codepoint): array
    {
        if (self::$baseLetters === null) {
            $baseLetters = [];

            foreach (self::FORMS as $letter => $forms) {
                foreach ($forms as $form) {
                    if ($form !== 0 && $form !== $letter) {
                        $baseLetters[$form] = [$letter];
                    }
                }
            }

            foreach (self::LAM_ALEF as $alef => $ligatures) {
                foreach ($ligatures as $ligature) {
                    $baseLetters[$ligature] = [0x0644, $alef];
                }
            }

            self::$baseLetters = $baseLetters;
        }

        return self::$baseLetters[$codepoint] ?? [$codepoint];
    }

    /**
     * Fusionne lam + alef en une ligature unique — non optionnel en arabe.
     *
     * @param int[] $codepoints
     * @return int[]
     */
    private static function applyLamAlefLigatures(array $codepoints): array
    {
        $result = [];
        $count = count($codepoints);

        for ($i = 0; $i < $count; $i++) {
            $current = $codepoints[$i];
            $next = $codepoints[$i + 1] ?? null;

            if ($current === 0x0644 && $next !== null && isset(self::LAM_ALEF[$next])) {
                $previous = self::previousNonTransparent($result);
                $joinsRight = $previous !== null && self::joinsToFollowing($previous);

                $result[] = self::LAM_ALEF[$next][$joinsRight ? 1 : 0];
                $i++;

                continue;
            }

            $result[] = $current;
        }

        return $result;
    }

    /**
     * @param int[] $codepoints
     */
    private static function previousNonTransparent(array $codepoints): ?int
    {
        for ($i = count($codepoints) - 1; $i >= 0; $i--) {
            if (self::joiningType($codepoints[$i]) !== self::JOIN_TRANSPARENT) {
                return $codepoints[$i];
            }
        }

        return null;
    }

    /**
     * La lettre se lie-t-elle vers la suivante (donc à gauche) ?
     */
    private static function joinsToFollowing(int $codepoint): bool
    {
        return self::joiningType($codepoint) === self::JOIN_DUAL;
    }

    private static function joiningType(int $codepoint): string
    {
        return self::$joiningTypes[$codepoint] ??= self::resolveJoiningType($codepoint);
    }

    private static function resolveJoiningType(int $codepoint): string
    {
        // Une ligature lam-alef déjà formée accepte encore la liaison de la
        // lettre qui la précède : sans ce cas, celle-ci sortirait en forme
        // isolée et couperait le mot en deux.
        if ($codepoint >= 0xFEF5 && $codepoint <= 0xFEFC) {
            return self::JOIN_RIGHT;
        }

        // Le liant sans chasse (ZWJ) existe pour provoquer la liaison.
        if ($codepoint === 0x200D) {
            return self::JOIN_DUAL;
        }

        foreach (self::JOINING_RANGES as $type => $ranges) {
            foreach ($ranges as [$start, $end]) {
                if ($codepoint >= $start && $codepoint <= $end) {
                    return $type;
                }
            }
        }

        // Dans les blocs arabes la table fait foi : les signes de nombre
        // (U+0600–0605, U+06DD…) sont des caractères de format et ne sont
        // pourtant pas transparents.
        if (($codepoint >= 0x0600 && $codepoint <= 0x06FF)
            || ($codepoint >= 0x0750 && $codepoint <= 0x077F)
            || ($codepoint >= 0x0870 && $codepoint <= 0x08FF)) {
            return self::JOIN_NONE;
        }

        // Partout ailleurs, marques combinantes et caractères de format sont
        // transparents — sauf l'antiliant (ZWNJ), dont le rôle est justement
        // de couper la liaison, et les isolants directionnels (U+2066–2069).
        if ($codepoint !== 0x200C
            && ($codepoint < 0x2066 || $codepoint > 0x2069)
            && preg_match('/^[\p{Mn}\p{Me}\p{Cf}]$/u', mb_chr($codepoint, 'UTF-8') ?: '') === 1) {
            return self::JOIN_TRANSPARENT;
        }

        return self::JOIN_NONE;
    }

    /**
     * @return int[]
     */
    private static function codepoints(string $text): array
    {
        // Un seul unpack pour toute la chaîne : décoder caractère par
        // caractère coûtait plus cher que le façonnage lui-même.
        $unpacked = unpack('N*', mb_convert_encoding($text, 'UTF-32BE', 'UTF-8'));

        return $unpacked === false ? [] : array_values(array_filter($unpacked, 'is_int'));
    }

    /**
     * @param int[] $codepoints
     */
    private static function toUtf8(array $codepoints): string
    {
        $packed = '';

        foreach ($codepoints as $codepoint) {
            $packed .= pack('N', $codepoint);
        }

        return mb_convert_encoding($packed, 'UTF-8', 'UTF-32BE');
    }
}
