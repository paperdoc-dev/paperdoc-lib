<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Style\TextStyle;

/**
 * setColor() takes any CSS colour, the short '#888' of the README included.
 */
class TextStyleColorTest extends TestCase
{
    /** @param array{int, int, int} $expected */
    #[TestWith(['#888', [0x88, 0x88, 0x88]])]
    #[TestWith(['#FFF', [255, 255, 255]])]
    #[TestWith(['#f00', [255, 0, 0]])]
    #[TestWith(['#11223344', [0x11, 0x22, 0x33]])]
    #[TestWith(['red', [255, 0, 0]])]
    #[TestWith(['rgb(0, 128, 0)', [0, 128, 0]])]
    #[TestWith(['no such colour', [0, 0, 0]])]
    #[TestWith(['', [0, 0, 0]])]
    public function test_color_components(string $color, array $expected): void
    {
        $components = TextStyle::make()->setColor($color)->getColorRgb();

        $this->assertEqualsWithDelta(array_map(static fn (int $byte): float => $byte / 255, $expected), $components, 0.0001);
    }
}
