<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

use Paperdoc\Exceptions\ParserException;

/**
 * An image XObject of a PDF file (ISO 32000-1 §8.9.5) as an image file:
 * JPEG and JPEG 2000 data is one already, raw samples become a PNG.
 *
 * CMYK samples and the compressions of fax machines (CCITT, JBIG2) have no
 * equivalent here; such an image is left out.
 *
 * @internal
 */
final class ImageXObject
{
    /** Entries of a palette. */
    private const MAX_COLORS = 256;

    private function __construct(
        public readonly string $data,
        public readonly string $mimeType,
        public readonly int $width,
        public readonly int $height,
    ) {}

    public static function read(PdfObjects $objects, int $number): ?self
    {
        $entries = array_map($objects->resolve(...), $objects->entries($objects->text($number)));
        $width = (int) ($entries['Width'] ?? 0);
        $height = (int) ($entries['Height'] ?? 0);

        if (! $objects->isStream($number)) {
            return null;
        }

        $filters = $objects->filters($number);
        $format = ['DCTDecode' => 'image/jpeg', 'JPXDecode' => 'image/jp2'][$filters[count($filters) - 1][0] ?? ''] ?? null;

        try {
            if ($format !== null) {
                array_pop($filters);
                [$data, $left] = StreamFilters::decode($objects->rawStream($number), $filters);

                return $left === [] && $data !== '' ? new self($data, $format, $width, $height) : null;
            }

            $png = self::png($objects, $number, $entries, $width, $height);
        } catch (ParserException) {
            // Larger than what can be read: the text of the page still counts.
            return null;
        }

        return $png === null ? null : new self($png, 'image/png', $width, $height);
    }

    /**
     * @param array<string, string> $entries
     */
    private static function png(PdfObjects $objects, int $number, array $entries, int $width, int $height): ?string
    {
        $isMask = ($entries['ImageMask'] ?? '') === 'true';
        $depth = $isMask ? 1 : (int) ($entries['BitsPerComponent'] ?? 8);
        [$channels, $palette] = $isMask ? [1, null] : self::colorSpace($objects, $entries['ColorSpace'] ?? '/DeviceRGB');

        if ($width < 1 || $height < 1 || $width > 0xFFFFFF || $height > 0xFFFFFF
            || ! in_array($depth, $channels === 1 ? [1, 2, 4, 8, 16] : [8, 16], true)
            || ! in_array($channels, [1, 3], true)
            || ($palette !== null && $depth > 8)) {
            return null;
        }

        $row = intdiv($width * $channels * $depth + 7, 8);
        // One byte before each row tells how a PNG stores it.
        $size = ($row + 1) * $height;

        if ($size > StreamFilters::maxBytes()) {
            return null;
        }

        $filters = $objects->filters($number);
        $last = $filters[count($filters) - 1] ?? null;
        $isPredicted = $last !== null && $last[0] === StreamFilters::PREDICTOR
            && (int) ($last[1]['Predictor'] ?? 1) >= 10
            && StreamFilters::rowBytes($last[1]) === $row;

        if ($isPredicted) {
            // Rows are stored the way a PNG wants them already.
            array_pop($filters);
        }

        [$data, $left] = StreamFilters::decode($objects->rawStream($number), $filters, $isPredicted ? $size : $row * $height);

        // The last row may be cut short, not more.
        if ($left !== [] || strlen($data) < ($isPredicted ? $size : $row * $height) - $row) {
            return null;
        }

        if (! $isPredicted) {
            if ($channels === 1 && $palette === null && preg_match('/^\[\s*1(?:\.0*)?\s+0/', $entries['Decode'] ?? '') === 1) {
                $data = ~$data;
            }

            $rows = '';

            for ($y = 0; $y < $height; $y++) {
                $rows .= "\0" . substr($data, $y * $row, $row);
            }

            $data = $rows;
            unset($rows);
        }

        if (strlen($data) !== $size) {
            $data = str_pad(substr($data, 0, $size), $size, "\0");
        }

        $compressed = gzcompress($data);

        if ($compressed === false) {
            return null;
        }

        $colorType = $palette !== null ? 3 : ($channels === 1 ? 0 : 2);

        return "\x89PNG\r\n\x1A\n"
            . self::chunk('IHDR', pack('NNC5', $width, $height, $depth, $colorType, 0, 0, 0))
            . ($palette === null ? '' : self::chunk('PLTE', $palette))
            . self::chunk('IDAT', $compressed)
            . self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /**
     * @return array{0: int, 1: string|null} [samples per pixel, palette as RGB triples]
     */
    private static function colorSpace(PdfObjects $objects, string $space): array
    {
        $items = $objects->items($space);
        $family = ltrim($items[0] ?? '', '/');

        if ($family === 'Indexed' || $family === 'I') {
            $palette = self::palette($objects, $space);

            return [$palette === null ? 0 : 1, $palette];
        }

        return [match ($family) {
            'DeviceGray', 'CalGray', 'G' => 1,
            'DeviceRGB', 'CalRGB', 'RGB' => 3,
            'DeviceCMYK', 'CMYK' => 4,
            'ICCBased' => (int) ($objects->entries($items[1] ?? '')['N'] ?? 3),
            default => 0,
        }, null];
    }

    /**
     * Colours of an indexed colour space: [/Indexed base last-index table].
     */
    private static function palette(PdfObjects $objects, string $space): ?string
    {
        $items = $objects->items($space);
        [$channels] = isset($items[1]) && ! str_contains($items[1], 'Indexed') ? self::colorSpace($objects, $items[1]) : [0];
        $table = $objects->string($items[3] ?? '');

        if ($table === null) {
            $stream = $objects->references($space);
            $table = $stream === [] ? '' : $objects->stream($stream[count($stream) - 1], self::MAX_COLORS * 4);
        }

        $table = substr($table, 0, min(self::MAX_COLORS, (int) ($items[2] ?? 0) + 1) * max(1, $channels));

        if ($table === '' || ! in_array($channels, [1, 3, 4], true)) {
            return null;
        }

        $palette = '';

        foreach (str_split($table, $channels) as $color) {
            $c = array_map('ord', str_split(str_pad($color, $channels, "\0")));
            $palette .= match ($channels) {
                1 => str_repeat($color, 3),
                4 => implode('', array_map(
                    static fn (int $ink): string => chr(intdiv((255 - $ink) * (255 - $c[3]), 255) & 0xFF),
                    array_slice($c, 0, 3),
                )),
                default => str_pad($color, 3, "\0"),
            };
        }

        return $palette;
    }
}
