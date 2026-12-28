<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\ContentStreamLexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Delimiters without a counterpart: each byte is read a bounded number of
 * times, and what surrounds them is lexed as if they were not there.
 */
class ContentStreamLexerStrayDelimitersTest extends TestCase
{
    /**
     * Milliseconds when each byte is read once or twice; reading to the end
     * from each delimiter would take from several seconds to a minute.
     */
    #[DataProvider('repeatedDelimiters')]
    public function test_stray_delimiters_are_lexed_in_linear_time(string $before, string $repeated, string $after): void
    {
        $stream = $before . str_repeat($repeated, 40_000) . $after . "\n(Hello) Tj";
        $start = microtime(true);
        $last = null;

        foreach (ContentStreamLexer::instructions($stream) as $last) {
            // Only the last instruction matters.
        }

        $this->assertSame(['Tj', [['str', 'Hello']]], [$last[0] ?? null, array_slice($last[1] ?? [], -1)]);
        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function repeatedDelimiters(): array
    {
        return [
            'escaped parentheses in a string without an end' => ['(', '\\(', ''],
            'escaped parentheses in nested strings without an end' => ['', '(\\(', ''],
            'escaped and closed ones' => ['(', '(\\()\\(', ''],
            'angle brackets with a far counterpart' => ['', '<z ', '>'],
            'hexadecimal strings without an end' => ['', '<41 ', ' z>'],
        ];
    }

    public function test_memory_stays_bounded(): void
    {
        $stream = str_repeat('(', 2_000_000);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        foreach (ContentStreamLexer::instructions($stream) as $instruction) {
            $this->fail('no instruction expected, got ' . $instruction[0]);
        }

        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * @param list<array{0: string, 1: list<mixed>}> $expected
     */
    #[DataProvider('damagedStreams')]
    public function test_what_surrounds_a_stray_delimiter_is_read(string $stream, array $expected): void
    {
        $this->assertSame($expected, iterator_to_array(ContentStreamLexer::instructions($stream), false));
    }

    /**
     * @return array<string, array{string, list<array{0: string, 1: list<mixed>}>}>
     */
    public static function damagedStreams(): array
    {
        $hello = ['Tj', [['str', 'Hello']]];

        return [
            'string after a string without an end' => ['(a \\( (Hello) Tj', [['a', []], ['\\', []], $hello]],
            'backslash outside of a string' => ['\\(Hello) Tj', [['\\', []], $hello]],
            'escaped parentheses of a string that ends' => ['(a \\( b \\) c) Tj', [['Tj', [['str', 'a \\( b \\) c']]]]],
            'angle bracket that opens no string' => ['<z (Hello) Tj <41>', [['z', []], $hello]],
            'hexadecimal string with spaces' => ["<48 65\n6C> Tj", [['Tj', [['hex', '48656C']]]]],
            'empty hexadecimal string' => ['<> Tj', [['Tj', [['hex', '']]]]],
        ];
    }
}
