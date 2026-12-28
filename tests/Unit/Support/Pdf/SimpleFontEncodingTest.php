<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\SimpleFontEncoding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tables of ISO 32000-1 Annex D and names of the Adobe Glyph List.
 */
class SimpleFontEncodingTest extends TestCase
{
    #[DataProvider('codes')]
    public function test_named_encodings(string $encoding, int $code, ?string $expected): void
    {
        $this->assertSame($expected, SimpleFontEncoding::table($encoding)[$code] ?? null);
    }

    /**
     * @return array<string, array{string, int, string|null}>
     */
    public static function codes(): array
    {
        return [
            'WinAnsi letter' => ['WinAnsiEncoding', 0x41, 'A'],
            'WinAnsi euro' => ['WinAnsiEncoding', 0x80, '€'],
            'WinAnsi straight quote' => ['WinAnsiEncoding', 0x27, "'"],
            'MacRoman e acute' => ['MacRomanEncoding', 0x8E, 'é'],
            'MacRoman ligature as letters' => ['MacRomanEncoding', 0xDE, 'fi'],
            'Standard curly quote' => ['StandardEncoding', 0x27, '’'],
            'Standard ligature as letters' => ['StandardEncoding', 0xAE, 'fi'],
            'Standard undefined code' => ['StandardEncoding', 0x80, null],
            'Symbol alpha' => ['Symbol', 0x61, 'α'],
            'ZapfDingbats check mark' => ['ZapfDingbats', 0x34, '✔'],
        ];
    }

    public function test_unknown_encoding(): void
    {
        $this->assertNull(SimpleFontEncoding::table('Identity-H'));
    }

    #[DataProvider('names')]
    public function test_glyph_names(string $name, ?string $expected): void
    {
        $this->assertSame($expected, SimpleFontEncoding::glyphText($name));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function names(): array
    {
        return [
            'letter' => ['A', 'A'],
            'accented letter' => ['eacute', 'é'],
            'digit' => ['seven', '7'],
            'ligature' => ['ffi', 'ffi'],
            'composed name' => ['f_f_i', 'ffi'],
            'variant suffix' => ['a.sc', 'a'],
            'uni name' => ['uni20AC', '€'],
            'uni name of several characters' => ['uni00660069', 'fi'],
            'u name' => ['u1F600', "\u{1F600}"],
            'glyph number' => ['g123', null],
            'notdef' => ['.notdef', null],
            'empty' => ['', null],
        ];
    }
}
