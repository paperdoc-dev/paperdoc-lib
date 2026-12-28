<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Memory;

/**
 * Decodes the data of a PDF stream (ISO 32000-1 §7.4).
 *
 * Two promises hold whatever the file contains: what comes out never takes
 * more memory than there is — 1 KB of Flate data can stand for 1 MB — and
 * damaged data yields what can be read of it, up to the damage.
 *
 * Image compressions (DCT, JPX, CCITT, JBIG2) are left to the caller.
 *
 * @internal
 *
 * @phpstan-type Filter array{0: string, 1: array<string, string>}
 */
final class StreamFilters
{
    /** Largest decoded stream, whatever memory there is. */
    public const MAX_BYTES = 268_435_456;

    /** Undoing a filter needs the data twice for a moment, and reading it needs some more. */
    private const MEMORY_FACTOR = 3;

    /** Pseudo-filter: the predictor of the Flate or LZW filter before it. */
    public const PREDICTOR = 'Predictor';

    /** Abbreviations meant for inline images, seen elsewhere too. */
    private const ABBREVIATIONS = [
        'Fl' => 'FlateDecode',
        'LZW' => 'LZWDecode',
        'A85' => 'ASCII85Decode',
        'AHx' => 'ASCIIHexDecode',
        'RL' => 'RunLengthDecode',
        'DCT' => 'DCTDecode',
        'CCF' => 'CCITTFaxDecode',
    ];

    /**
     * The steps that undo the filters of a stream, in order.
     *
     * @param  list<string>                $names  as listed by /Filter
     * @param  list<array<string, string>> $params the /DecodeParms of each
     * @return list<Filter>
     */
    public static function chain(array $names, array $params): array
    {
        $filters = [];

        foreach ($names as $i => $name) {
            $name = self::ABBREVIATIONS[$name] ?? $name;
            $parameters = $params[$i] ?? [];
            $filters[] = [$name, $parameters];

            if (in_array($name, ['FlateDecode', 'LZWDecode'], true) && (int) ($parameters['Predictor'] ?? 1) > 1) {
                $filters[] = [self::PREDICTOR, $parameters];
            }
        }

        return $filters;
    }

    /**
     * Undoes the filters one after the other, up to the first one that is
     * not known here.
     *
     * @param  list<Filter> $filters
     * @param  int|null     $prefix  only this many bytes are needed: decoding stops there
     * @return array{0: string, 1: list<Filter>} [data, filters left to undo]
     *
     * @throws ParserException when the decoded data would not fit in memory
     */
    public static function decode(string $data, array $filters, ?int $prefix = null): array
    {
        while ($filters !== []) {
            [$name, $parameters] = $filters[0];
            // Only the last step may stop early: the others feed it.
            $wanted = count($filters) === 1 ? $prefix : null;

            $decoded = match ($name) {
                'FlateDecode' => self::inflate($data, $wanted),
                'LZWDecode' => self::lzw($data, (int) ($parameters['EarlyChange'] ?? 1), $wanted),
                'ASCII85Decode' => self::ascii85($data),
                'ASCIIHexDecode' => self::asciiHex($data),
                'RunLengthDecode' => self::runLength($data),
                self::PREDICTOR => self::unpredict($data, $parameters),
                default => null,
            };

            if ($decoded === null) {
                break;
            }

            $data = $decoded;
            array_shift($filters);
        }

        return [$data, $filters];
    }

    /**
     * Most bytes a decoded stream may take now.
     */
    public static function maxBytes(): int
    {
        $available = Memory::available();

        return $available === null
            ? self::MAX_BYTES
            : max(1, min(self::MAX_BYTES, intdiv($available, self::MEMORY_FACTOR)));
    }

    /**
     * @param int|null $wanted bytes needed, null for all of them
     */
    public static function inflate(string $data, ?int $wanted = null): string
    {
        $limit = self::maxBytes();

        // Deflate shrinks data 1032 times at most.
        if ($wanted === null || strlen($data) * 1032 <= $wanted) {
            $inflated = @gzuncompress($data, $limit);

            if ($inflated !== false) {
                return $inflated;
            }
        }

        // Damaged, longer than allowed, without its header, or only the
        // beginning is wanted: piece by piece, checksum left aside.
        $hasHeader = strlen($data) >= 2
            && (ord($data[0]) & 0x0F) === 8
            && ((ord($data[0]) << 8) | ord($data[1])) % 31 === 0;
        $body = $hasHeader ? substr($data, 2) : $data;
        [$text, $damage] = self::inflatePieces($body, $limit, $wanted);

        if ($damage !== null) {
            // Again, up to the very byte that is wrong.
            [$text] = self::inflatePieces($body, $limit, $wanted, $damage);
        }

        if ($text === '' && ! $hasHeader && preg_match('/^[\t\n\f\r\x20-\x7E]{20}/', $data) === 1) {
            // Declared as compressed, stored as plain text.
            return $data;
        }

        return $wanted === null || strlen($text) <= $wanted ? $text : substr($text, 0, $wanted);
    }

    /** Compressed bytes given at once: they yield 4 MB at most. */
    private const PIECE = 4096;

    /**
     * @param  int|null $careful from this byte on, one byte at a time
     * @return array{0: string, 1: int|null} [text, start of the piece that could not be read]
     */
    private static function inflatePieces(string $data, int $limit, ?int $wanted, ?int $careful = null): array
    {
        $context = inflate_init(ZLIB_ENCODING_RAW);
        $text = '';

        for ($at = 0, $length = strlen($data); $context !== false && $at < $length; $at += $size) {
            $size = $careful !== null && $at >= $careful ? 1 : self::PIECE;
            $piece = @inflate_add($context, substr($data, $at, $size), ZLIB_SYNC_FLUSH);

            if ($piece === false) {
                return [$text, $at];
            }

            $text .= $piece;

            if ($wanted !== null && strlen($text) >= $wanted) {
                break;
            }

            if (strlen($text) > $limit) {
                throw self::tooLarge($limit);
            }

            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }

        return [$text, null];
    }

    private static function lzw(string $data, int $earlyChange, ?int $wanted): string
    {
        $limit = self::maxBytes();
        $early = $earlyChange === 0 ? 0 : 1;
        $table = $initial = array_map('chr', range(0, 255));
        // 256 clears the table, 257 ends the data.
        $next = 258;
        $width = 9;
        $previous = null;
        $buffer = 0;
        $bits = 0;
        $text = '';

        for ($i = 0, $length = strlen($data); $i < $length; $i++) {
            $buffer = (($buffer << 8) | ord($data[$i])) & 0xFFFFFF;
            $bits += 8;

            if ($bits < $width) {
                continue;
            }

            $bits -= $width;
            $code = ($buffer >> $bits) & ((1 << $width) - 1);

            if ($code === 257) {
                break;
            }

            if ($code === 256) {
                $table = $initial;
                $next = 258;
                $width = 9;
                $previous = null;

                continue;
            }

            $entry = $table[$code] ?? ($previous !== null && $code === $next ? $previous . $previous[0] : null);

            if ($entry === null) {
                break;
            }

            $text .= $entry;

            if (strlen($text) > $limit) {
                throw self::tooLarge($limit);
            }

            if ($wanted !== null && strlen($text) >= $wanted) {
                break;
            }

            if ($previous !== null && $next < 4096) {
                $table[$next++] = $previous . $entry[0];
            }

            $width = match (true) {
                $next + $early >= 2048 => 12,
                $next + $early >= 1024 => 11,
                $next + $early >= 512 => 10,
                default => 9,
            };
            $previous = $entry;
        }

        return $text;
    }

    private static function ascii85(string $data): string
    {
        $end = strpos($data, '~>');
        $data = preg_replace('/\s+/', '', $end === false ? $data : substr($data, 0, $end)) ?? '';
        $text = '';

        // `z` stands for four zero bytes; it is never part of a group.
        foreach (explode('z', str_starts_with($data, '<~') ? substr($data, 2) : $data) as $i => $run) {
            if ($i > 0) {
                $text .= "\0\0\0\0";
            }

            for ($at = 0, $length = strlen($run); $at < $length; $at += 5) {
                $group = substr($run, $at, 5);
                $missing = 5 - strlen($group);
                $value = 0;

                foreach (str_split(str_pad($group, 5, 'u')) as $digit) {
                    $value = $value * 85 + max(0, min(84, ord($digit) - 33));
                }

                $text .= substr(pack('N', $value & 0xFFFFFFFF), 0, 4 - $missing);
            }
        }

        return $text;
    }

    private static function asciiHex(string $data): string
    {
        $end = strpos($data, '>');
        $digits = preg_replace('/[^0-9A-Fa-f]+/', '', $end === false ? $data : substr($data, 0, $end)) ?? '';

        return (string) hex2bin(strlen($digits) % 2 === 0 ? $digits : $digits . '0');
    }

    private static function runLength(string $data): string
    {
        $limit = self::maxBytes();
        $text = '';

        for ($i = 0, $length = strlen($data); $i < $length;) {
            $count = ord($data[$i++]);

            if ($count === 128) {
                break;
            }

            if ($count < 128) {
                $text .= substr($data, $i, $count + 1);
                $i += $count + 1;
            } else {
                $text .= str_repeat($data[$i++] ?? '', 257 - $count);
            }

            if (strlen($text) > $limit) {
                throw self::tooLarge($limit);
            }
        }

        return $text;
    }

    /**
     * Length of a row of samples, in bytes; 0 when the numbers make no sense.
     *
     * @param array<string, string> $parameters /DecodeParms
     */
    public static function rowBytes(array $parameters): int
    {
        $columns = (int) ($parameters['Columns'] ?? 1);
        $colors = (int) ($parameters['Colors'] ?? 1);
        $depth = (int) ($parameters['BitsPerComponent'] ?? 8);

        if ($columns < 1 || $columns > 0x1000000 || $colors < 1 || $colors > 32 || ! in_array($depth, [1, 2, 4, 8, 16], true)) {
            return 0;
        }

        return intdiv($columns * $colors * $depth + 7, 8);
    }

    /**
     * Undoes a TIFF (2) or PNG (10 to 15) predictor (§7.4.4.4).
     *
     * @param array<string, string> $parameters /DecodeParms
     */
    private static function unpredict(string $data, array $parameters): ?string
    {
        $row = self::rowBytes($parameters);
        $depth = (int) ($parameters['BitsPerComponent'] ?? 8);
        // Distance to the sample on the left, in bytes.
        $left = max(1, intdiv((int) ($parameters['Colors'] ?? 1) * $depth, 8));

        if ($row === 0) {
            return null;
        }

        if ((int) ($parameters['Predictor'] ?? 1) === 2) {
            return $depth === 8 ? self::unpredictTiff($data, $row, $left) : null;
        }

        $text = '';
        $above = [];

        for ($at = 0, $length = strlen($data); $at + 1 < $length; $at += $row + 1) {
            $type = ord($data[$at]);
            $samples = array_map('ord', str_split(substr($data, $at + 1, $row)));

            foreach ($samples as $i => $value) {
                $a = $i >= $left ? $samples[$i - $left] : 0;
                $b = $above[$i] ?? 0;
                $samples[$i] = 0xFF & match ($type) {
                    1 => $value + $a,
                    2 => $value + $b,
                    3 => $value + (($a + $b) >> 1),
                    4 => $value + self::paeth($a, $b, $i >= $left ? ($above[$i - $left] ?? 0) : 0),
                    default => $value,
                };
            }

            $text .= implode('', array_map('chr', $samples));
            $above = $samples;
        }

        return $text;
    }

    private static function unpredictTiff(string $data, int $row, int $left): string
    {
        $text = '';

        for ($at = 0, $length = strlen($data); $at < $length; $at += $row) {
            $samples = array_map('ord', str_split(substr($data, $at, $row)));

            for ($i = $left, $count = count($samples); $i < $count; $i++) {
                $samples[$i] = ($samples[$i] + $samples[$i - $left]) & 0xFF;
            }

            $text .= implode('', array_map('chr', $samples));
        }

        return $text;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        [$pa, $pb, $pc] = [abs($p - $a), abs($p - $b), abs($p - $c)];

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }

    private static function tooLarge(int $limit): ParserException
    {
        return new ParserException(sprintf(
            'A PDF stream is too large to be read (more than %d bytes once decoded).',
            $limit,
        ));
    }
}
