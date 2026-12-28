<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Color;

class ColorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function notations(): iterable
    {
        yield 'six digits' => ['#1A2b3C', '1A2B3C'];
        yield 'six digits without hash' => ['ff8800', 'FF8800'];
        yield 'three digits' => ['#888', '888888'];
        yield 'three digits, mixed case' => ['#fFf', 'FFFFFF'];
        yield 'four digits drop the alpha' => ['#f80c', 'FF8800'];
        yield 'eight digits drop the alpha' => ['#11223344', '112233'];
        yield 'surrounding spaces' => ['  #000  ', '000000'];
        yield 'name' => ['red', 'FF0000'];
        yield 'name, any case' => ['DarkSlateGray', '2F4F4F'];
        yield 'british spelling' => ['lightgrey', 'D3D3D3'];
        yield 'rgb with commas' => ['rgb(0, 128, 255)', '0080FF'];
        yield 'rgb with spaces' => ['rgb(0 128 255)', '0080FF'];
        yield 'rgba' => ['rgba(255, 0, 0, 0.5)', 'FF0000'];
        yield 'rgb with slash alpha' => ['rgb(255 0 0 / 50%)', 'FF0000'];
        yield 'percentages' => ['rgb(100%, 50%, 0%)', 'FF8000'];
        yield 'out of range is clamped' => ['rgb(300, -20, 12.6)', 'FF000D'];
        yield 'empty' => ['', null];
        yield 'transparent' => ['transparent', null];
        yield 'inherit' => ['inherit', null];
        yield 'not a colour' => ['#12', null];
        yield 'five digits' => ['#12345', null];
        yield 'non hex digits' => ['#GGHHII', null];
        yield 'css injection in the opacity' => ['rgb(0,0,0,;position:fixed)', null];
        yield 'two channels' => ['rgb(1, 2)', null];
        yield 'unknown function' => ['hsl(120, 50%, 50%)', null];
        yield 'css injection' => ['red; background: url(x)', null];
    }

    #[DataProvider('notations')]
    public function test_to_hex(string $notation, ?string $expected): void
    {
        $this->assertSame($expected, Color::toHex($notation));
    }

    public function test_components_between_zero_and_one(): void
    {
        $this->assertSame([1.0, 1.0, 1.0], Color::toRgb('#FFF'));
        $this->assertEqualsWithDelta([0.5333, 0.5333, 0.5333], Color::toRgb('#888') ?? [], 0.0001);
        $this->assertNull(Color::toRgb('nope'));
    }

    public function test_components_as_bytes(): void
    {
        $this->assertSame([255, 136, 0], Color::toBytes('#f80'));
        $this->assertNull(Color::toBytes(''));
    }
}
