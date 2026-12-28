<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

use Paperdoc\Support\ImageSource;

/**
 * An image file turned into what a PDF image XObject can hold: a JPEG
 * (/DCTDecode) and, when the source has transparent areas, an 8-bit
 * soft mask.
 *
 * A JPEG a PDF reader can decode is copied as it is — re-encoding it
 * costs a generation of quality and usually makes it larger — minus the
 * metadata segments: a photo's Exif block (GPS position, serial number,
 * thumbnail of the uncropped picture) has no business in a document.
 * Everything else goes through GD.
 *
 * @internal
 */
final class PdfImage
{
    private const JPEG_QUALITY = 90;

    /** Longest side the JPEG library encodes. */
    private const MAX_JPEG_SIDE = 65500;

    /**
     * Largest picture that gets a soft mask: 4096 × 4096 pixels. PHP reads
     * them one by one, which takes about a second for that many, and a few
     * dozen bytes of GIF can declare several times more.
     */
    private const MAX_MASK_PIXELS = 16_777_216;

    /**
     * @param string      $colorSpace PDF colour space of the JPEG data
     * @param string|null $alpha      zlib-compressed opacity plane, one byte per pixel (0 =
     *                                transparent); null when the image is opaque
     * @param bool        $portable   whether any PDF reader can be expected to decode the JPEG
     */
    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly string $jpeg,
        public readonly string $colorSpace = '/DeviceRGB',
        public readonly bool $inverted = false,
        public readonly ?string $alpha = null,
        private readonly bool $portable = true,
    ) {}

    /**
     * Null when the bytes are not an image, when the image needs GD and
     * GD cannot decode it, when its bitmap would not fit in memory, or
     * when it is too long for a JPEG.
     */
    public static function fromBytes(string $bytes): ?self
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        if ($info[2] !== IMAGETYPE_JPEG) {
            return self::decode($bytes, $info[0], $info[1], self::mayBeTransparent($bytes, $info[2]));
        }

        $jpeg = self::copyJpeg($bytes);

        // GD turns CMYK into RGB, whose rendering does not depend on the
        // reader's idea of an uncalibrated CMYK.
        if ($jpeg !== null && $jpeg->portable && $jpeg->colorSpace !== '/DeviceCMYK') {
            return $jpeg;
        }

        // When GD is missing or gives up on a damaged or unusual file, the
        // copy is still worth trying: some readers are more tolerant.
        return self::decode($bytes, $info[0], $info[1], false) ?? $jpeg;
    }

    /* -------------------------------------------------------------
     | JPEG copied through
     |------------------------------------------------------------- */

    /**
     * The JPEG without its metadata, null when it holds no image data.
     *
     * It is portable when a PDF reader can be expected to decode it:
     * complete, Huffman-coded, baseline, extended or progressive, 8 bits
     * per component (§7.4.8). Of a damaged file, the copy keeps what
     * comes before the damage.
     */
    private static function copyJpeg(string $bytes): ?self
    {
        $length = strlen($bytes);
        $output = "\xFF\xD8";
        $position = 2;
        $frame = null;
        $hasScan = false;
        $portable = true;
        $complete = false;
        $adobe = false;
        $jfif = false;

        while (true) {
            // A marker may be preceded by any number of fill bytes (FF).
            $fill = strspn($bytes, "\xFF", $position);
            $position += $fill;

            if ($fill === 0 || $position >= $length) {
                break;
            }

            $marker = ord($bytes[$position++]);

            if ($marker === 0xD9) { // EOI; anything after it is not the image
                $complete = true;

                break;
            }

            if ($position + 2 > $length) {
                break;
            }

            $size = (ord($bytes[$position]) << 8) | ord($bytes[$position + 1]);

            if ($size < 2 || $position + $size > $length) {
                break;
            }

            $segment = substr($bytes, $position + 2, $size - 2);
            $end = $position + $size;

            if (! self::isPlausible($marker, $segment)) {
                break;
            }

            if ($marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                if ($frame !== null || strlen($segment) < 6) {
                    break;
                }

                // Lossless, hierarchical and arithmetic-coded frames
                // (C3, C5 and up) are out of reach of most readers.
                $portable = $marker <= 0xC2 && $segment[0] === "\x08";
                $frame = $segment;
            }

            $adobe = $adobe || ($marker === 0xEE && str_starts_with($segment, 'Adobe'));
            $jfif = $jfif || ($marker === 0xE0 && str_starts_with($segment, "JFIF\0"));

            if ($marker === 0xDA) {
                $hasScan = true;

                // Entropy-coded data runs up to the next marker that is
                // neither a stuffed FF 00 nor a restart (D0–D7) — or up to
                // the end of a file that was cut off.
                $end = preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $m, PREG_OFFSET_CAPTURE, $end) === 1
                    ? $m[0][1]
                    : $length;
            }

            if (self::isNeededToDecode($marker, $segment)) {
                $output .= "\xFF" . substr($bytes, $position - 1, $end - $position + 1);
            }

            $position = $end;
        }

        if ($frame === null || ! $hasScan) {
            return null;
        }

        $height = (ord($frame[1]) << 8) | ord($frame[2]);
        $width = (ord($frame[3]) << 8) | ord($frame[4]);
        $components = ord($frame[5]);

        if ($width < 1 || $height < 1 || ! in_array($components, [1, 3, 4], true)) {
            return null;
        }

        // Components named R, G, B hold RGB samples. Only the JPEG library
        // knows that convention; the PDF rule is "three components are
        // YCbCr unless an Adobe segment says otherwise".
        $rgbSamples = $components === 3 && ! $adobe && ! $jfif
            && ($frame[6] ?? '') . ($frame[9] ?? '') . ($frame[12] ?? '') === 'RGB';

        return new self(
            $width,
            $height,
            $output . "\xFF\xD9",
            self::colorSpaceOf($components),
            // Adobe products store CMYK inverted, and mark the file.
            inverted: $components === 4 && $adobe,
            portable: $portable && $complete && ! $rgbSamples,
        );
    }

    private static function isNeededToDecode(int $marker, string $segment): bool
    {
        return match ($marker) {
            0xE0 => str_starts_with($segment, "JFIF\0"),
            0xE2 => str_starts_with($segment, "ICC_PROFILE\0"),
            0xEE => str_starts_with($segment, 'Adobe'),
            // Quantization tables, restart interval, scan.
            0xDB, 0xDD, 0xDA => true,
            // Frames, Huffman and arithmetic tables. The rest — other APPn
            // (Exif, XMP, IPTC, maker data), comments, reserved markers —
            // is not needed to decode the picture.
            default => $marker >= 0xC0 && $marker <= 0xCF && $marker !== 0xC8,
        };
    }

    /**
     * Whether a segment can be what its marker says: one damaged byte
     * makes a table out of an Exif block, which would then be copied.
     */
    private static function isPlausible(int $marker, string $segment): bool
    {
        $first = ord($segment[0] ?? "\xFF");

        return match ($marker) {
            // A table starts with its class (0 or 1) and number (0 to 3).
            0xC4, 0xCC, 0xDB => ($first & 0xEC) === 0,
            // The restart interval is a 16-bit number.
            0xDD => strlen($segment) === 2,
            // Number of components, two bytes for each and three more.
            0xDA => strlen($segment) === 4 + 2 * $first,
            default => true,
        };
    }

    private static function colorSpaceOf(int $components): string
    {
        return match ($components) {
            1 => '/DeviceGray',
            4 => '/DeviceCMYK',
            default => '/DeviceRGB',
        };
    }

    /* -------------------------------------------------------------
     | Everything else, through GD
     |------------------------------------------------------------- */

    private static function decode(string $bytes, int $width, int $height, bool $mayBeTransparent): ?self
    {
        if (! function_exists('imagecreatefromstring') || ! ImageSource::canDecode($width, $height)
            || max($width, $height) > self::MAX_JPEG_SIDE) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return null;
        }

        $alpha = null;

        if ($mayBeTransparent && $width * $height > self::MAX_MASK_PIXELS) {
            self::flattenOntoWhite($image);
        } elseif ($mayBeTransparent) {
            $alpha = self::extractAlpha($image);
        }

        ob_start();
        imagejpeg($image, null, self::JPEG_QUALITY);
        $jpeg = (string) ob_get_clean();

        return $jpeg === '' ? null : new self(max(1, imagesx($image)), max(1, imagesy($image)), $jpeg, alpha: $alpha);
    }

    /**
     * False when the file states that it has no transparency, which saves
     * reading every pixel of the ordinary opaque picture.
     */
    private static function mayBeTransparent(string $bytes, int $type): bool
    {
        return match ($type) {
            // Colour types 4 and 6 have an alpha channel; the others need
            // a tRNS chunk, always placed before the image data.
            IMAGETYPE_PNG => (ord($bytes[25] ?? "\0") & 4) !== 0
                || str_contains(substr($bytes, 0, strpos($bytes, 'IDAT') ?: null), 'tRNS'),
            // "VP8 " is the opaque variant of WebP.
            IMAGETYPE_WEBP => substr($bytes, 12, 4) !== 'VP8 ',
            IMAGETYPE_BMP => false,
            default => true,
        };
    }

    /**
     * The opacity plane of a decoded image, null when every pixel is
     * opaque. Fully transparent pixels are painted white in `$image`:
     * JPEG cannot leave them out, and the colour they happen to hold
     * (usually black) would bleed into the visible edge next to them.
     */
    private static function extractAlpha(\GdImage $image): ?string
    {
        if (! imageistruecolor($image) && ! imagepalettetotruecolor($image)) {
            return null;
        }

        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);

        if ($deflate === false) {
            return null;
        }

        // GD: 0 = opaque, 127 = transparent.
        $opacity = [];
        for ($a = 0; $a <= 127; $a++) {
            $opacity[$a] = chr((int) round((127 - $a) * 255 / 127));
        }

        // An RGB PNG names one colour as transparent instead of having an
        // alpha channel. -1 when there is none.
        $transparent = imagecolortransparent($image);
        $width = imagesx($image);
        $height = imagesy($image);
        $opaqueRow = str_repeat("\xFF", $width);
        $opaque = true;
        $plane = '';

        imagealphablending($image, false);

        for ($y = 0; $y < $height; $y++) {
            $row = '';

            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($image, $x, $y);
                $a = $color === $transparent ? 127 : ($color >> 24) & 0x7F;

                if ($a === 127) {
                    imagesetpixel($image, $x, $y, 0xFFFFFF);
                }

                $row .= $opacity[$a];
            }

            $opaque = $opaque && $row === $opaqueRow;
            $plane .= deflate_add($deflate, $row, $y === $height - 1 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
        }

        return $opaque ? null : $plane;
    }

    /**
     * Lays the picture on white, the colour of the paper, without PHP
     * looking at any pixel.
     */
    private static function flattenOntoWhite(\GdImage $image): void
    {
        if (! imageistruecolor($image)) {
            // The colours are changed instead of the pixels. (GD gives the
            // transparent index an alpha of 127, like any other colour.)
            $paper = imagecreatetruecolor(1, 1);

            for ($i = imagecolorstotal($image) - 1; $i >= 0; $i--) {
                ['red' => $red, 'green' => $green, 'blue' => $blue, 'alpha' => $alpha] = imagecolorsforindex($image, $i);

                imagesetpixel($paper, 0, 0, 0xFFFFFF);
                imagesetpixel($paper, 0, 0, $alpha << 24 | $red << 16 | $green << 8 | $blue);
                $color = imagecolorat($paper, 0, 0);

                imagecolorset($image, $i, $color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF);
            }

            return;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        imagealphablending($image, false);

        // Strip by strip: a second bitmap of the full size is more memory
        // than ImageSource::canDecode() has checked for. GD ignores the
        // rows of the last strip that are outside the picture.
        $strip = imagecreatetruecolor($width, 64);

        for ($y = 0; $y < $height; $y += 64) {
            imagefilledrectangle($strip, 0, 0, $width - 1, 63, 0xFFFFFF);
            imagecopy($strip, $image, 0, 0, 0, $y, $width, 64);
            imagecopy($image, $strip, 0, $y, 0, 0, $width, 64);
        }
    }
}
