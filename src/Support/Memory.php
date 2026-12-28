<?php

declare(strict_types=1);

namespace Paperdoc\Support;

/**
 * What the PHP memory limit leaves to work with.
 *
 * Exceeding the limit is a fatal error no caller can catch; knowing the
 * room that is left lets the library refuse an oversized input with an
 * exception instead.
 *
 * @internal
 */
final class Memory
{
    /** Free memory, in the blocks PHP has reserved, worth trying to give back. */
    private const RECLAIM_FROM = 4 * 1024 * 1024;

    /** Free memory that was still in reserved blocks the last time. */
    private static int $fragmented = 0;

    /**
     * The configured memory limit in bytes, null when there is none.
     */
    public static function limit(): ?int
    {
        $value = trim((string) ini_get('memory_limit'));

        if ($value === '' || $value === '-1') {
            return null;
        }

        if (preg_match('/^(\d+)\s*([kmg]?)b?$/i', $value, $m) !== 1) {
            return null;
        }

        $bytes = (int) $m[1];

        return match (strtolower($m[2])) {
            'g' => $bytes * 1024 * 1024 * 1024,
            'm' => $bytes * 1024 * 1024,
            'k' => $bytes * 1024,
            default => $bytes,
        };
    }

    /**
     * Bytes that can still be allocated, null when memory is unlimited.
     */
    public static function available(): ?int
    {
        $limit = self::limit();

        return $limit === null ? null : max(0, $limit - self::reserved());
    }

    /**
     * What PHP compares with the limit: the memory it has reserved, not the
     * part of it that is in use. The difference is what was freed in blocks
     * that still hold something else, in a worker that has read many files
     * for example, and nothing says that it can be used again.
     */
    private static function reserved(): int
    {
        $reserved = memory_get_usage(true);
        $free = $reserved - memory_get_usage();

        self::$fragmented = min(self::$fragmented, $free);

        // Blocks that are empty are given back on demand only. Asked when
        // there may be some: this method is called many times per file.
        if ($free > self::$fragmented + self::RECLAIM_FROM) {
            gc_mem_caches();

            $reserved = memory_get_usage(true);
            self::$fragmented = $reserved - memory_get_usage();
        }

        return $reserved;
    }
}
