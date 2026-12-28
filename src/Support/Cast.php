<?php

declare(strict_types=1);

namespace Paperdoc\Support;

/**
 * Safe casts for mixed JSON / config / binary payloads.
 */
final class Cast
{
    /**
     * @return list<mixed>
     */
    public static function asList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values($value);
    }

    /**
     * @return array<string, mixed>
     */
    public static function asMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    public static function asString(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return $default;
    }

    public static function asInt(mixed $value, int $default = 0): int
    {
        if (is_string($value) && is_numeric($value)) {
            $value = $value + 0;
        }

        if (is_int($value) || is_bool($value)) {
            return (int) $value;
        }

        // Casting a float no integer can hold (infinite, out of range) gives
        // an arbitrary integer, with a warning since PHP 8.5. PHP_INT_MIN is
        // a power of two, hence exact as a float; PHP_INT_MAX is not.
        if (is_float($value) && $value >= (float) PHP_INT_MIN && $value < -(float) PHP_INT_MIN) {
            return (int) $value;
        }

        return $default;
    }

    public static function asFloat(mixed $value, float $default = 0.0): float
    {
        if (is_float($value)) {
            return $value;
        }

        if (is_int($value) || is_bool($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return $default;
    }

    public static function asBool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }

        if (is_string($value)) {
            $normalized = strtolower($value);

            return match ($normalized) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off', '' => false,
                default => $default,
            };
        }

        return $default;
    }
}
