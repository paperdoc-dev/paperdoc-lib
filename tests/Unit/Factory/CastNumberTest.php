<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Cast;

/**
 * Casting a number no integer can hold gives an arbitrary one, with a
 * warning since PHP 8.5. JSON produces such numbers: 1e30, 1e999.
 */
class CastNumberTest extends TestCase
{
    /** @return iterable<string, array{mixed, int}> */
    public static function numbers(): iterable
    {
        yield 'integer' => [12, 12];
        yield 'float' => [12.9, 12];
        yield 'negative float' => [-12.9, -12];
        yield 'numeric string' => ['12', 12];
        yield 'decimal string' => ['12.9', 12];
        yield 'smallest integer' => [(float) PHP_INT_MIN, PHP_INT_MIN];
        yield 'too large' => [1.0e30, 5];
        yield 'one past the largest integer' => [-(float) PHP_INT_MIN, 5];
        yield 'too small' => [-1.0e30, 5];
        yield 'too large, in a string' => ['1e30', 5];
        yield 'infinite' => [INF, 5];
        yield 'infinite, in a string' => ['1e999', 5];
        yield 'not a number' => [NAN, 5];
        yield 'text' => ['twelve', 5];
    }

    #[DataProvider('numbers')]
    public function test_as_int(mixed $value, int $expected): void
    {
        $this->assertSame($expected, Cast::asInt($value, 5));
    }
}
