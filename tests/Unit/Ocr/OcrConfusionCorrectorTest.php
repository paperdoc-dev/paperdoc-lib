<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\PostProcessing\{NgramScorer, OcrConfusionCorrector, PipelineFactory};

class OcrConfusionCorrectorTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function correctTexts(): array
    {
        return array_map(static fn (string $text): array => [$text], [
            'words with rn'        => 'A modern government journal about internal return policy, governed by eternal concerns',
            'words with vv and cI' => 'A savvy McIntosh revved the engine',
            'words holding "tbe"'  => 'The heartbeat of the Postbeamte',
            'e-mail address'       => 'bernard.fournier@corner-shop.com or j0hnny2O24@example.com',
            'URL'                  => 'https://example.com/return/page10 and www.corner.com/1O2',
            'quantities and units' => 'Vitamin B12 500mg, disk 250GB, 5G network, 0,5l of water, 1,5G',
            'names with a number'  => 'COVID-19 and Windows10 on Route A10, HbA1c, H1N1, CO2',
            'IBAN'                 => 'IBAN GB29NWBK60161331926819',
            'references'           => 'Contract 123B456, flat 12-B-3, section 3.I.2, department 2B, order 45S10',
            'numbers'              => '1 250,00 EUR on 12/03/2024 at 10:45',
            'litres'               => 'Consommation 5l/100 km, 6,5l/100km, 10l/100km ; bidon 5l/20l, 1l:5, 2l.5, 2l,50',
            'cable sizes'          => 'câble 3G1,5 mm², 5G2,5 mm² et 3G0,75 mm² (H07RN-F 3G1.50), 4G10/2',
            'steel sections'       => '10I20 et 5I10, Ø12I14',
            'references with a separator' => 'Lot 12B34/5, 12S34/5, 12G45:3, 10B5.2, R1S2.3, 20B5, 19S5 and 20G4',
            'ordinals'             => 'Ley 3o.2, 4o:3, 3o/5, 1o.1',
            'octal literal'        => 'chmod 0o755',
            'identifiers'          => 'GET /v1beta/models, v1alpha, sha1sum, web1st, abc1def, hba1c',
            'French ordinals'      => 'jan1er, sujet1er',
        ]);
    }

    #[DataProvider('correctTexts')]
    public function test_correct_text_is_left_alone(string $text): void
    {
        $this->assertSame($text, $this->process(new OcrConfusionCorrector(), $text));

        $pipeline = PipelineFactory::fromConfig(['char_substitution' => true, 'patterns' => false, 'structure' => false]);
        $this->assertNotNull($pipeline);
        $this->assertSame($text, $pipeline->process($text));
    }

    /** @return array<string, array{string, string}> */
    public static function confusions(): array
    {
        return [
            'letter O in a number'          => ['Total 2O24 and 1O0', 'Total 2024 and 100'],
            'letters in a date'             => ['12/O5/2O24, 1.2S0,00', '12/05/2024, 1.250,00'],
            'letters in an amount'          => ['1.2S0,00 and 3l5,20', '1.250,00 and 315,20'],
            'zero in an upper-case word'    => ['W0RLD', 'WORLD'],
            'zero in a lower-case word'     => ['le m0nde entier', 'le monde entier'],
            'letters in a time'             => ['1O:45, l0:30 and 1l:30', '10:45, l0:30 and 11:30'],
            'letters in a year'             => ['20l4 and (20I9).', '2014 and (2019).'],
            'one in a date'                 => ['(l2/05/2024) 1l/05/2024 12/l0/2024', '(l2/05/2024) 11/05/2024 12/10/2024'],
            'whole-word confusions'         => ['Iooking at tbe page', 'looking at the page'],
            'ligature and stray pipe'       => ['ﬁnal resu|t', 'final result'],
        ];
    }

    #[DataProvider('confusions')]
    public function test_evident_confusions_are_corrected(string $text, string $expected): void
    {
        $this->assertSame($expected, $this->process(new OcrConfusionCorrector(), $text));
    }

    public function test_ambiguous_letter_pairs_need_a_lexicon(): void
    {
        $known = array_flip(['modern', 'modem', 'window', 'dog', 'corner', 'journal', 'comer']);
        $corrector = new OcrConfusionCorrector(isKnownWord: fn (string $word): bool => isset($known[$word]));

        $this->assertSame(
            'A modern, Window with a dog; Modern',
            $this->process($corrector, 'A rnodern, Windovv with a cIog; Modern'),
        );
        $this->assertSame('modern corner journal', $this->process($corrector, 'modern corner journal'));
        $this->assertSame('unknown fernery', $this->process($corrector, 'unknown fernery'));
    }

    /** Nothing but the word itself tells "comp1ete" from "sha1sum". */
    public function test_a_one_in_a_word_needs_a_lexicon(): void
    {
        $corrector = new OcrConfusionCorrector(isKnownWord: fn (string $word): bool => $word === 'complete');

        $this->assertSame('A (Complete) sha1sum', $this->process($corrector, 'A (Comp1ete) sha1sum'));
        $this->assertSame('A (Comp1ete) sha1sum', $this->process(new OcrConfusionCorrector(), 'A (Comp1ete) sha1sum'));
    }

    public function test_factory_uses_the_spelling_dictionary_as_lexicon(): void
    {
        $dictionary = (string) tempnam(sys_get_temp_dir(), 'pd_dict_');
        file_put_contents($dictionary, "modern\t500\njournal\t500\n");

        try {
            $pipeline = PipelineFactory::fromConfig([
                'spell_correction' => ['enabled' => true, 'dictionary' => $dictionary, 'min_word_length' => 50],
                'patterns'         => false,
                'structure'        => false,
            ]);
        } finally {
            unlink($dictionary);
        }

        $this->assertNotNull($pipeline);
        $this->assertSame(['ocr_confusion', 'spell_correction'], array_map(fn ($layer) => $layer->getName(), $pipeline->getLayers()));
        $this->assertSame('modern journal, corner', $pipeline->process('rnodern journal, corner'));
    }

    public function test_words_to_ignore_are_known_to_every_layer(): void
    {
        $dictionary = (string) tempnam(sys_get_temp_dir(), 'pd_dict_');
        file_put_contents($dictionary, "loma\t500\ncomer\t500\n");
        $model = (string) tempnam(sys_get_temp_dir(), 'pd_ngram_');
        $scorer = new NgramScorer();
        $scorer->train(str_repeat('met loma today ', 200));
        $scorer->saveModel($model);

        try {
            $pipeline = PipelineFactory::fromConfig([
                'spell_correction' => ['enabled' => true, 'dictionary' => $dictionary, 'ignore' => ['Lorna', 'corner', 'lomé']],
                'ngram'            => ['enabled' => true, 'model_path' => $model],
                'patterns'         => false,
                'structure'        => false,
            ]);
        } finally {
            unlink($dictionary);
            unlink($model);
        }

        $this->assertNotNull($pipeline);
        $this->assertCount(3, $pipeline->getLayers());
        $this->assertSame('Lorna met us at the corner', $pipeline->process('Lorna met us at the corner'));
        $this->assertSame('met lomé today', $pipeline->process('met lomé today'));
        $this->assertSame('met loma today', $pipeline->process('met lomc today'));
    }

    public function test_custom_tables_are_applied_as_given(): void
    {
        $corrector = new OcrConfusionCorrector(['5' => 'S', '8' => 'B', 'ii' => 'u'], ['Z' => '2'], ['/~/' => '-']);

        $this->assertSame('SALUT BONJOUR modern W0RLD', $this->process($corrector, '5ALUT 8ONJOUR modern W0RLD'));
        $this->assertSame('bouton 2024 a-b', $this->process($corrector, 'boiiton Z024 a~b'));
    }

    public function test_custom_tables_given_in_the_configuration_keep_their_digit_keys(): void
    {
        $pipeline = PipelineFactory::fromConfig([
            'char_substitution' => ['word' => ['5' => 'S', '8' => 'B'], 'digit' => ['Z' => '2']],
            'patterns'          => false,
            'structure'         => false,
        ]);

        $this->assertNotNull($pipeline);
        $this->assertSame('SALUT BONJOUR modern 2024', $pipeline->process('5ALUT 8ONJOUR modern Z024'));
    }

    private function process(OcrConfusionCorrector $corrector, string $text): string
    {
        $context = [];

        return $corrector->process($text, $context);
    }
}
