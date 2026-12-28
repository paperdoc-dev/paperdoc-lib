<?php

declare(strict_types=1);

namespace Paperdoc\Support\Spreadsheet;

/**
 * @internal
 */
final class CellValue
{
    /**
     * Whether a cell text is stored as a number.
     *
     * The model only carries text, and a spreadsheet rewrites what it is
     * given as a number: "01230" loses its zero, "+33123456789" its
     * sign, "1e5" becomes 100000 and a 20-digit identifier is rounded to
     * the 15 digits a double holds. Only two forms are a number, anything
     * else stays the text it is:
     *
     * - a plain decimal number whose integer part has at most 15 digits.
     *   Its decimals are not counted: software writes computed values
     *   with 16 of them and more, no identifier looks like that, and what
     *   a double drops is beyond the precision of the value;
     * - scientific notation with decimals and a signed exponent
     *   ("1.5E-11"), which is how the parsers and most software write a
     *   very small or very large number.
     */
    public static function isNumber(string $value): bool
    {
        return preg_match('/^-?(?:0|[1-9]\d{0,14})(?:\.\d+)?$/D', $value) === 1
            || (preg_match('/^-?\d\.\d+[eE][+-]\d+$/D', $value) === 1 && is_finite((float) $value));
    }
}
