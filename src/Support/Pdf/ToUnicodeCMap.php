<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

/**
 * ToUnicode CMap of a font (ISO 32000-1 §9.10.3): character code → text.
 *
 * Ranges are kept as ranges and resolved one code at a time. Producers
 * declare far more codes than they use — mPDF, Dompdf and TCPDF write
 * `<0000> <FFFF> <0000>` for every font face, a damaged digit makes it
 * billions of codes — so expanding them costs memory the text never needs.
 *
 * Codes are identified by their value, not by the number of digits they
 * are written with: gropdf spells the one-byte codes of its Type 1 fonts
 * `<008b>`. How many bytes of a string make one code is a property of the
 * font ({@see codeLengths()} and {@see codeLengthAt()} only help to find it
 * for composite fonts).
 *
 * @internal
 */
final class ToUnicodeCMap
{
    /**
     * Entries kept at most, twice the number of two-byte codes: a CMap that
     * goes past it repeats itself.
     */
    public const MAX_ENTRIES = 0x20000;

    /** A destination string holds up to 512 bytes (§9.10.3). */
    private const MAX_DESTINATION_DIGITS = 1024;

    private const MAX_CODESPACE_RANGES = 256;

    /**
     * Ranges looked at for one code. They are not supposed to overlap; when
     * they do, the nearest ones are tried and the search stays short.
     */
    private const MAX_OVERLAP = 16;

    private int $entries = 0;

    /** @var array<int, string> code → text, the ranges already resolved included */
    private array $chars = [];

    /**
     * Sorted by first code.
     *
     * @var list<array{0: int, 1: int, 2: string, 3: int}> [first code, last code, leading UTF-16BE bytes, last UTF-16 unit]
     */
    private array $ranges = [];

    /** @var list<array{0: string, 1: string}> bounds of the codespace ranges, as bytes */
    private array $codespaces = [];

    /** @var array<int, true> lengths, in bytes, the codes are written with */
    private array $lengths = [];

    private function __construct(private readonly int $maxEntries)
    {
    }

    /**
     * @param  int $maxEntries entries read before the rest is left out
     * @return self|null null when the stream maps no code at all
     */
    public static function parse(string $stream, int $maxEntries = self::MAX_ENTRIES): ?self
    {
        $cmap = new self($maxEntries);

        foreach (self::blocks($stream, 'codespacerange') as $block) {
            $cmap->readCodespaces($block);
        }

        foreach (self::blocks($stream, 'bfchar') as $block) {
            $cmap->readChars($block);
        }

        foreach (self::blocks($stream, 'bfrange') as $block) {
            $cmap->readRanges($block);
        }

        // A stable sort: of two ranges starting at the same code, the one
        // written last comes last and is the first to be tried.
        usort($cmap->ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $cmap->chars === [] && $cmap->ranges === [] ? null : $cmap;
    }

    /**
     * Text of a character code, null when the CMap does not mention it.
     */
    public function text(int $code): ?string
    {
        if (isset($this->chars[$code])) {
            return $this->chars[$code];
        }

        // Last range starting at or before the code.
        $low = 0;
        $high = count($this->ranges) - 1;

        while ($low <= $high) {
            $middle = ($low + $high) >> 1;

            if ($this->ranges[$middle][0] <= $code) {
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        for ($i = $high; $i >= 0 && $i > $high - self::MAX_OVERLAP; $i--) {
            [$first, $last, $prefix, $unit] = $this->ranges[$i];

            if ($code <= $last) {
                return $this->chars[$code] = $prefix === ''
                    ? self::char($unit + $code - $first)
                    : self::utf16($prefix . pack('n', ($unit + $code - $first) & 0xFFFF));
            }
        }

        return null;
    }

    /**
     * Entries read, whether or not they could be used.
     */
    public function entryCount(): int
    {
        return $this->entries;
    }

    /**
     * @return list<int> the lengths, in bytes, its codes are written with
     */
    public function codeLengths(): array
    {
        return array_keys($this->lengths);
    }

    /**
     * Lengths, in bytes, of the codes a CMap declares. Works on any CMap:
     * the /Encoding of a composite font has codespace ranges too.
     *
     * @return list<int>
     */
    public static function codespaceLengths(string $stream): array
    {
        $cmap = new self(0);

        foreach (self::blocks($stream, 'codespacerange') as $block) {
            $cmap->readCodespaces($block);
        }

        return array_values(array_unique(array_map(static fn (array $range): int => strlen($range[0]), $cmap->codespaces)));
    }

    /**
     * Whether the CMap declares codes of several lengths, told apart by
     * their first byte as in Shift-JIS. Ranges that overlap say nothing.
     */
    public function hasMixedCodespaces(): bool
    {
        $lengths = [];

        foreach ($this->codespaces as [$low, $high]) {
            for ($byte = ord($low[0]); $byte <= ord($high[0]); $byte++) {
                if (($lengths[$byte] ??= strlen($low)) !== strlen($low)) {
                    return false;
                }
            }
        }

        return count(array_unique($lengths)) > 1;
    }

    /**
     * Length of the code found at $offset by the codespace ranges, null
     * when none matches.
     */
    public function codeLengthAt(string $bytes, int $offset): ?int
    {
        foreach ($this->codespaces as [$low, $high]) {
            $length = strlen($low);

            // Each byte has to lie between the bytes of the bounds, not
            // just the code as a whole (§9.7.6.2).
            for ($i = 0; $i < $length; $i++) {
                $byte = $bytes[$offset + $i] ?? '';

                if ($byte === '' || $byte < $low[$i] || $byte > $high[$i]) {
                    continue 2;
                }
            }

            return $length;
        }

        return null;
    }

    /**
     * Content of the `beginX … endX` blocks. Whitespace is free in a CMap:
     * the whole file may be written on one line.
     *
     * @return \Generator<int, string>
     */
    private static function blocks(string $stream, string $kind): \Generator
    {
        $open = 'begin' . $kind;
        $position = 0;

        while (($start = strpos($stream, $open, $position)) !== false) {
            $start += strlen($open);
            $end = strpos($stream, 'end' . $kind, $start);

            if ($end === false) {
                return;
            }

            yield substr($stream, $start, $end - $start);

            $position = $end;
        }
    }

    private function readCodespaces(string $block): void
    {
        $position = 0;

        while (count($this->codespaces) < self::MAX_CODESPACE_RANGES
            && preg_match('/<([0-9A-Fa-f\s]+)>\s*<([0-9A-Fa-f\s]+)>/', $block, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
            $position = $m[0][1] + strlen($m[0][0]);
            $low = self::digits($m[1][0]);
            $high = self::digits($m[2][0]);

            if (strlen($low) === strlen($high) && strlen($low) <= 8 && strlen($low) % 2 === 0 && $low !== '') {
                $this->codespaces[] = [(string) hex2bin($low), (string) hex2bin($high)];
            }
        }
    }

    private function readChars(string $block): void
    {
        $position = 0;

        while ($this->entries < $this->maxEntries
            && preg_match('/<([0-9A-Fa-f\s]+)>\s*<([0-9A-Fa-f\s]*)>/', $block, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
            $position = $m[0][1] + strlen($m[0][0]);
            $this->entries++;
            $code = $this->code($m[1][0]);

            if ($code !== null) {
                $this->chars[$code] = self::destination($m[2][0]);
            }
        }
    }

    private function readRanges(string $block): void
    {
        $position = 0;
        $pattern = '/<([0-9A-Fa-f\s]+)>\s*<([0-9A-Fa-f\s]+)>\s*(<[0-9A-Fa-f\s]*>|\[)/';

        while ($this->entries < $this->maxEntries
            && preg_match($pattern, $block, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
            $position = $m[0][1] + strlen($m[0][0]);
            $this->entries++;
            $first = $this->code($m[1][0]);
            $last = $this->code($m[2][0]);

            if ($m[3][0] === '[') {
                // <first> <last> [<text> <text> …]: one text per code
                $end = strpos($block, ']', $position);
                $end = $end === false ? strlen($block) : $end;

                if ($first !== null && $last !== null) {
                    $this->readList(substr($block, $position, $end - $position), $first, $last);
                }

                $position = $end;

                continue;
            }

            if ($first === null || $last === null || $last < $first) {
                continue;
            }

            // Only the end of the destination string is incremented, so
            // everything before its last UTF-16 unit is a constant.
            $digits = self::evenDigits(trim($m[3][0], '<>'));

            if (strlen($digits) <= self::MAX_DESTINATION_DIGITS) {
                $prefix = strlen($digits) > 4 ? substr($digits, 0, -4) : '';
                $this->ranges[] = [$first, $last, (string) hex2bin($prefix), (int) hexdec(substr($digits, -4))];
            }
        }
    }

    private function readList(string $list, int $first, int $last): void
    {
        $position = 0;

        for ($code = $first; $code <= $last && $this->entries < $this->maxEntries; $code++) {
            if (preg_match('/<([0-9A-Fa-f\s]*)>/', $list, $m, PREG_OFFSET_CAPTURE, $position) !== 1) {
                return;
            }

            $position = $m[0][1] + strlen($m[0][0]);
            $this->entries++;
            $this->chars[$code] = self::destination($m[1][0]);
        }
    }

    /**
     * Value of a character code, null when it is longer than the four
     * bytes a code can have.
     */
    private function code(string $hex): ?int
    {
        $digits = self::digits($hex);

        if ($digits === '' || strlen($digits) > 8) {
            return null;
        }

        $this->lengths[(strlen($digits) + 1) >> 1] = true;

        return (int) hexdec($digits);
    }

    private static function digits(string $hex): string
    {
        return ctype_xdigit($hex) ? $hex : (preg_replace('/\s+/', '', $hex) ?? '');
    }

    /**
     * Text of a destination string: UTF-16BE, or the code point itself when
     * it has at most four digits — `<41>` is a common way to write "A".
     */
    private static function destination(string $hex): string
    {
        $digits = self::evenDigits($hex);

        if (strlen($digits) <= 4) {
            return self::char((int) hexdec($digits));
        }

        return strlen($digits) <= self::MAX_DESTINATION_DIGITS ? self::utf16((string) hex2bin($digits)) : '';
    }

    /**
     * Digits of a destination string. In one that is longer than a single
     * code unit, a final digit left alone stands for a trailing 0
     * (§7.3.4.3).
     */
    private static function evenDigits(string $hex): string
    {
        $digits = self::digits($hex);

        return strlen($digits) > 4 && strlen($digits) % 2 !== 0 ? $digits . '0' : $digits;
    }

    private static function utf16(string $bytes): string
    {
        return str_replace("\0", '', mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'));
    }

    /**
     * mb_chr() returns false — not a string — for surrogates (U+D800–DFFF)
     * and for anything past U+10FFFF: identity CMaps span the surrogates.
     */
    private static function char(int $codePoint): string
    {
        if ($codePoint <= 0 || ($codePoint & 0xFFFE) === 0xFFFE) {
            return '';
        }

        $char = $codePoint <= 0x10FFFF ? mb_chr($codePoint, 'UTF-8') : false;

        return $char === false ? '' : $char;
    }
}
