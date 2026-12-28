<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\PostProcessing\StructureDetector;
use Paperdoc\Support\Cast;

class StructureDetectorTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function bodyLines(): array
    {
        return [
            'Arabic'                    => ['شكرا لتعاملكم معنا'],
            'Hebrew'                    => ['תודה שקניתם אצלנו'],
            'Chinese'                   => ['感谢您的 光临惠顾'],
            'Hindi'                     => ['कुल देय राशि का भुगतान'],
            'Thai'                      => ['ขอบคุณ ที่ใช้บริการ'],
            'Arabic with a Latin name'  => ['يرجى الدفع عن طريق SEPA خلال المدة المحددة'],
            'lower case'                => ['thank you for your purchase'],
            'mixed case'                => ['Conditions de PAIEMENT'],
            'single capitalised word'   => ['FACTURE'],
        ];
    }

    #[DataProvider('bodyLines')]
    public function test_body_line_is_not_a_heading(string $line): void
    {
        $context = [];

        $this->assertSame($line, (new StructureDetector())->process($line, $context));
        $this->assertSame([['type' => 'paragraph', 'lines' => [$line]]], $context['structure']);
    }

    /** @return array<string, array{string, string, int}> */
    public static function headings(): array
    {
        return [
            'Latin'    => ['TERMS AND CONDITIONS', '## Terms and Conditions', 2],
            'accents'  => ['CONDITIONS GÉNÉRALES', '## Conditions Générales', 2],
            'Cyrillic' => ['ОБЩИЕ УСЛОВИЯ', '## Общие Условия', 2],
            'longer'   => ['CONDITIONS APPLICABLES AUX PARTICULIERS', '### Conditions Applicables aux Particuliers', 3],
        ];
    }

    #[DataProvider('headings')]
    public function test_line_in_capitals_is_a_heading(string $line, string $markdown, int $level): void
    {
        $context = [];
        $output = (new StructureDetector())->process($line, $context);

        $this->assertSame([['type' => 'heading', 'lines' => [$line], 'level' => $level]], $context['structure']);
        $this->assertSame($markdown, $output);
    }

    public function test_text_is_untouched_without_markdown(): void
    {
        $context = [];
        $text = "TERMS AND CONDITIONS\n- first item\n- second item";

        $this->assertSame($text, (new StructureDetector(60, false))->process($text, $context));
        $this->assertSame(['heading', 'list'], array_column(Cast::asList($context['structure'] ?? null), 'type'));
    }
}
