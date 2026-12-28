<?php

declare(strict_types=1);

namespace Paperdoc\Support;

/**
 * Decides which image sources the library reads from disk.
 *
 * An Image element carries a `src` string. When the document was built in
 * code that string is a path chosen by the developer; when it was parsed
 * from Markdown, HTML or JSON it was chosen by whoever wrote the file. A
 * renderer that embeds images (DOCX, PDF, HTML data URIs, thumbnails)
 * must therefore never read:
 *
 * - anything but a regular local file — no `ftp://` or other remote
 *   stream wrapper (a connection to a host of the document's choosing),
 *   no device, FIFO or directory (`/dev/zero` never ends);
 * - a file that is not an image (`![x](/var/www/.env)` would otherwise
 *   end up, byte for byte, inside the generated document);
 * - more than a bounded number of bytes.
 *
 * Applications that convert documents they did not write can go further
 * and confine image lookups to one directory with {@see confineTo()}.
 */
final class ImageSource
{
    /** Largest image file read by default: 64 MiB. */
    public const DEFAULT_MAX_BYTES = 67_108_864;

    /** Largest bitmap decoded by default: 134 megapixels (2^27). */
    public const DEFAULT_MAX_PIXELS = 134_217_728;

    /** Working memory GD needs per pixel of a decoded true-colour image. */
    private const BYTES_PER_DECODED_PIXEL = 5;

    /** Formats recognised by content. */
    private const IMAGE_TYPES = [
        'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp',
        'image/tiff', 'image/avif', 'image/vnd.microsoft.icon', 'image/x-icon', 'image/svg+xml',
    ];

    private static ?string $baseDirectory = null;

    /** @var positive-int */
    private static int $maxBytes = self::DEFAULT_MAX_BYTES;

    /** @var positive-int */
    private static int $maxPixels = self::DEFAULT_MAX_PIXELS;

    /**
     * Confines local image files to a directory (and its sub-directories):
     * any other path is treated as a missing image. Pass null to lift the
     * restriction, which is the default.
     *
     * @throws \InvalidArgumentException when the directory does not exist
     */
    public static function confineTo(?string $directory): void
    {
        if ($directory === null) {
            self::$baseDirectory = null;

            return;
        }

        $real = realpath($directory);

        if ($real === false || ! is_dir($real)) {
            throw new \InvalidArgumentException("Image directory not found: {$directory}");
        }

        self::$baseDirectory = rtrim($real, DIRECTORY_SEPARATOR);
    }

    /**
     * The directory image files are confined to, null when unrestricted.
     */
    public static function baseDirectory(): ?string
    {
        return self::$baseDirectory;
    }

    /**
     * Sets the largest image file that may be read.
     */
    public static function setMaxBytes(int $bytes): void
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('The maximum image size must be at least 1 byte.');
        }

        self::$maxBytes = $bytes;
    }

    /**
     * @return positive-int
     */
    public static function maxBytes(): int
    {
        return self::$maxBytes;
    }

    /**
     * Sets the largest bitmap (width × height) that may be decoded. The
     * memory left is checked as well, but it says nothing when PHP runs
     * without a memory limit, as command-line workers usually do.
     */
    public static function setMaxPixels(int $pixels): void
    {
        if ($pixels < 1) {
            throw new \InvalidArgumentException('The maximum number of pixels must be at least 1.');
        }

        self::$maxPixels = $pixels;
    }

    /**
     * @return positive-int
     */
    public static function maxPixels(): int
    {
        return self::$maxPixels;
    }

    /**
     * The source as a local file that may be opened, or null.
     *
     * Checks where the file is and what kind of file it is, not what it
     * contains: use {@see read()} (or {@see isImage()} on the bytes) before
     * embedding anything.
     */
    public static function path(string $src): ?string
    {
        if ($src === '' || str_contains($src, "\0")) {
            return null;
        }

        // Asked first, and without touching the source: is_file() on an
        // ftp:// URL would already open the connection. (Silenced: an
        // unregistered scheme is reported with a warning.)
        if (! @stream_is_local($src)) {
            return null;
        }

        if (! @is_file($src) || ! @is_readable($src)) {
            return null;
        }

        $size = @filesize($src);

        if ($size === false || $size > self::$maxBytes) {
            return null;
        }

        if (self::$baseDirectory !== null) {
            $real = realpath($src);

            if ($real === false || ! str_starts_with($real, self::$baseDirectory . DIRECTORY_SEPARATOR)) {
                return null;
            }
        }

        return $src;
    }

    /**
     * The bytes of a local image file, or null when the source is not one
     * the library reads (see the class description) or is not an image.
     */
    public static function read(string $src): ?string
    {
        $path = self::path($src);

        if ($path === null) {
            return null;
        }

        $bytes = @file_get_contents($path, false, null, 0, self::$maxBytes + 1);

        if ($bytes === false || strlen($bytes) > self::$maxBytes || self::mimeType($bytes) === null) {
            return null;
        }

        return $bytes;
    }

    /**
     * Whether the bytes are an image, judged by their content.
     */
    public static function isImage(string $bytes): bool
    {
        return self::mimeType($bytes) !== null;
    }

    /**
     * The media type of image bytes, judged by their content; null when
     * they are not a supported image.
     */
    public static function mimeType(string $bytes): ?string
    {
        if ($bytes === '') {
            return null;
        }

        $info = @getimagesizefromstring($bytes);

        if (is_array($info) && in_array($info['mime'], self::IMAGE_TYPES, true)) {
            return $info['mime'];
        }

        // SVG is text: PHP only recognises it from 8.5 on.
        $head = substr($bytes, 0, 4096);

        if (preg_match(
            '/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml\b[^>]*\?>\s*)?(?:<!--.*?-->\s*)*(?:<!DOCTYPE\s+svg\b[^>]*>\s*)?(?:<!--.*?-->\s*)*<svg[\s>]/is',
            $head,
        ) === 1) {
            return 'image/svg+xml';
        }

        return null;
    }

    /**
     * Whether a bitmap of that size can be decoded (by GD): no larger than
     * {@see maxPixels()} and within the memory that is left. A few
     * kilobytes of PNG can declare a canvas of several gigabytes.
     */
    public static function canDecode(int $width, int $height): bool
    {
        if ($width < 1 || $height < 1) {
            return false;
        }

        $pixels = $width * $height;

        if ($pixels > self::$maxPixels) {
            return false;
        }

        $available = Memory::available();

        return $available === null || $pixels * self::BYTES_PER_DECODED_PIXEL <= $available;
    }
}
