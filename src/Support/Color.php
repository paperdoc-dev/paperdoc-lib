<?php

declare(strict_types=1);

namespace Paperdoc\Support;

/**
 * Reads the colour notations the document model lets through.
 *
 * Style setters take any string and the HTML parser stores CSS values as
 * written, so a renderer that needs numbers (PDF, DOCX, XLSX…) meets
 * `#RRGGBB`, the short `#RGB`, `rgb()` and colour names alike. This is the
 * one place that turns them into components; every renderer asks here and
 * decides for itself what to do when the answer is null.
 */
final class Color
{
    /**
     * CSS named colours (CSS Color Module Level 4), as `RRGGBB`.
     */
    private const NAMES = [
        'aliceblue' => 'F0F8FF', 'antiquewhite' => 'FAEBD7', 'aqua' => '00FFFF', 'aquamarine' => '7FFFD4',
        'azure' => 'F0FFFF', 'beige' => 'F5F5DC', 'bisque' => 'FFE4C4', 'black' => '000000',
        'blanchedalmond' => 'FFEBCD', 'blue' => '0000FF', 'blueviolet' => '8A2BE2', 'brown' => 'A52A2A',
        'burlywood' => 'DEB887', 'cadetblue' => '5F9EA0', 'chartreuse' => '7FFF00', 'chocolate' => 'D2691E',
        'coral' => 'FF7F50', 'cornflowerblue' => '6495ED', 'cornsilk' => 'FFF8DC', 'crimson' => 'DC143C',
        'cyan' => '00FFFF', 'darkblue' => '00008B', 'darkcyan' => '008B8B', 'darkgoldenrod' => 'B8860B',
        'darkgray' => 'A9A9A9', 'darkgreen' => '006400', 'darkgrey' => 'A9A9A9', 'darkkhaki' => 'BDB76B',
        'darkmagenta' => '8B008B', 'darkolivegreen' => '556B2F', 'darkorange' => 'FF8C00', 'darkorchid' => '9932CC',
        'darkred' => '8B0000', 'darksalmon' => 'E9967A', 'darkseagreen' => '8FBC8F', 'darkslateblue' => '483D8B',
        'darkslategray' => '2F4F4F', 'darkslategrey' => '2F4F4F', 'darkturquoise' => '00CED1', 'darkviolet' => '9400D3',
        'deeppink' => 'FF1493', 'deepskyblue' => '00BFFF', 'dimgray' => '696969', 'dimgrey' => '696969',
        'dodgerblue' => '1E90FF', 'firebrick' => 'B22222', 'floralwhite' => 'FFFAF0', 'forestgreen' => '228B22',
        'fuchsia' => 'FF00FF', 'gainsboro' => 'DCDCDC', 'ghostwhite' => 'F8F8FF', 'gold' => 'FFD700',
        'goldenrod' => 'DAA520', 'gray' => '808080', 'green' => '008000', 'greenyellow' => 'ADFF2F',
        'grey' => '808080', 'honeydew' => 'F0FFF0', 'hotpink' => 'FF69B4', 'indianred' => 'CD5C5C',
        'indigo' => '4B0082', 'ivory' => 'FFFFF0', 'khaki' => 'F0E68C', 'lavender' => 'E6E6FA',
        'lavenderblush' => 'FFF0F5', 'lawngreen' => '7CFC00', 'lemonchiffon' => 'FFFACD', 'lightblue' => 'ADD8E6',
        'lightcoral' => 'F08080', 'lightcyan' => 'E0FFFF', 'lightgoldenrodyellow' => 'FAFAD2', 'lightgray' => 'D3D3D3',
        'lightgreen' => '90EE90', 'lightgrey' => 'D3D3D3', 'lightpink' => 'FFB6C1', 'lightsalmon' => 'FFA07A',
        'lightseagreen' => '20B2AA', 'lightskyblue' => '87CEFA', 'lightslategray' => '778899', 'lightslategrey' => '778899',
        'lightsteelblue' => 'B0C4DE', 'lightyellow' => 'FFFFE0', 'lime' => '00FF00', 'limegreen' => '32CD32',
        'linen' => 'FAF0E6', 'magenta' => 'FF00FF', 'maroon' => '800000', 'mediumaquamarine' => '66CDAA',
        'mediumblue' => '0000CD', 'mediumorchid' => 'BA55D3', 'mediumpurple' => '9370DB', 'mediumseagreen' => '3CB371',
        'mediumslateblue' => '7B68EE', 'mediumspringgreen' => '00FA9A', 'mediumturquoise' => '48D1CC',
        'mediumvioletred' => 'C71585', 'midnightblue' => '191970', 'mintcream' => 'F5FFFA', 'mistyrose' => 'FFE4E1',
        'moccasin' => 'FFE4B5', 'navajowhite' => 'FFDEAD', 'navy' => '000080', 'oldlace' => 'FDF5E6',
        'olive' => '808000', 'olivedrab' => '6B8E23', 'orange' => 'FFA500', 'orangered' => 'FF4500',
        'orchid' => 'DA70D6', 'palegoldenrod' => 'EEE8AA', 'palegreen' => '98FB98', 'paleturquoise' => 'AFEEEE',
        'palevioletred' => 'DB7093', 'papayawhip' => 'FFEFD5', 'peachpuff' => 'FFDAB9', 'peru' => 'CD853F',
        'pink' => 'FFC0CB', 'plum' => 'DDA0DD', 'powderblue' => 'B0E0E6', 'purple' => '800080',
        'rebeccapurple' => '663399', 'red' => 'FF0000', 'rosybrown' => 'BC8F8F', 'royalblue' => '4169E1',
        'saddlebrown' => '8B4513', 'salmon' => 'FA8072', 'sandybrown' => 'F4A460', 'seagreen' => '2E8B57',
        'seashell' => 'FFF5EE', 'sienna' => 'A0522D', 'silver' => 'C0C0C0', 'skyblue' => '87CEEB',
        'slateblue' => '6A5ACD', 'slategray' => '708090', 'slategrey' => '708090', 'snow' => 'FFFAFA',
        'springgreen' => '00FF7F', 'steelblue' => '4682B4', 'tan' => 'D2B48C', 'teal' => '008080',
        'thistle' => 'D8BFD8', 'tomato' => 'FF6347', 'turquoise' => '40E0D0', 'violet' => 'EE82EE',
        'wheat' => 'F5DEB3', 'white' => 'FFFFFF', 'whitesmoke' => 'F5F5F5', 'yellow' => 'FFFF00',
        'yellowgreen' => '9ACD32',
    ];

    /**
     * The colour as six upper-case hexadecimal digits, without `#`.
     *
     * Understands `#RGB`, `#RGBA`, `#RRGGBB`, `#RRGGBBAA` (with or without
     * the `#`; the alpha part is dropped), `rgb()` / `rgba()` with numbers
     * or percentages, and the CSS colour names.
     *
     * @return string|null null when the string is not a colour (including
     *                     `transparent`, `inherit`, an empty string…)
     */
    public static function toHex(string $color): ?string
    {
        $color = strtolower(trim($color));

        if ($color === '') {
            return null;
        }

        if (isset(self::NAMES[$color])) {
            return self::NAMES[$color];
        }

        if (preg_match('/^#?([0-9a-f]{3,8})$/', $color, $m) === 1) {
            $hex = $m[1];

            return match (strlen($hex)) {
                3, 4 => strtoupper($hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2]),
                6, 8 => strtoupper(substr($hex, 0, 6)),
                default => null,
            };
        }

        if (preg_match('/^rgba?\(\s*([^()]*?)\s*\)$/', $color, $m) === 1) {
            return self::functionalToHex($m[1]);
        }

        return null;
    }

    /**
     * The colour as red, green and blue components between 0 and 1.
     *
     * @return array{float, float, float}|null null when the string is not a colour
     */
    public static function toRgb(string $color): ?array
    {
        $bytes = self::toBytes($color);

        return $bytes === null ? null : [$bytes[0] / 255.0, $bytes[1] / 255.0, $bytes[2] / 255.0];
    }

    /**
     * The colour as red, green and blue components between 0 and 255.
     *
     * @return array{int<0, 255>, int<0, 255>, int<0, 255>}|null null when the string is not a colour
     */
    public static function toBytes(string $color): ?array
    {
        $hex = self::toHex($color);

        if ($hex === null) {
            return null;
        }

        return [
            self::byte((int) hexdec(substr($hex, 0, 2))),
            self::byte((int) hexdec(substr($hex, 2, 2))),
            self::byte((int) hexdec(substr($hex, 4, 2))),
        ];
    }

    /**
     * Arguments of `rgb()` / `rgba()`: `255, 128, 0`, `255 128 0 / 50%`,
     * `100%, 50%, 0%`. The alpha component is ignored.
     */
    private static function functionalToHex(string $arguments): ?string
    {
        $channels = preg_split('/[\s,\/]+/', $arguments, -1, PREG_SPLIT_NO_EMPTY);

        if ($channels === false || count($channels) < 3 || count($channels) > 4) {
            return null;
        }

        // The opacity is not kept, but it has to be one: what follows the
        // channels must not pass for a colour.
        if (isset($channels[3]) && preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)%?$/D', $channels[3]) !== 1) {
            return null;
        }

        $hex = '';

        foreach (array_slice($channels, 0, 3) as $channel) {
            if (preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+))(%?)$/D', $channel, $m) !== 1) {
                return null;
            }

            $value = (float) $m[1];

            if ($m[2] === '%') {
                $value = $value * 255 / 100;
            }

            $hex .= sprintf('%02X', self::byte((int) round($value)));
        }

        return $hex;
    }

    /**
     * @return int<0, 255>
     */
    private static function byte(int $value): int
    {
        return max(0, min(255, $value));
    }
}
