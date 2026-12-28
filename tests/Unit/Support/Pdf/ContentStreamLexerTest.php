<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Pdf\ContentStreamLexer;

class ContentStreamLexerTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: list<array{0: string, 1: mixed}>}>
     */
    private function lex(string $stream): array
    {
        return iterator_to_array(ContentStreamLexer::instructions($stream), false);
    }

    /**
     * @return list<string>
     */
    private function operators(string $stream): array
    {
        return array_map(static fn (array $instruction): string => $instruction[0], $this->lex($stream));
    }

    public function test_operands_are_attached_to_the_operator_that_follows_them(): void
    {
        $this->assertSame(
            [
                ['BT', []],
                ['Tf', [['name', 'F1'], ['num', 12.0]]],
                ['Td', [['num', 72.0], ['num', -700.5]]],
                ['Tj', [['str', 'Hello']]],
                ['ET', []],
            ],
            $this->lex("BT\n/F1 12 Tf\n72 -700.5 Td\n(Hello) Tj\nET"),
        );
    }

    public function test_physical_lines_carry_no_meaning(): void
    {
        $multiLine = "q\n1 0 0 1 10 20 cm\nBT\n/F1 12 Tf\n(A) Tj\nET\nQ\nBT\n(B) Tj\nET";
        $singleLine = 'q 1 0 0 1 10 20 cm BT /F1 12 Tf (A) Tj ET Q BT (B) Tj ET';
        $crLf = str_replace("\n", "\r\n", $multiLine);

        $this->assertSame($this->lex($multiLine), $this->lex($singleLine));
        $this->assertSame($this->lex($multiLine), $this->lex($crLf));
    }

    public function test_tokens_need_no_whitespace_between_delimiters(): void
    {
        $this->assertSame(
            [
                ['TJ', [['arr', [['str', 'a'], ['num', -20.0], ['str', 'b'], ['hex', '0041']]]]],
                ['Tj', [['str', 'c']]],
                ['Tf', [['name', 'F1'], ['num', 9.5]]],
            ],
            $this->lex('[(a)-20(b)<0041>]TJ(c)Tj/F1 9.5 Tf'),
        );
    }

    public function test_literal_string_keeps_nested_and_escaped_parentheses_and_line_breaks(): void
    {
        $instructions = $this->lex("(a (nested) b \\) c \\\\) Tj (two\nlines) Tj");

        $this->assertSame('a (nested) b \\) c \\\\', $instructions[0][1][0][1]);
        $this->assertSame("two\nlines", $instructions[1][1][0][1]);
    }

    public function test_operator_keywords_inside_a_string_are_not_operators(): void
    {
        $this->assertSame(['BT', 'Tj', 'ET'], $this->operators('BT (BT ET Tj Q q) Tj ET'));
    }

    public function test_hex_string_ignores_embedded_whitespace(): void
    {
        $this->assertSame([['Tj', [['hex', '00480069']]]], $this->lex("<0048 00\n69> Tj"));
        $this->assertSame([['Tj', [['hex', '']]]], $this->lex('<> Tj'));
    }

    public function test_quote_operators_and_starred_operators_are_recognised(): void
    {
        $this->assertSame(
            ['T*', "'", '"', 'f*', 'B*', 'W*', 'n'],
            $this->operators("T* (a) ' 1 2 (b) \" f* B* W* n"),
        );
    }

    public function test_numbers_in_every_pdf_notation(): void
    {
        $this->assertSame(
            [['cm', [['num', 1.0], ['num', -0.5], ['num', 0.5], ['num', 4.0], ['num', 0.0], ['num', -3.0]]]],
            $this->lex('+1 -.5 .5 4. 0 -3 cm'),
        );
    }

    public function test_comments_are_skipped(): void
    {
        $this->assertSame(['BT', 'ET'], $this->operators("BT % (not a string) Tj\nET % trailing"));
    }

    public function test_marked_content_dictionary_is_skipped_as_a_whole(): void
    {
        $instructions = $this->lex('/Span << /MCID 0 /Lang (en-US) /K [1 2] /Nested << /A 1 >> >> BDC (x) Tj EMC');

        $this->assertSame(['BDC', 'Tj', 'EMC'], array_column($instructions, 0));
        $this->assertSame([['name', 'Span']], $instructions[0][1]);
        $this->assertSame([['str', 'x']], $instructions[1][1]);
    }

    public function test_inline_image_data_is_skipped(): void
    {
        $binary = "\x00(BT (ghost) Tj ET [ << \xFF\\";
        $stream = "BT (before) Tj ET\nBI /W 2 /H 2 /BPC 8 /CS /G ID {$binary}\nEI\nBT (after) Tj ET";

        $instructions = $this->lex($stream);

        $this->assertSame(['BT', 'Tj', 'ET', 'BI', 'BT', 'Tj', 'ET'], array_column($instructions, 0));
        $this->assertSame('before', $instructions[1][1][0][1]);
        $this->assertSame('after', $instructions[5][1][0][1]);
    }

    public function test_unterminated_inline_image_consumes_the_rest_without_failing(): void
    {
        $this->assertSame(['BT', 'ET', 'BI'], $this->operators("BT ET BI /W 1 ID \x00\x01\x02 no end marker"));
    }

    public function test_unbalanced_delimiters_do_not_swallow_the_following_operators(): void
    {
        // The first "(" never closes: only that byte is dropped, the text
        // object that follows is still read.
        $instructions = $this->lex('( stray BT (kept) Tj ET');
        $this->assertSame(['stray', 'BT', 'Tj', 'ET'], array_column($instructions, 0));
        $this->assertSame([['str', 'kept']], $instructions[2][1]);

        $instructions = $this->lex('[ 1 2 BT (kept) Tj ET');
        $this->assertSame(['BT', 'Tj', 'ET'], array_column($instructions, 0));
        $this->assertSame([['str', 'kept']], $instructions[1][1]);

        $instructions = $this->lex('<< /A 1 BT (kept) Tj ET');
        $this->assertSame(['BT', 'Tj', 'ET'], array_column($instructions, 0));
        $this->assertSame([['str', 'kept']], $instructions[1][1]);

        $this->assertSame(['BT', 'Tj', 'ET'], $this->operators('] >> ) > } BT (ok) Tj ET'));

        // Not a hex string: the bytes are read as ordinary tokens and the
        // operand of Tj is still the string that precedes it.
        $instructions = $this->lex('BT <zz> (ok) Tj ET');
        $this->assertSame(['BT', 'zz', 'Tj', 'ET'], array_column($instructions, 0));
        $this->assertSame([['str', 'ok']], $instructions[2][1]);
    }

    public function test_many_unbalanced_parentheses_are_lexed_in_linear_time(): void
    {
        // Each stray "(" would otherwise trigger a scan to the end of the
        // data: 200 000² byte comparisons never finish.
        $stream = str_repeat('( ', 200_000) . 'BT (ok) Tj ET';

        $instructions = $this->lex($stream);

        $this->assertSame('ET', $instructions[count($instructions) - 1][0]);
    }

    public function test_runaway_operand_lists_are_bounded(): void
    {
        // Ten million stray numbers must not be kept in memory waiting for
        // an operator; the operator still gets the operands next to it.
        $instructions = $this->lex(str_repeat('7 ', 300_000) . '1 0 0 1 10 20 cm');

        $this->assertCount(1, $instructions);
        $this->assertLessThanOrEqual(256, count($instructions[0][1]));
        $this->assertSame(
            [['num', 1.0], ['num', 0.0], ['num', 0.0], ['num', 1.0], ['num', 10.0], ['num', 20.0]],
            array_slice($instructions[0][1], -6),
        );

        $instructions = $this->lex('[' . str_repeat('1 ', 100_000) . '] TJ');

        $this->assertLessThanOrEqual(65536, count($instructions[0][1][0][1]));
    }

    public function test_non_pdf_number_notations_are_not_numbers(): void
    {
        // PDF has no exponent notation; a 400-digit integer overflows.
        $instructions = $this->lex('1e400 Tj ' . str_repeat('9', 400) . ' Tf');

        $this->assertSame(['1e400', 'Tj', 'Tf'], array_column($instructions, 0));
        $this->assertSame([['num', 0.0]], $instructions[2][1]);
    }

    public function test_empty_and_whitespace_only_streams_yield_nothing(): void
    {
        $this->assertSame([], $this->lex(''));
        $this->assertSame([], $this->lex(" \r\n\t\x00\x0C "));
        $this->assertSame([], $this->lex('1 2 3'), 'operands without an operator are not an instruction');
    }

    public function test_line_work_can_be_left_out(): void
    {
        $line = "0.5 w 1 J [3 2] 0 d 10 20 m\n30.5 -40 l 1 2 3 4 5 6 c h S\n";
        $stream = str_repeat($line, 500) . "1 0 0 RG 5 5 10 10 re f q BT (S n m) Tj 1 2 Td ET n Q\n10 10 re W n";

        $operators = [];

        foreach (ContentStreamLexer::instructions($stream, true) as [$operator, $operands]) {
            $operators[] = $operator . count($operands);
        }

        $this->assertSame(
            ['RG3', 're4', 'f0', 'q0', 'BT0', 'Tj1', 'Td2', 'ET0', 'n0', 'Q0', 're2', 'W0', 'n0'],
            array_values(array_slice($operators, (int) array_search('RG3', $operators, true))),
        );
        $this->assertSame(['d2', 'n0'], array_values(array_unique(array_slice($operators, 0, -13))));
    }
}
