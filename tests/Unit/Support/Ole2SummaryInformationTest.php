<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Ole2\SummaryInformation;
use Paperdoc\Tests\Support\BuildsSummaryInformation;

class Ole2SummaryInformationTest extends TestCase
{
    use BuildsSummaryInformation;

    /**
     * @return iterable<string, array{int|null, string, string}>
     */
    public static function codePages(): iterable
    {
        yield 'Russian' => [1251, "\xCA\xE2\xE0\xF0\xF2\xE0\xEB", 'Квартал'];
        yield 'Japanese' => [932, "\x93\xFA\x96\x7B", '日本'];
        yield 'UTF-8 (stored as a negative VT_I2)' => [65001, 'Résumé 日本', 'Résumé 日本'];
        yield 'UTF-16' => [1200, mb_convert_encoding('Résumé 日本', 'UTF-16LE', 'UTF-8'), 'Résumé 日本'];
        yield 'Western' => [1252, "R\xE9sum\xE9 \x80", 'Résumé €'];
        yield 'Western declared, UTF-8 written' => [1252, 'Résumé', 'Résumé'];
        yield 'none declared, Western' => [null, "R\xE9sum\xE9", 'Résumé'];
        yield 'none declared, UTF-8' => [null, 'Résumé', 'Résumé'];
        yield 'unknown code page' => [4242, "R\xE9sum\xE9", 'Résumé'];
    }

    #[DataProvider('codePages')]
    public function test_byte_strings_are_decoded_with_the_declared_code_page(?int $codePage, string $bytes, string $text): void
    {
        $summary = SummaryInformation::fromStream(
            $this->buildSummaryInformation([2 => [30, "{$bytes}\0\0"]], $codePage),
        );

        $this->assertSame($text, $summary->text(SummaryInformation::TITLE));
    }

    #[RequiresPhpExtension('iconv')]
    public function test_code_pages_unknown_to_mbstring_go_through_iconv(): void
    {
        $summary = SummaryInformation::fromStream(
            $this->buildSummaryInformation([4 => [30, "\xC3\xE9\xFE\xF1\xE3\xEF\xF2\0"]], 1253),
        );

        $this->assertSame('Γιώργος', $summary->text(SummaryInformation::AUTHOR));
    }

    public function test_length_of_a_wide_string_counts_characters(): void
    {
        $summary = SummaryInformation::fromStream($this->buildSummaryInformation([
            2 => [31, mb_convert_encoding("Annual report 2024\0", 'UTF-16LE', 'UTF-8')],
            4 => [31, mb_convert_encoding("Анна 😀\0", 'UTF-16LE', 'UTF-8')],
        ], 1252));

        $this->assertSame('Annual report 2024', $summary->text(SummaryInformation::TITLE));
        $this->assertSame('Анна 😀', $summary->text(SummaryInformation::AUTHOR));
    }

    public function test_absent_empty_or_truncated_properties_are_null(): void
    {
        $stream = $this->buildSummaryInformation([2 => [30, "Title\0"], 4 => [30, "\0"], 6 => [3, pack('V', 7)]], 1252);
        $summary = SummaryInformation::fromStream($stream);

        $this->assertSame('Title', $summary->text(2));
        $this->assertNull($summary->text(4));
        $this->assertNull($summary->text(6), 'not a string');
        $this->assertNull($summary->text(5));

        for ($length = 0; $length < strlen($stream); $length++) {
            $title = SummaryInformation::fromStream(substr($stream, 0, $length))->text(2);

            $this->assertContains($title, [null, 'Title'], "stream cut at {$length}");
        }
    }
}
