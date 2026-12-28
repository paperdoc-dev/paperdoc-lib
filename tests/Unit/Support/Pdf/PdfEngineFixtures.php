<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

/**
 * Building blocks shared by the PdfEngine*Test classes: fonts built in
 * memory (the library ships none and a test must not depend on what the
 * machine has installed), and a reader that takes a generated PDF apart
 * the way a viewer does — cross-reference table, /Length, and its own
 * implementation of the standard security handler.
 */
final class PdfEngineFixtures
{
    private const PASSWORD_PADDING = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08"
        . "\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    /** 8 × 8 baseline JPEG, three components (JFIF). */
    public const JPEG_RGB = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAA0JCgsKCA0LCgsODg0PEyAVExISEyccHhcgLikxMC4pLSwzOko+MzZGNywtQFdBRkxOUlNSMj5aYVpQYEpRUk//2wBDAQ4ODhMREyYVFSZPNS01T09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT0//wAARCAAIAAgDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAABQb/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCEAOWL/9k=';

    /** 8 × 8 baseline JPEG, one component (greyscale). */
    public const JPEG_GRAY = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAA0JCgsKCA0LCgsODg0PEyAVExISEyccHhcgLikxMC4pLSwzOko+MzZGNywtQFdBRkxOUlNSMj5aYVpQYEpRUk//wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAABP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8Ae//Z';

    /** 8 × 8 baseline JPEG, four components (CMYK, Adobe APP14 marker). */
    public const JPEG_CMYK = '/9j/7gAOQWRvYmUAZAAAAAAA/9sAQwANCQoLCggNCwoLDg4NDxMgFRMSEhMnHB4XIC4pMTAuKS0sMzpKPjM2RjcsLUBXQUZMTlJTUjI+WmFaUGBKUVJP/8AAFAgACAAIBEMRAE0RAFkRAEsRAP/EABUAAQEAAAAAAAAAAAAAAAAAAAYH/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAA4EQwBNAFkASwAAPwCnCQkoT//Z';

    /** 16 × 16 progressive JPEG, three components. */
    public const JPEG_PROGRESSIVE = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAA0JCgsKCA0LCgsODg0PEyAVExISEyccHhcgLikxMC4pLSwzOko+MzZGNywtQFdBRkxOUlNSMj5aYVpQYEpRUk//2wBDAQ4ODhMREyYVFSZPNS01T09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT0//wgARCAAQABADASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAT/xAAUAQEAAAAAAAAAAAAAAAAAAAAF/9oADAMBAAIQAxAAAAGUIm//xAAUEAEAAAAAAAAAAAAAAAAAAAAg/9oACAEBAAEFAh//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/AX//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/AX//xAAUEAEAAAAAAAAAAAAAAAAAAAAg/9oACAEBAAY/Ah//xAAUEAEAAAAAAAAAAAAAAAAAAAAg/9oACAEBAAE/IR//2gAMAwEAAgADAAAAEAf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EH//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EH//xAAUEAEAAAAAAAAAAAAAAAAAAAAg/9oACAEBAAE/EB//2Q==';

    /** 8 × 8 pixels of (220, 0, 0), arithmetic-coded (frame marker C9). */
    public const JPEG_ARITHMETIC = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/yQARCAAIAAgDASIAAhEBAxEB/8wACgAQEAUBEBEF/9oADAMBAAIRAxEAPwD/AN2bD2gNx1D/2Q==';

    /** 8 × 8 pixels of (220, 0, 0), RGB samples: components R, G, B and no JFIF or Adobe segment. */
    public const JPEG_RGB_SAMPLES = '/9j/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/wAARCAAIAAgDUhEARxEAQhEA/8QAFQABAQAAAAAAAAAAAAAAAAAACQj/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADANSAEcAQgAAPwC9RVCqf//Z';

    /**
     * The bytes of one of the JPEG_* constants.
     */
    public static function jpeg(string $base64): string
    {
        return (string) base64_decode($base64, true);
    }

    /* -------------------------------------------------------------
     | Fonts
     |------------------------------------------------------------- */

    /**
     * A minimal, valid TrueType font: one rectangular glyph per entry.
     * Glyph 0 must be .notdef.
     *
     * @param list<array{cps?: list<int>, adv?: int, outline?: bool}> $glyphs
     * @param array{psName?: string, cff?: string} $options `cff` turns the file into an
     *        OpenType/CFF flavoured one (the library never parses the CFF table itself)
     */
    public static function font(array $glyphs, array $options = []): string
    {
        $glyf = '';
        $loca = pack('N', 0);
        $hmtx = '';
        $map = [];

        foreach ($glyphs as $gid => $glyph) {
            $advance = $glyph['adv'] ?? 600;
            $outline = $glyph['outline'] ?? true;

            if ($outline) {
                $width = max(50, $advance - 100);
                $data = pack('n', 1)
                    . pack('n4', 50, 0, 50 + $width, 700)
                    . pack('n', 3)
                    . pack('n', 0)
                    . str_repeat("\x01", 4)
                    . pack('n4', 50, 0, $width, 0)
                    . pack('n4', 0, 700, 0, 0xFFFF & -700);
                $glyf .= $data . str_repeat("\x00", (4 - strlen($data) % 4) % 4);
            }

            $loca .= pack('N', strlen($glyf));
            $hmtx .= pack('n2', $advance, $outline ? 50 : 0);

            foreach ($glyph['cps'] ?? [] as $codepoint) {
                $map[$codepoint] = $gid;
            }
        }

        ksort($map);
        $ends = $starts = $deltas = $rangeOffsets = '';

        foreach ($map as $codepoint => $gid) {
            $ends .= pack('n', $codepoint);
            $starts .= pack('n', $codepoint);
            $deltas .= pack('n', ($gid - $codepoint) & 0xFFFF);
            $rangeOffsets .= pack('n', 0);
        }

        $ends .= pack('n', 0xFFFF);
        $starts .= pack('n', 0xFFFF);
        $deltas .= pack('n', 1);
        $rangeOffsets .= pack('n', 0);

        $segments = count($map) + 1;
        $subtable = pack('n', 4) . pack('n', 16 + $segments * 8) . pack('n', 0)
            . pack('n', $segments * 2) . pack('n3', 0, 0, 0)
            . $ends . pack('n', 0) . $starts . $deltas . $rangeOffsets;
        $cmap = pack('n2', 0, 1) . pack('n2', 3, 1) . pack('N', 12) . $subtable;

        $count = count($glyphs);

        $head = pack('N', 0x00010000) . pack('N', 0x00010000) . pack('N', 0) . pack('N', 0x5F0F3CF5)
            . pack('n', 0x000B) . pack('n', 1000) . str_repeat("\x00", 16)
            . pack('n4', 0, 0, 1000, 800) . pack('n', 0) . pack('n', 8) . pack('n', 2)
            . pack('n', 1) . pack('n', 0);

        $hhea = pack('N', 0x00010000) . pack('n', 800) . pack('n', 0xFFFF & -200) . pack('n', 0)
            . pack('n', 1000) . pack('n3', 0, 0, 1000) . pack('n3', 1, 0, 0)
            . str_repeat("\x00", 8) . pack('n', 0) . pack('n', $count);

        $maxp = pack('N', 0x00010000) . pack('n', $count) . pack('n', 4) . pack('n', 1)
            . str_repeat("\x00", 4) . pack('n', 2) . str_repeat("\x00", 16);

        $psName = $options['psName'] ?? 'PaperdocTest';
        $name = pack('n3', 0, 1, 18) . pack('n6', 1, 0, 0, 6, strlen($psName), 0) . $psName;

        $tables = [
            'cmap' => $cmap, 'glyf' => $glyf, 'head' => $head, 'hhea' => $hhea,
            'hmtx' => $hmtx, 'loca' => $loca, 'maxp' => $maxp, 'name' => $name,
        ];

        if (isset($options['cff'])) {
            unset($tables['glyf'], $tables['loca']);
            $tables['CFF '] = $options['cff'];
        }

        ksort($tables);

        $offset = 12 + count($tables) * 16;
        $directory = '';
        $body = '';

        foreach ($tables as $tag => $data) {
            $directory .= $tag . pack('N', 0) . pack('N', $offset) . pack('N', strlen($data));
            $padded = $data . str_repeat("\x00", (4 - strlen($data) % 4) % 4);
            $body .= $padded;
            $offset += strlen($padded);
        }

        return (isset($options['cff']) ? 'OTTO' : pack('N', 0x00010000))
            . pack('n4', count($tables), 128, 3, 0) . $directory . $body;
    }

    /**
     * A font with one glyph per distinct character of `$text` (600 units
     * wide; the space is 250 wide and has no outline), plus extra glyphs.
     *
     * @param list<array{cps?: list<int>, adv?: int, outline?: bool}> $extraGlyphs
     * @param array{psName?: string, cff?: string} $options
     */
    public static function fontFor(string $text, array $extraGlyphs = [], array $options = []): string
    {
        $glyphs = [['adv' => 500]];

        foreach (array_unique(mb_str_split($text, 1, 'UTF-8')) as $char) {
            $codepoint = mb_ord($char, 'UTF-8');
            $glyphs[] = [
                'cps' => [$codepoint],
                'adv' => $codepoint === 0x20 ? 250 : 600,
                'outline' => $codepoint !== 0x20,
            ];
        }

        foreach ($extraGlyphs as $glyph) {
            $glyphs[] = $glyph;
        }

        return self::font($glyphs, $options);
    }

    /**
     * Wraps complete font files into a `ttcf` collection.
     *
     * @param list<string> $fonts
     */
    public static function collection(array $fonts): string
    {
        $cursor = 12 + count($fonts) * 4;
        $offsets = [];
        $bodies = [];

        foreach ($fonts as $font) {
            $tables = self::uint16($font, 4);
            $offsets[] = $cursor;

            for ($i = 0; $i < $tables; $i++) {
                $entry = 12 + $i * 16;
                $font = substr_replace($font, pack('N', self::uint32($font, $entry + 8) + $cursor), $entry + 8, 4);
            }

            $font .= str_repeat("\x00", (4 - strlen($font) % 4) % 4);
            $bodies[] = $font;
            $cursor += strlen($font);
        }

        return 'ttcf' . pack('N', 0x00010000) . pack('N', count($fonts))
            . implode('', array_map(static fn (int $offset): string => pack('N', $offset), $offsets))
            . implode('', $bodies);
    }

    /* -------------------------------------------------------------
     | Reading a PDF back
     |------------------------------------------------------------- */

    /**
     * The indirect objects of a PDF, located through its cross-reference
     * table (never by searching for `endobj`, which binary data may hold).
     *
     * @return array<int, string> object number => body, without `N 0 obj` / `endobj`
     */
    public static function objects(string $pdf): array
    {
        if (preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $m) !== 1) {
            throw new \RuntimeException('No startxref in the PDF.');
        }

        $xref = (int) $m[1];

        if (preg_match('/\Gxref\n0 (\d+)\n/', $pdf, $m, 0, $xref) !== 1) {
            throw new \RuntimeException('No cross-reference table at startxref.');
        }

        $count = (int) $m[1];
        $table = $xref + strlen($m[0]);
        $starts = [];

        for ($number = 0; $number < $count; $number++) {
            $entry = substr($pdf, $table + $number * 20, 20);

            if ($entry[17] === 'n') {
                $starts[$number] = (int) substr($entry, 0, 10);
            }
        }

        asort($starts);
        $numbers = array_keys($starts);
        $objects = [];

        foreach ($numbers as $index => $number) {
            $end = isset($numbers[$index + 1]) ? $starts[$numbers[$index + 1]] : $xref;
            $body = substr($pdf, $starts[$number], $end - $starts[$number]);
            $header = "{$number} 0 obj\n";

            if (! str_starts_with($body, $header) || ! str_ends_with($body, "\nendobj\n")) {
                throw new \RuntimeException("Object {$number} is not where the cross-reference table says.");
            }

            $objects[$number] = substr($body, strlen($header), -strlen("\nendobj\n"));
        }

        return $objects;
    }

    /**
     * The payload of a stream object, cut with its /Length as a reader
     * does; null when the object is not a stream.
     */
    public static function streamData(string $object): ?string
    {
        $start = strpos($object, ">>\nstream\n");

        if ($start === false || preg_match('/\/Length (\d+)/', substr($object, 0, $start), $m) !== 1) {
            return null;
        }

        $data = substr($object, $start + 10, (int) $m[1]);
        $rest = substr($object, $start + 10 + (int) $m[1]);

        if (preg_match('/^\r?\n?endstream$/', $rest) !== 1) {
            throw new \RuntimeException('/Length does not lead to the endstream keyword.');
        }

        return $data;
    }

    /**
     * The dictionary part of an object (everything before `stream`).
     */
    public static function dictionary(string $object): string
    {
        $start = strpos($object, ">>\nstream\n");

        return $start === false ? $object : substr($object, 0, $start + 2);
    }

    /**
     * The number of the first object whose dictionary matches.
     *
     * @param array<int, string> $objects
     */
    public static function find(array $objects, string $pattern): int
    {
        foreach ($objects as $number => $object) {
            if (preg_match($pattern, self::dictionary($object)) === 1) {
                return $number;
            }
        }

        throw new \RuntimeException("No object matches {$pattern}.");
    }

    /**
     * Every decoded page content stream of an unprotected PDF, joined.
     */
    public static function pageContent(string $pdf): string
    {
        $objects = self::objects($pdf);
        $content = '';

        foreach ($objects as $object) {
            if (preg_match('/\/Type \/Page\b.*?\/Contents (\d+) 0 R/s', self::dictionary($object), $m) !== 1) {
                continue;
            }

            $stream = $objects[(int) $m[1]];
            $data = (string) self::streamData($stream);

            if (str_contains(self::dictionary($stream), '/FlateDecode')) {
                $data = (string) gzuncompress($data);
            }

            $content .= $data;
        }

        return $content;
    }

    /**
     * The ToUnicode CMaps of an unprotected PDF, merged: character code
     * (four upper-case hexadecimal digits) => UTF-8 text.
     *
     * @return array<string, string>
     */
    public static function toUnicode(string $pdf): array
    {
        $map = [];

        foreach (self::objects($pdf) as $object) {
            $data = (string) self::streamData($object);

            preg_match_all('/beginbfchar\n(.*?)endbfchar/s', $data, $blocks);
            preg_match_all('/^<([0-9A-F]{4})> <([0-9A-F]+)>$/m', implode('', $blocks[1]), $entries, PREG_SET_ORDER);

            foreach ($entries as [, $code, $utf16]) {
                $map[$code] = mb_convert_encoding((string) hex2bin($utf16), 'UTF-8', 'UTF-16BE');
            }
        }

        return $map;
    }

    /* -------------------------------------------------------------
     | Standard security handler, reader side (revision 2, RC4 40 bits)
     |------------------------------------------------------------- */

    /**
     * The file key a reader derives from the password and from what the
     * FILE says (/O, /P, first /ID) — ISO 32000-1 algorithm 2 — or null
     * when the password is not the user password (algorithm 6: the key
     * must encrypt the padding string to /U).
     *
     * `$passwordBytes` are the bytes the reader feeds to the algorithm.
     */
    public static function readerKey(string $pdf, string $passwordBytes): ?string
    {
        [$ownerEntry, $userEntry, $permissions, $fileId] = self::encryption($pdf);

        $key = substr(md5(
            substr($passwordBytes . self::PASSWORD_PADDING, 0, 32) . $ownerEntry . pack('V', $permissions) . $fileId,
            true,
        ), 0, 5);

        return self::rc4($key, self::PASSWORD_PADDING) === $userEntry ? $key : null;
    }

    /**
     * The file key a reader derives when it tries the password as the
     * OWNER password (algorithm 7: it decrypts /O to the user password).
     */
    public static function readerKeyAsOwner(string $pdf, string $passwordBytes): ?string
    {
        $ownerKey = substr(md5(substr($passwordBytes . self::PASSWORD_PADDING, 0, 32), true), 0, 5);

        return self::readerKey($pdf, self::rc4($ownerKey, self::encryption($pdf)[0]));
    }

    /**
     * @return array{string, string, int, string} /O, /U, /P (unsigned) and the first /ID
     */
    private static function encryption(string $pdf): array
    {
        if (preg_match('/\/Encrypt (\d+) 0 R \/ID \[<([0-9a-f]+)>/i', $pdf, $trailer) !== 1) {
            throw new \RuntimeException('The trailer has no /Encrypt and /ID.');
        }

        $encrypt = self::objects($pdf)[(int) $trailer[1]];

        if (preg_match('/\/O <([0-9a-f]+)> \/U <([0-9a-f]+)> \/P (-?\d+)/i', $encrypt, $m) !== 1) {
            throw new \RuntimeException('Unexpected /Encrypt dictionary.');
        }

        return [
            (string) hex2bin($m[1]),
            (string) hex2bin($m[2]),
            (int) $m[3] & 0xFFFFFFFF,
            (string) hex2bin($trailer[2]),
        ];
    }

    /**
     * Decrypts a string or a stream payload of object `$number`
     * (algorithm 1: the key is extended with the object number).
     */
    public static function decrypt(string $key, int $number, string $bytes): string
    {
        $objectKey = substr(md5($key . substr(pack('V', $number), 0, 3) . "\x00\x00", true), 0, strlen($key) + 5);

        return self::rc4($objectKey, $bytes);
    }

    /**
     * The first hexadecimal string that follows `$name` in an object of
     * an encrypted PDF, decrypted.
     */
    public static function decryptedString(string $key, int $number, string $object, string $name): string
    {
        if (preg_match('/' . preg_quote($name, '/') . ' <([0-9a-f]*)>/i', $object, $m) !== 1) {
            throw new \RuntimeException("{$name} is not followed by a hexadecimal string in object {$number}.");
        }

        return self::decrypt($key, $number, (string) hex2bin($m[1]));
    }

    public static function rc4(string $key, string $data): string
    {
        $state = range(0, 255);
        $j = 0;
        $keyLength = strlen($key);

        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $state[$i] + ord($key[$i % $keyLength])) & 0xFF;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
        }

        $i = $j = 0;
        $out = '';

        for ($n = 0, $length = strlen($data); $n < $length; $n++) {
            $i = ($i + 1) & 0xFF;
            $j = ($j + $state[$i]) & 0xFF;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
            $out .= chr(ord($data[$n]) ^ $state[($state[$i] + $state[$j]) & 0xFF]);
        }

        return $out;
    }

    /* -------------------------------------------------------------
     | Internals
     |------------------------------------------------------------- */

    private static function uint16(string $data, int $offset): int
    {
        return (ord($data[$offset]) << 8) | ord($data[$offset + 1]);
    }

    private static function uint32(string $data, int $offset): int
    {
        return (self::uint16($data, $offset) << 16) | self::uint16($data, $offset + 2);
    }
}
