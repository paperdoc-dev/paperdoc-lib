<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Text;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Text\ArabicShaper;

/**
 * Le type de liaison de chaque lettre (Joining_Type d'Unicode) décide de
 * la forme de ses voisines autant que de la sienne. Les formes attendues
 * sont celles de fribidi, recoupées avec les types de liaison d'ICU.
 */
class ArabicShaperJoiningTest extends TestCase
{
    /**
     * La hamza ne se lie d'aucun côté : la lettre qui la précède prend sa
     * forme finale ou isolée, celle qui la suit repart en initiale ou isolée.
     */
    public function test_hamza_never_joins_its_neighbours(): void
    {
        $this->assertShapes([
            'شيء'   => 'FEB7 FEF2 FE80',
            'قراءة' => 'FED7 FEAE FE8D FE80 FE93',
            'بطء'   => 'FE91 FEC2 FE80',
            'ملء'   => 'FEE3 FEDE FE80',
            'تساءل' => 'FE97 FEB4 FE8E FE80 FEDD',
            'ءامن'  => 'FE80 FE8D FEE3 FEE6',
            // Après une lettre qui ne se lie qu'à droite, rien ne change.
            'ماء'   => 'FEE3 FE8E FE80',
        ]);
    }

    /**
     * Lettres d'emprunt et des langues voisines : elles ont leurs formes
     * dans le bloc Arabic Presentation Forms-A.
     */
    public function test_letters_with_forms_a_presentation_forms_are_shaped(): void
    {
        $this->assertShapes([
            'ڤيديو' => 'FB6C FEF4 FEAA FEF3 FEEE', // arabe « vidéo »
            'خانۀ'  => 'FEA7 FE8E FEE7 FBA5',      // persan
            'سنڌي'  => 'FEB3 FEE8 FB85 FEF1',      // sindhi
            'ئۇيغۇر' => 'FE8B FBD8 FEF3 FED0 FBD8 FEAD', // ouïghour
        ]);
    }

    /**
     * Une lettre sans forme de présentation reste telle quelle, mais elle
     * ne doit pas couper la liaison de ses voisines.
     */
    public function test_a_letter_without_presentation_form_keeps_its_neighbours_joined(): void
    {
        $this->assertShapes([
            'مکۂ'  => 'FEE3 FB91 06C2',      // ourdou, U+06C2
            'ئەو'  => 'FE8B 06D5 FEED',      // kurde, U+06D5 (ne se lie qu'à droite)
            'پښتو' => 'FB58 069A FE98 FEEE', // pachto, U+069A
        ]);
    }

    /**
     * L'alef maksura se lie des deux côtés : en ouïghour et en kirghize il
     * s'écrit au milieu des mots.
     */
    public function test_alef_maksura_is_dual_joining(): void
    {
        $this->assertShapes([
            'تىلى' => 'FE97 FBE9 FEE0 FEF0',
            'على'  => 'FECB FEE0 FEF0',
        ]);
    }

    /**
     * Le liant sans chasse (ZWJ) provoque la liaison, l'antiliant (ZWNJ)
     * la coupe : c'est tout leur rôle.
     */
    public function test_zero_width_joiner_causes_joining_and_non_joiner_breaks_it(): void
    {
        $this->assertShapes([
            "ه\u{200D}"   => 'FEEB 200D',
            "\u{200D}ه"   => '200D FEEA',
            "می\u{200C}خواهم" => 'FEE3 FBFD 200C FEA7 FEEE FE8D FEEB FEE2',
        ]);
    }

    /**
     * Marques et caractères de format sont transparents : la liaison passe
     * par-dessus, y compris la marque droite-à-gauche.
     */
    public function test_marks_and_format_characters_are_transparent(): void
    {
        $this->assertShapes([
            'بَب'           => 'FE91 064E FE90',
            "ب\u{200F}ب"   => 'FE91 200F FE90',
            "ب\u{08F0}ب"   => 'FE91 08F0 FE90',
        ]);
    }

    /**
     * Le noon ghunna se lie des deux côtés mais n'a ni forme initiale ni
     * forme médiane : à défaut, il garde la forme existante la plus proche
     * (finale quand il est lié à droite, isolée sinon).
     */
    public function test_a_missing_contextual_form_falls_back_to_the_closest_one(): void
    {
        $this->assertShapes([
            'ں'    => 'FB9E',
            'بں'   => 'FE91 FB9F',
            'ںب'   => 'FB9E FE90',
            'بںب'  => 'FE91 FB9F FE90',
        ]);
    }

    /**
     * Les lettres ajoutées par Unicode après le bloc de base (suppléments
     * arabes) ont elles aussi un type de liaison.
     */
    public function test_supplement_letters_have_a_joining_type(): void
    {
        $this->assertShapes([
            "ب\u{0750}ب" => 'FE91 0750 FE90', // se lie des deux côtés
            "ب\u{0759}ب" => 'FE91 0759 FE8F', // ne se lie qu'à droite
            "ب\u{08A0}ب" => 'FE91 08A0 FE90',
            "ب\u{08AA}ب" => 'FE91 08AA FE8F',
        ]);
    }

    /**
     * @param array<string, string> $expected texte logique → formes attendues
     */
    private function assertShapes(array $expected): void
    {
        foreach ($expected as $source => $forms) {
            $this->assertSame(
                $forms,
                self::hex(ArabicShaper::shape($source)),
                'façonnage de « ' . self::hex($source) . ' »',
            );
        }
    }

    private static function hex(string $text): string
    {
        $codes = [];

        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $codes[] = sprintf('%04X', mb_ord($char, 'UTF-8'));
        }

        return implode(' ', $codes);
    }
}
