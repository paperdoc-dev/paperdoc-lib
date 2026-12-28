<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

/**
 * The highlights of a page: filled rectangles and highlight annotations,
 * found by position.
 *
 * Any table with borders or shaded cells fills thousands of rectangles, so
 * they are filed by the squares of a grid they touch instead of being all
 * compared with every piece of text.
 *
 * @internal
 *
 * @phpstan-type HighlightRect array{xMin: float, xMax: float, yMin: float, yMax: float, color: string, painted?: bool}
 */
final class HighlightMap
{
    /**
     * Tallest filled rectangle, in font sizes, still taken for a highlight:
     * more than two lines high, it is the background of a page, a banner or
     * a panel.
     */
    private const MAX_HEIGHT_EM = 2.0;

    /** Distance, in points, at which text is still on a rectangle. */
    private const MARGIN = 3.0;

    /** Side of a square of the grid, in points. */
    private const CELL = 32.0;

    /** Squares one rectangle is filed under at most; larger ones are kept apart. */
    private const MAX_CELLS = 64;

    /** Backgrounds kept: they are compared with every piece of text. */
    private const MAX_LARGE = 256;

    /** @var list<HighlightRect> */
    private array $rects = [];

    /** @var array<string, list<int>> square → indexes in $rects */
    private array $cells = [];

    /** @var list<int> */
    private array $large = [];

    /**
     * @param list<HighlightRect> $rects
     */
    public function __construct(array $rects = [])
    {
        foreach ($rects as $rect) {
            $this->add($rect);
        }
    }

    /**
     * @param HighlightRect $rect
     */
    public function add(array $rect): void
    {
        foreach (['xMin', 'xMax', 'yMin', 'yMax'] as $side) {
            if (! is_finite($rect[$side])) {
                return;
            }
        }

        $left = floor(($rect['xMin'] - self::MARGIN) / self::CELL);
        $right = floor(($rect['xMax'] + self::MARGIN) / self::CELL);
        $bottom = floor(($rect['yMin'] - self::MARGIN) / self::CELL);
        $top = floor(($rect['yMax'] + self::MARGIN) / self::CELL);

        if (($right - $left + 1) * ($top - $bottom + 1) > self::MAX_CELLS) {
            if (count($this->large) < self::MAX_LARGE) {
                $this->large[] = count($this->rects);
                $this->rects[] = $rect;
            }

            return;
        }

        $index = count($this->rects);
        $this->rects[] = $rect;

        for ($x = $left; $x <= $right; $x++) {
            for ($y = $bottom; $y <= $top; $y++) {
                $cell = "{$x} {$y}";
                $last = isset($this->cells[$cell]) ? $this->cells[$cell][count($this->cells[$cell]) - 1] : null;

                // Drawn again at the same place, it says nothing new.
                if ($last === null || $this->rects[$last] !== $rect) {
                    $this->cells[$cell][] = $index;
                }
            }
        }
    }

    /**
     * Colour of the highlight at a point of the page; of two, the one added
     * first.
     *
     * @param float $fontSize size, on the page, of the text drawn there
     * @param int   $angle    direction of its baseline, in degrees
     */
    public function colorAt(float $x, float $y, float $fontSize, int $angle): ?string
    {
        if (! is_finite($x) || ! is_finite($y)) {
            return null;
        }

        $cell = $this->cells[floor($x / self::CELL) . ' ' . floor($y / self::CELL)] ?? [];
        $found = $this->firstAt($cell, $x, $y, $fontSize, $angle);
        $large = $this->firstAt($this->large, $x, $y, $fontSize, $angle);

        if ($large !== null && ($found === null || $large < $found)) {
            $found = $large;
        }

        return $found === null ? null : $this->rects[$found]['color'];
    }

    /**
     * @param list<int> $indexes
     */
    private function firstAt(array $indexes, float $x, float $y, float $fontSize, int $angle): ?int
    {
        foreach ($indexes as $index) {
            $rect = $this->rects[$index];

            if ($x < $rect['xMin'] - self::MARGIN
                || $x > $rect['xMax'] + self::MARGIN
                || $y < $rect['yMin'] - self::MARGIN
                || $y > $rect['yMax'] + self::MARGIN) {
                continue;
            }

            if ($rect['painted'] ?? false) {
                // Height of the rectangle as seen from the baseline.
                $height = ($rect['yMax'] - $rect['yMin']) * abs(cos(deg2rad($angle)))
                    + ($rect['xMax'] - $rect['xMin']) * abs(sin(deg2rad($angle)));

                if ($height > self::MAX_HEIGHT_EM * $fontSize) {
                    continue;
                }
            }

            return $index;
        }

        return null;
    }
}
