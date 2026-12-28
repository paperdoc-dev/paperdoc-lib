<?php

declare(strict_types=1);

namespace Paperdoc\Support;

use Paperdoc\Exceptions\ParserException;

/**
 * Reads the entries of a ZIP package (DOCX, XLSX, PPTX) without trusting
 * what the package says about itself.
 *
 * `ZipArchive::getFromName()` inflates an entry in one go whatever its
 * size: a few megabytes of archive can ask for gigabytes of memory, which
 * ends in a fatal error (or, without a memory limit, in an exhausted
 * machine). Entries are therefore read through this class, which refuses
 * what is larger than the configured ceiling or than the memory left.
 */
final class Archive
{
    /** Largest inflated entry read by default: 256 MiB. */
    public const DEFAULT_MAX_ENTRY_BYTES = 268_435_456;

    /**
     * Bytes of working memory an XML part needs per byte of markup once
     * it is loaded as a DOM, used to keep a part that would fit as a
     * string but not as a document from being loaded at all.
     */
    private const XML_MEMORY_FACTOR = 4;

    /** @var positive-int */
    private static int $maxEntryBytes = self::DEFAULT_MAX_ENTRY_BYTES;

    /**
     * Sets the largest inflated size an archive entry may have. Raise it
     * to read exceptionally large documents (the sheets of an .xlsx file
     * have a limit of their own, 50 MiB), lower it when documents
     * come from untrusted sources: an XML part made of tiny elements can
     * take twenty times its size once loaded as a DOM, in memory that
     * PHP's `memory_limit` does not count.
     */
    public static function setMaxEntryBytes(int $bytes): void
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('The maximum entry size must be at least 1 byte.');
        }

        self::$maxEntryBytes = $bytes;
    }

    /**
     * @return positive-int
     */
    public static function maxEntryBytes(): int
    {
        return self::$maxEntryBytes;
    }

    /**
     * The inflated content of an entry.
     *
     * @return string|null null when the archive has no such entry or it
     *                     cannot be inflated
     *
     * @throws ParserException when the entry is larger than what may be read
     */
    public static function read(\ZipArchive $zip, string $name): ?string
    {
        return self::readWithin($zip, $name, 1);
    }

    /**
     * An XML part of the package, parsed with {@see Xml::load()}.
     *
     * @return \DOMDocument|null null when the part is missing, not
     *                           well-formed or declares a document type
     *
     * @throws ParserException when the part is larger than what may be read
     */
    public static function xml(\ZipArchive $zip, string $name): ?\DOMDocument
    {
        $xml = self::readWithin($zip, $name, self::XML_MEMORY_FACTOR);

        return $xml === null ? null : Xml::load($xml);
    }

    /**
     * Whether the archive has an entry of that name.
     */
    public static function has(\ZipArchive $zip, string $name): bool
    {
        return $zip->locateName($name) !== false;
    }

    private static function readWithin(\ZipArchive $zip, string $name, int $memoryFactor): ?string
    {
        $stat = $zip->statName($name);

        if ($stat === false) {
            return null;
        }

        $size = $stat['size'];
        $limit = self::$maxEntryBytes;
        $available = Memory::available();

        if ($available !== null) {
            $limit = min($limit, intdiv($available, $memoryFactor));
        }

        if ($size > $limit) {
            throw new ParserException(sprintf(
                'Archive entry "%s" is too large to be read (%d bytes, limit %d).',
                $name,
                $size,
                $limit,
            ));
        }

        // libzip inflates at most the size the directory declares, so a
        // lying header cannot make this read more than was just checked.
        // Silenced: a corrupt entry is reported by the null returned.
        $data = @$zip->getFromName($name);

        // Depending on the version of PHP (8.3 does, 8.5 does not), what could
        // be read of a corrupt entry is returned as if it were all of it.
        return $data === false || strlen($data) !== $size || crc32($data) !== $stat['crc'] ? null : $data;
    }
}
