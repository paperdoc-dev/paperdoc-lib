<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\PostProcessing\{PatternValidator, PostProcessingPipeline};
use Paperdoc\Support\Cast;

class PatternValidatorTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function textsThatOnlyLookLikeEntities(): array
    {
        return array_map(static fn (string $text): array => [$text], [
            'version numbers'          => 'Paperdoc version 1.1.5 / PHP 8.2.12',
            'section number'           => 'voir le paragraphe 4.1.12 ci-dessous',
            'IP address'               => 'Serveur 10.0.12.254 en ligne',
            'out-of-range date'        => 'Lot 45-67-2024 livré',
            'mixed separators'         => 'Ref 12/03-2024',
            'column of numbers'        => "Colonne A\n1500\n2500\n3500\n4500",
            'years on two lines'       => "Total 2023\n2024 prévision",
            'numbers on two lines'     => "Lot 123 456 789\n123 45 pièces",
            'date on two lines'        => "Page 12.\n03. 2024",
            'IBAN with a wrong digit'  => 'IBAN FR76 3000 6000 0112 3456 7890 188',
            'two-digit year'           => 'Né le 12/03/98 à Lyon',
            'fertilisers'              => 'Engrais NPK 10-10-20, mélange 20-10-10',
            'pages, scores and sizes'  => 'Pages 3-4-10, score 6-4-12, taille 10-12-14, bus 5/6/12',
        ]);
    }

    #[DataProvider('textsThatOnlyLookLikeEntities')]
    public function test_text_is_left_intact(string $text): void
    {
        $this->assertSame($text, $this->process($text)[0]);
    }

    /** @return array<string, array{string, string, string, list<string>}> */
    public static function entities(): array
    {
        return [
            'date'                        => ['Fait le 3/4/2024 à Lyon', 'Fait le 03/04/2024 à Lyon', 'date', ['03/04/2024']],
            'date, dots and spaces'       => ['Fait le 3 . 4 . 2024.', 'Fait le 03/04/2024.', 'date', ['03/04/2024']],
            'date, two-digit year'        => ['Le 05/11/87', 'Le 05/11/87', 'date', ['05/11/87']],
            'date, month first'           => ['Due 3/25/2024', 'Due 03/25/2024', 'date', ['03/25/2024']],
            'date, two digits as found'   => ['Le 5-1-87', 'Le 5-1-87', 'date', ['5-1-87']],
            'range of dates'              => ['Du 1/2/2024-15/3/2024', 'Du 01/02/2024-15/03/2024', 'date', ['01/02/2024', '15/03/2024']],
            'range of dates, dots'        => ['Vom 01.02.2024-05.02.2024.', 'Vom 01/02/2024-05/02/2024.', 'date', ['01/02/2024', '05/02/2024']],
            'range, two-digit years'      => ['Du 01/02/24-05/02/24', 'Du 01/02/24-05/02/24', 'date', ['01/02/24', '05/02/24']],
            'reference is no range'       => ['Réf 1234-12-03-2024-7 et 01/02/2024/05', 'Réf 1234-12-03-2024-7 et 01/02/2024/05', 'date', []],
            'version is not a date'       => ['PHP 8.2.12', 'PHP 8.2.12', 'date', []],
            'phone, dots'                 => ['Tél : 01.23.45.67.89', 'Tél : 01.23.45.67.89', 'phone', ['01.23.45.67.89']],
            'phone, spaces'               => ['Tél : 01 23 45 67 89', 'Tél : 01 23 45 67 89', 'phone', ['01 23 45 67 89']],
            'phone, international'        => ["Call +33\u{A0}1 23 45 67 89 now", 'Call +33 1 23 45 67 89 now', 'phone', ['+33 1 23 45 67 89']],
            'phone, area code'            => ['Call (555) 123-4567', 'Call (555) 123-4567', 'phone', ['(555) 123-4567']],
            'phone, country code alone'   => ['+33  1  23 45  67 89', '+33  1  23 45  67 89', 'phone', []],
            'phones, two columns'         => ['01 23 45 67 89  01 23 45 67 90', '01 23 45 67 89  01 23 45 67 90', 'phone', ['01 23 45 67 89', '01 23 45 67 90']],
            'phone, too many digits'      => ['+33 1234 5678 9012 3456', '+33 1234 5678 9012 3456', 'phone', []],
            'amounts are not phones'      => ['1500 2500 3500', '1500 2500 3500', 'phone', []],
            'IBAN'                        => ['IBAN FR76 3000 6000 0112 3456 7890 189.', 'IBAN FR7630006000011234567890189.', 'iban', ['FR7630006000011234567890189']],
            'IBAN, hyphens'               => ['DE89-3704-0044-0532-0130-00', 'DE89370400440532013000', 'iban', ['DE89370400440532013000']],
            'IBAN followed by BIC'        => ['IBAN FR76 3000 6000 0112 3456 7890 189 BIC SOGEFRPP', 'IBAN FR7630006000011234567890189 BIC SOGEFRPP', 'iban', ['FR7630006000011234567890189']],
            'IBAN followed by a code'     => ['DE89 3704 0044 0532 0130 00 BIC COBADEFF', 'DE89370400440532013000 BIC COBADEFF', 'iban', ['DE89370400440532013000']],
            'IBAN is not a phone'         => ['IBAN FR76 3000 6000 0112 3456 7890 189', 'IBAN FR7630006000011234567890189', 'phone', []],
            'SIRET'                       => ['SIRET 732-829-320-00074', 'SIRET 732 829 320 00074', 'siret', ['732 829 320 00074']],
            'amounts'                     => [
                "Total 1 250,00 €\nAcompte 300 $ et 99,90 £.\nSolde 950,00 EUR, soit 1250,00 €/mois",
                "Total 1 250,00 €\nAcompte 300 $ et 99,90 £.\nSolde 950,00 EUR, soit 1250,00 €/mois",
                'amount',
                ['1 250,00 €', '300 $', '99,90 £', '950,00 EUR', '1250,00 €'],
            ],
            'amount needs a whole code'   => ['12 dauphins et 3 europe', '12 dauphins et 3 europe', 'amount', []],
        ];
    }

    /** @param list<string> $values */
    #[DataProvider('entities')]
    public function test_entities(string $text, string $expectedText, string $type, array $values): void
    {
        [$processed, $entities] = $this->process($text);

        $this->assertSame($expectedText, $processed);
        $found = array_filter(array_map(Cast::asMap(...), $entities), fn (array $entity): bool => $entity['type'] === $type);
        $this->assertSame($values, array_column($found, 'value'));
    }

    public function test_raw_text_of_an_iban_stops_where_the_iban_does(): void
    {
        $this->assertSame(
            [['type' => 'iban', 'raw' => 'DE89 3704 0044 0532 0130 00', 'value' => 'DE89370400440532013000']],
            $this->process('IBAN DE89 3704 0044 0532 0130 00 BIC COBADEFF')[1],
        );
    }

    public function test_custom_rules_run_after_the_built_in_ones(): void
    {
        $context = [];
        $validator = new PatternValidator([[
            'name' => 'order', 'pattern' => '/CMD-(\d+)/', 'type' => 'order', 'normalizer' => fn (array $m): string => "#{$m[1]}",
        ]]);

        $this->assertSame('Order #42', $validator->process('Order CMD-42', $context));
        $this->assertSame([['type' => 'order', 'raw' => 'CMD-42', 'value' => '#42']], $context['entities']);
    }

    public function test_pipeline_gives_access_to_the_entities_it_found(): void
    {
        $pipeline = (new PostProcessingPipeline())->addLayer(new PatternValidator());
        $this->assertSame([], $pipeline->getContext());

        $pipeline->process('Fait le 3/4/2024', ['language' => 'fra']);
        $this->assertSame(
            ['language' => 'fra', 'entities' => [['type' => 'date', 'raw' => '3/4/2024', 'value' => '03/04/2024']]],
            $pipeline->getContext(),
        );

        $pipeline->process('rien');
        $this->assertSame(['entities' => []], $pipeline->getContext());
    }

    /** @return array{string, list<mixed>} */
    private function process(string $text): array
    {
        $context = [];
        $processed = (new PatternValidator())->process($text, $context);

        return [$processed, Cast::asList($context['entities'] ?? null)];
    }
}
