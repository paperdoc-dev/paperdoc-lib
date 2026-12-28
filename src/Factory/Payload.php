<?php

declare(strict_types=1);

namespace Paperdoc\Factory;

use Paperdoc\Exceptions\InvalidDocumentException;
use Paperdoc\Support\Cast;

/**
 * Reads the values of a document payload (decoded JSON), which is not
 * trusted, and reports what it cannot use:
 *
 * - a missing key, or null, gives the default of the model — a document
 *   saved by an older version lacks the keys added since. A value the
 *   model has no default for (`$default` left out) is required;
 * - a scalar that carries the right value is converted: "12" and 12.0 are
 *   the integer 12, 12 a text, 0 and "false" are false;
 * - anything else is an {@see InvalidDocumentException} naming the key.
 *   Replacing it by a default would open a document that is not the one
 *   that was saved.
 *
 * @internal
 */
final class Payload
{
    /**
     * @param array<string, mixed> $data
     */
    public static function string(array $data, string $key, ?string $default = null): string
    {
        $value = $data[$key] ?? $default ?? throw self::missing($key);

        if (! is_string($value) && ! is_int($value) && ! (is_float($value) && is_finite($value))) {
            throw self::unexpected($key, 'a text', $value);
        }

        return Cast::asString($value);
    }

    /**
     * For a setting that null switches off: only a missing key gives the
     * default.
     *
     * @param array<string, mixed> $data
     */
    public static function nullableString(array $data, string $key, ?string $default = null): ?string
    {
        if (! array_key_exists($key, $data)) {
            return $default;
        }

        return $data[$key] === null ? null : self::string($data, $key);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $key, int $default): int
    {
        $value = $data[$key] ?? $default;
        $int = self::castInt($value);

        if ($int === null || (float) $int !== Cast::asFloat($value)) {
            throw self::unexpected($key, 'an integer', $value);
        }

        return $int;
    }

    /**
     * A size in pixels. Scaling a picture gives fractions of a pixel, which
     * are dropped.
     *
     * @param array<string, mixed> $data
     */
    public static function pixels(array $data, string $key, int $default): int
    {
        $value = $data[$key] ?? $default;

        return self::castInt($value) ?? throw self::unexpected($key, 'a number of pixels', $value);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function float(array $data, string $key, float $default): float
    {
        return self::number($key, $data[$key] ?? $default);
    }

    /**
     * @param  array<string, mixed> $data
     * @return list<float>
     */
    public static function floats(array $data, string $key): array
    {
        $values = $data[$key] ?? [];

        if (! is_array($values)) {
            throw self::unexpected($key, 'a list of numbers', $values);
        }

        return array_map(static fn (mixed $value): float => self::number($key, $value), array_values($values));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function bool(array $data, string $key, bool $default = false): bool
    {
        $value = $data[$key] ?? $default;

        // Cast::asBool() answers its default for a word it does not know:
        // the same answer to both defaults is a real one.
        if (! is_bool($value) && $value !== 0 && $value !== 1
            && (! is_string($value) || Cast::asBool($value, true) !== Cast::asBool($value, false))) {
            throw self::unexpected($key, 'true or false', $value);
        }

        return Cast::asBool($value);
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  array<string, mixed> $data
     * @param  T $default
     * @return T
     */
    public static function enum(array $data, string $key, \BackedEnum $default): \BackedEnum
    {
        $value = $data[$key] ?? $default;

        foreach ($default::cases() as $case) {
            if ($value === $case || $value === $case->value) {
                return $case;
            }
        }

        throw self::unexpected($key, 'one of ' . implode(', ', array_column($default::cases(), 'value')), $value);
    }

    /**
     * An object of the payload; null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public static function map(string $key, mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        // An empty object and an empty list are the same decoded array.
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            throw self::unexpected($key, 'an object', $value);
        }

        return Cast::asMap($value);
    }

    /**
     * A list of objects of the payload.
     *
     * @return list<array<string, mixed>>
     */
    public static function maps(string $key, mixed $value): array
    {
        if (! is_array($value ?? [])) {
            throw self::unexpected($key, 'a list', $value);
        }

        return array_map(
            static fn (mixed $item): array => self::map($key, $item) ?? throw self::unexpected($key, 'a list of objects', null),
            Cast::asList($value),
        );
    }

    /**
     * A bag of free values. Its keys may be made of digits, which PHP turns
     * into integers, and JSON into a list when they follow each other.
     *
     * @param  array<string, mixed> $data
     * @return iterable<string, mixed>
     */
    public static function bag(array $data, string $key): iterable
    {
        $values = $data[$key] ?? [];

        if (! is_array($values)) {
            throw self::unexpected($key, 'an object', $values);
        }

        foreach ($values as $name => $value) {
            yield (string) $name => $value;
        }
    }

    public static function unexpected(string $key, string $expected, mixed $value, ?\Throwable $previous = null): InvalidDocumentException
    {
        $given = match (true) {
            is_string($value) => '"' . mb_strimwidth(mb_scrub(substr($value, 0, 200)), 0, 60, '…') . '"',
            is_scalar($value) => var_export($value, true),
            default           => get_debug_type($value),
        };

        return new InvalidDocumentException(
            sprintf('Invalid "%s" in the document data: expected %s, got %s.', $key, $expected, $given),
            0,
            $previous,
        );
    }

    private static function missing(string $key): InvalidDocumentException
    {
        return new InvalidDocumentException(sprintf('Missing "%s" in the document data.', $key));
    }

    private static function number(string $key, mixed $value): float
    {
        $isNumber = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));
        $float = $isNumber ? Cast::asFloat($value) : NAN;

        // 1e999 is valid JSON; no format can write the infinity it becomes.
        return is_finite($float) ? $float : throw self::unexpected($key, 'a number', $value);
    }

    private static function castInt(mixed $value): ?int
    {
        $int = Cast::asInt($value, 0);

        // The same answer to two defaults is not a default.
        return ! is_bool($value) && $int === Cast::asInt($value, 1) ? $int : null;
    }
}
