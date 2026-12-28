<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

/**
 * PDFDocEncoding, the single-byte encoding of PDF *text strings*
 * (ISO 32000-1 §7.9.2.2 and annex D.2): document information entries,
 * bookmark titles, and the passwords of the RC4 security handlers.
 *
 * It is not Windows-1252: both agree on ASCII and on U+00A1–U+00FF, but
 * 0x80–0xA0 hold a different set of typographic characters (the em dash
 * is 0x84 here and 0x97 in Windows-1252), so text written with one and
 * read with the other shows the wrong quotes, dashes and euro sign.
 *
 * @internal
 */
final class PdfDocEncoding
{
    /**
     * Code points that do not sit at their own value. U+00A0 and U+00AD
     * have no code at all: 0xA0 is the euro sign and 0xAD is undefined.
     */
    private const SPECIALS = [
        0x02D8 => 0x18, 0x02C7 => 0x19, 0x02C6 => 0x1A, 0x02D9 => 0x1B,
        0x02DD => 0x1C, 0x02DB => 0x1D, 0x02DA => 0x1E, 0x02DC => 0x1F,
        0x2022 => 0x80, 0x2020 => 0x81, 0x2021 => 0x82, 0x2026 => 0x83,
        0x2014 => 0x84, 0x2013 => 0x85, 0x0192 => 0x86, 0x2044 => 0x87,
        0x2039 => 0x88, 0x203A => 0x89, 0x2212 => 0x8A, 0x2030 => 0x8B,
        0x201E => 0x8C, 0x201C => 0x8D, 0x201D => 0x8E, 0x2018 => 0x8F,
        0x2019 => 0x90, 0x201A => 0x91, 0x2122 => 0x92, 0xFB01 => 0x93,
        0xFB02 => 0x94, 0x0141 => 0x95, 0x0152 => 0x96, 0x0160 => 0x97,
        0x0178 => 0x98, 0x017D => 0x99, 0x0131 => 0x9A, 0x0142 => 0x9B,
        0x0153 => 0x9C, 0x0161 => 0x9D, 0x017E => 0x9E, 0x20AC => 0xA0,
    ];

    /**
     * The UTF-8 text as PDFDocEncoding bytes.
     *
     * @return string|null null when the text is not valid UTF-8 or holds
     *                     a character the encoding does not have
     */
    public static function encode(string $text): ?string
    {
        if (preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $text) !== 1) {
            return $text;
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        $bytes = '';

        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $codepoint = mb_ord($char, 'UTF-8');

            if (isset(self::SPECIALS[$codepoint])) {
                $bytes .= chr(self::SPECIALS[$codepoint]);

                continue;
            }

            $direct = $codepoint === 0x09 || $codepoint === 0x0A || $codepoint === 0x0D
                || ($codepoint >= 0x20 && $codepoint <= 0x7E)
                || ($codepoint >= 0xA1 && $codepoint <= 0xFF && $codepoint !== 0xAD);

            if (! $direct) {
                return null;
            }

            $bytes .= chr($codepoint & 0xFF);
        }

        return $bytes;
    }

    /**
     * The bytes of a PDF text string for the UTF-8 text: one byte per
     * character when that cannot be misread, UTF-16BE behind its byte
     * order mark otherwise (any script).
     */
    public static function textString(string $text): string
    {
        $bytes = self::encode($text);

        // Many extractors take a single-byte string for Windows-1252, this
        // library's parser included. The two encodings part in 18–1F and
        // 80–A0, where a dash would come back as another character. UTF-16
        // leaves nothing to guess.
        $ambiguous = $bytes === null || preg_match('/[\x18-\x1F\x80-\xA0]/', $bytes) === 1
            // A reader takes a leading FE FF (þÿ) for the UTF-16 byte order
            // mark, and a PDF 2.0 reader EF BB BF (ï»¿) for the UTF-8 one.
            || str_starts_with($bytes, "\xFE\xFF") || str_starts_with($bytes, "\xEF\xBB\xBF");

        return $ambiguous
            ? "\xFE\xFF" . mb_convert_encoding(mb_scrub($text, 'UTF-8'), 'UTF-16BE', 'UTF-8')
            : $bytes;
    }

    /**
     * The UTF-8 text of a PDF text string: the reverse of textString().
     * `$bytes` is the string value, escape sequences already resolved.
     */
    public static function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return mb_scrub(substr($bytes, 3), 'UTF-8');
        }

        $specials = array_flip(self::SPECIALS);
        $text = '';

        foreach (str_split($bytes) as $byte) {
            $code = ord($byte);
            // Codes the encoding leaves undefined.
            $undefined = $code === 0x7F || $code === 0x9F || $code === 0xAD;

            $text .= (string) mb_chr($undefined ? 0xFFFD : ($specials[$code] ?? $code), 'UTF-8');
        }

        return $text;
    }
}
