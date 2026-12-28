<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Pdf\StreamFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\LimitsMemory;

class StreamFiltersTest extends TestCase
{
    use LimitsMemory;

    private const TEXT = 'BT /F1 12 Tf 72 700 Td (Filtered content) Tj ET';

    /**
     * @param list<string> $names
     */
    #[DataProvider('encoded')]
    public function test_standard_filters(string $data, array $names, string $expected = self::TEXT): void
    {
        $this->assertSame([$expected, []], StreamFilters::decode($data, StreamFilters::chain($names, [])));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2?: string}>
     */
    public static function encoded(): array
    {
        $flate = (string) gzcompress(self::TEXT);

        return [
            'none' => [self::TEXT, []],
            'Flate' => [$flate, ['FlateDecode']],
            'Flate, followed by a line end' => [$flate . "\r\n", ['FlateDecode']],
            'Flate, wrong checksum' => [substr($flate, 0, -4) . 'abcd', ['FlateDecode']],
            'Flate, no header' => [(string) gzdeflate(self::TEXT), ['FlateDecode']],
            'Flate, stored as plain text' => [self::TEXT, ['FlateDecode']],
            'abbreviated names' => [bin2hex($flate) . '>', ['AHx', 'Fl']],
            'hexadecimal, odd number of digits' => ["48 65\n6C6c 6F2>", ['ASCIIHexDecode'], 'Hello '],
            'ASCII85' => ['87cURD]i,"Ebo80~>', ['ASCII85Decode'], 'Hello World!'],
            'ASCII85, zeros and a short group' => ["<~z87\ncUR~>", ['ASCII85Decode'], "\0\0\0\0Hell"],
            'run length' => ["\x02abc\xFEx\x00d\x80ignored", ['RunLengthDecode'], 'abcxxxd'],
            // Example of the TIFF and PDF specifications (§7.4.4.2).
            'LZW' => ["\x80\x0B\x60\x50\x22\x0C\x0C\x85\x01", ['LZWDecode'], '-----A---B'],
        ];
    }

    public function test_lzw_codes_grow_with_the_table(): void
    {
        $text = '';

        for ($i = 0; $i < 3000; $i++) {
            $text .= chr(32 + ($i * $i) % 90) . chr(32 + $i % 90);
        }

        foreach ([1, 0] as $earlyChange) {
            [$decoded] = StreamFilters::decode(
                self::lzwEncode($text, $earlyChange),
                StreamFilters::chain(['LZWDecode'], [['EarlyChange' => (string) $earlyChange]]),
            );

            $this->assertSame($text, $decoded, "EarlyChange {$earlyChange}");
        }
    }

    public function test_damaged_data_is_read_up_to_the_damage(): void
    {
        $text = '';

        for ($i = 0; $i < 20_000; $i++) {
            $text .= "{$i} " . md5((string) $i) . "\n";
        }

        $flate = (string) gzcompress($text);

        $cut = StreamFilters::inflate(substr($flate, 0, intdiv(strlen($flate), 2)));
        $this->assertGreaterThan(strlen($text) * 0.45, strlen($cut));
        $this->assertStringStartsWith($cut, $text);

        // One wrong byte: what comes before it is intact.
        $at = intdiv(strlen($flate), 2);
        $flate[$at] = ~$flate[$at];
        $damaged = StreamFilters::inflate($flate);
        $common = strspn($damaged ^ substr($text, 0, strlen($damaged)), "\0");
        $this->assertGreaterThan(strlen($text) * 0.45, $common);
    }

    public function test_only_the_beginning_is_decoded_when_that_is_enough(): void
    {
        $bomb = (string) gzcompress(str_repeat('A', 50_000_000));

        $before = memory_get_usage();
        memory_reset_peak_usage();

        [$data] = StreamFilters::decode($bomb, StreamFilters::chain(['FlateDecode'], []), 10);

        $this->assertSame('AAAAAAAAAA', $data);
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
    }

    #[DataProvider('bombs')]
    public function test_data_that_would_fill_the_memory_is_refused(string $data, string $filter): void
    {
        $limit = (string) ini_get('memory_limit');
        $this->leaveMemory(48);

        try {
            $this->expectException(ParserException::class);
            $this->expectExceptionMessage('too large');
            StreamFilters::decode($data, StreamFilters::chain([$filter], []));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bombs(): array
    {
        return [
            'Flate' => [(string) gzcompress(str_repeat('A', 40_000_000)), 'FlateDecode'],
            'Flate, damaged at the end' => [substr((string) gzcompress(str_repeat('A', 40_000_000)), 0, -6), 'FlateDecode'],
            'run length' => [str_repeat("\x81A", 320_000), 'RunLengthDecode'],
        ];
    }

    #[DataProvider('predictors')]
    public function test_predictors(string $data, array $parameters, string $expected): void
    {
        [$decoded, $left] = StreamFilters::decode(
            (string) gzcompress($data),
            StreamFilters::chain(['FlateDecode'], [$parameters]),
        );

        $this->assertSame([], $left);
        $this->assertSame(bin2hex($expected), bin2hex($decoded));
    }

    /**
     * @return array<string, array{string, array<string, string>, string}>
     */
    public static function predictors(): array
    {
        $png = ['Predictor' => '15', 'Columns' => '4'];

        return [
            'PNG, one filter per row' => [
                "\x00\x01\x02\x03\x04" . "\x01\x01\x01\x01\x01" . "\x02\x01\x01\x01\x01" . "\x03\x01\x01\x01\x01" . "\x04\x01\x01\x01\x01",
                $png,
                "\x01\x02\x03\x04" . "\x01\x02\x03\x04" . "\x02\x03\x04\x05" . "\x02\x03\x04\x05" . "\x03\x04\x05\x06",
            ],
            'PNG, pixels of three bytes' => [
                "\x01\x0A\x14\x1E\x01\x02\x03",
                ['Predictor' => '11', 'Columns' => '2', 'Colors' => '3'],
                "\x0A\x14\x1E\x0B\x16\x21",
            ],
            'PNG, last row cut short' => ["\x02\x01\x02\x03\x04\x02\x01", $png, "\x01\x02\x03\x04\x02"],
            'TIFF' => [
                "\x01\x02\x01\x01\xFF\x00",
                ['Predictor' => '2', 'Columns' => '3', 'Colors' => '2'],
                "\x01\x02\x02\x03\x01\x03",
            ],
            'no predictor' => ['abcd', ['Predictor' => '1', 'Columns' => '4'], 'abcd'],
        ];
    }

    public function test_image_filters_are_left_to_the_caller(): void
    {
        $filters = StreamFilters::chain(['ASCIIHexDecode', 'DCTDecode'], []);

        $this->assertSame(["\xFF\xD8", [['DCTDecode', []]]], StreamFilters::decode('FFD8>', $filters));
    }

    #[DataProvider('absurdRows')]
    public function test_absurd_row_sizes(string $columns, string $colors, string $depth): void
    {
        $parameters = ['Predictor' => '12', 'Columns' => $columns, 'Colors' => $colors, 'BitsPerComponent' => $depth];

        $this->assertSame(0, StreamFilters::rowBytes($parameters));
        // The step cannot be undone, and is reported as such.
        [, $left] = StreamFilters::decode('data', [[StreamFilters::PREDICTOR, $parameters]]);
        $this->assertCount(1, $left);
    }

    /**
     * @return list<array{string, string, string}>
     */
    public static function absurdRows(): array
    {
        return [['0', '1', '8'], ['99999999999', '1', '8'], ['1', '0', '8'], ['1', '1', '0'], ['1', '1', '7']];
    }

    private static function lzwEncode(string $text, int $early): string
    {
        $bits = '';
        $width = 9;
        $table = array_flip(array_map('chr', range(0, 255)));
        $next = 258;
        $bits .= str_pad(decbin(256), $width, '0', STR_PAD_LEFT);
        $word = '';

        foreach (str_split($text) as $char) {
            if (isset($table[$word . $char])) {
                $word .= $char;

                continue;
            }

            $bits .= str_pad(decbin($table[$word]), $width, '0', STR_PAD_LEFT);

            if ($next < 4095) {
                $table[$word . $char] = $next++;
                // The decoder is one entry behind.
                $known = $next - 1 + $early;
                $width = $known >= 2048 ? 12 : ($known >= 1024 ? 11 : ($known >= 512 ? 10 : 9));
            } else {
                $bits .= str_pad(decbin(256), $width, '0', STR_PAD_LEFT);
                $table = array_flip(array_map('chr', range(0, 255)));
                $next = 258;
                $width = 9;
            }

            $word = $char;
        }

        $bits .= str_pad(decbin($table[$word]), $width, '0', STR_PAD_LEFT);
        // Reading the last word adds an entry too.
        $known = $next + $early;
        $width = $known >= 2048 ? 12 : ($known >= 1024 ? 11 : ($known >= 512 ? 10 : 9));
        $bits .= str_pad(decbin(257), $width, '0', STR_PAD_LEFT);

        return implode('', array_map(
            static fn (string $byte): string => chr((int) bindec(str_pad($byte, 8, '0')) & 0xFF),
            str_split($bits, 8),
        ));
    }
}
