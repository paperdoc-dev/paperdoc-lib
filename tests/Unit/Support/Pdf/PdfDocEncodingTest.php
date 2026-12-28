<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\PdfDocEncoding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PdfDocEncodingTest extends TestCase
{
    public function test_typographic_characters_have_their_own_codes(): void
    {
        $this->assertSame("L\x90\xE9t\xE9 \x84 5 \xA0 \x83", PdfDocEncoding::encode('L’été — 5 € …'));
        $this->assertSame("\x8Dquote\x8E \x85 \x9Cuvre", PdfDocEncoding::encode('“quote” – œuvre'));
        $this->assertSame("line\nnext\ttab", PdfDocEncoding::encode("line\nnext\ttab"));
    }

    /**
     * A no-break space cannot be written: its code is the euro sign's.
     */
    public function test_text_outside_the_encoding_is_refused(): void
    {
        $this->assertNull(PdfDocEncoding::encode('Κεφάλαιο'));
        $this->assertNull(PdfDocEncoding::encode("5\u{A0}"));
        $this->assertNull(PdfDocEncoding::encode("co\u{AD}op"));
        $this->assertNull(PdfDocEncoding::encode("\x01"));
        $this->assertNull(PdfDocEncoding::encode("caf\xE9"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textStrings(): iterable
    {
        yield 'ASCII' => ['Report', 'Report'];
        yield 'empty' => ['', ''];
        yield 'Latin' => ['Été', "\xC9t\xE9"];
        yield 'Greek' => ['Κε', "\xFE\xFF\x03\x9A\x03\xB5"];
        yield 'emoji (surrogate pair)' => ['📄', "\xFE\xFF\xD8\x3D\xDC\xC4"];
        // The codes 0x18–0x1F and 0x80–0xA0 mean something else in
        // Windows-1252: characters that need them are not written there.
        yield 'em dash' => ['a—é', "\xFE\xFF\x00\x61\x20\x14\x00\xE9"];
        yield 'euro sign' => ['5€', "\xFE\xFF\x00\x35\x20\xAC"];
        yield 'spacing accent' => ['˘', "\xFE\xFF\x02\xD8"];
        yield 'last Latin letter' => ['ÿ ¡', "\xFF \xA1"];
        yield 'no-break space' => ["5\u{A0}€", "\xFE\xFF\x00\x35\x00\xA0\x20\xAC"];
        yield 'text that would read as a byte order mark' => ['þÿ', "\xFE\xFF\x00\xFE\x00\xFF"];
    }

    #[DataProvider('textStrings')]
    public function test_text_string_round_trip(string $text, string $bytes): void
    {
        $this->assertSame($bytes, PdfDocEncoding::textString($text));
        $this->assertSame($text, PdfDocEncoding::toUtf8($bytes));
    }

    public function test_every_code_decodes_to_the_character_that_encodes_to_it(): void
    {
        for ($code = 0x18; $code <= 0xFF; $code++) {
            $char = PdfDocEncoding::toUtf8('x' . chr($code));

            if (in_array($code, [0x7F, 0x9F, 0xAD], true)) {
                $this->assertSame("x\u{FFFD}", $char);

                continue;
            }

            $this->assertSame('x' . chr($code), PdfDocEncoding::encode($char), sprintf('code %02X', $code));
        }
    }

    public function test_utf8_text_strings_of_pdf_2_are_read(): void
    {
        $this->assertSame('Κε', PdfDocEncoding::toUtf8("\xEF\xBB\xBFΚε"));
    }

    public function test_invalid_utf8_is_scrubbed_not_dropped(): void
    {
        $this->assertSame('caf?', PdfDocEncoding::toUtf8(PdfDocEncoding::textString("caf\xE9")));
    }
}
