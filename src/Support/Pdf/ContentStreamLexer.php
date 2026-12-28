<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

/**
 * Tokenises a PDF content stream (ISO 32000-1 §7.8.2) into instructions:
 * one operator preceded by its operands.
 *
 * A content stream is a flat sequence of tokens separated by arbitrary
 * whitespace; physical lines carry no meaning. Producers lay them out very
 * differently — one operator per line (Word), several text objects per line
 * (TCPDF), or the whole page on a single line (minified output) — so any
 * line-based reading drops or misplaces text. Reading tokens in order is
 * the only layout-independent way to interpret a page.
 *
 * Operands are returned as [type, value] pairs:
 *  - ['num',  float]   number
 *  - ['str',  string]  literal string, raw bytes between the outer
 *                      parentheses with escape sequences left untouched
 *  - ['hex',  string]  hexadecimal string, digits only (whitespace removed)
 *  - ['name', string]  name, without the leading slash
 *  - ['arr',  list]    array of the scalar operands above (TJ, dash arrays)
 *
 * The lexer never throws: content streams found in the wild are routinely
 * damaged, so unbalanced delimiters are skipped and lexing resumes at the
 * next recognisable token.
 *
 * @internal
 *
 * @phpstan-type ScalarOperand array{0: 'num', 1: float}|array{0: 'str'|'hex'|'name', 1: string}
 * @phpstan-type Operand array{0: 'num', 1: float}|array{0: 'str'|'hex'|'name', 1: string}|array{0: 'arr', 1: list<array{0: 'num', 1: float}|array{0: 'str'|'hex'|'name', 1: string}>}
 */
final class ContentStreamLexer
{
    private const WHITESPACE = "\x00\t\n\x0C\r ";

    private const WHITESPACE_CHARS = ["\x00", "\t", "\n", "\x0C", "\r", ' '];

    /** What may stand between the angle brackets of a hexadecimal string. */
    private const HEX_STRING = self::WHITESPACE . '0123456789ABCDEFabcdef';

    /** Whitespace plus the delimiter characters that end a regular token. */
    private const TOKEN_END = "\x00\t\n\x0C\r ()<>[]{}/%";

    /**
     * No operator takes more than a few dozen operands, and no real array
     * comes close to this many items: past these bounds the stream is
     * damaged or hostile, and keeping everything would exhaust the memory.
     */
    private const MAX_OPERANDS = 256;

    private const MAX_ARRAY_ITEMS = 65536;

    /**
     * Parentheses remembered while the end of a string is looked for. A
     * string in a content stream is limited to 32 767 bytes (Annex C): one
     * with more unclosed parentheses than this is no string.
     */
    private const MAX_PENDING_PARENS = 0x40000;

    /**
     * A run of instructions that build paths, stroke or drop them, and set
     * the style of the lines. A longer one would reach PCRE's match limit.
     */
    private const LINE_WORK = '/\G(?:(?:[-+]?[0-9.]++[\x00\t\n\x0C\r ]++)*+[mlcvyhSsnwJjMi](?:[\x00\t\n\x0C\r ]++|\z)){1,200}+/';

    /**
     * @param  bool $textOnly the caller has no use for line work: drawings are made of hundreds
     *                        of thousands of such instructions, which are skipped together. Those
     *                        that end a path without filling it are replaced by a single `n`.
     * @return \Generator<int, array{0: string, 1: list<Operand>}> [operator, operands]
     */
    public static function instructions(string $stream, bool $textOnly = false): \Generator
    {
        $length = strlen($stream);
        $i = 0;

        /** @var list<Operand> $operands */
        $operands = [];
        /** @var list<ScalarOperand>|null $array Non-null while inside [ … ] */
        $array = null;
        $dictDepth = 0;
        $afterBeginImage = false;
        /** @var array<int, true> $deadParens '(' offsets known to be unbalanced */
        $deadParens = [];

        while (true) {
            $i += strspn($stream, self::WHITESPACE, $i);

            if ($i >= $length) {
                return;
            }

            $c = $stream[$i];
            $scalar = null;

            if ($textOnly && $operands === [] && $array === null && $dictDepth === 0
                && ($c <= '9' || $c === 'S' || $c === 's' || $c === 'h' || $c === 'n')
                && preg_match(self::LINE_WORK, $stream, $m, 0, $i) === 1) {
                $i += strlen($m[0]);
                $afterBeginImage = false;

                if (strpbrk($m[0], 'Ssn') !== false) {
                    yield ['n', []];
                }

                continue;
            }

            if ($c === '(') {
                $end = isset($deadParens[$i]) ? null : self::literalEnd($stream, $i, $length, $deadParens);

                if ($end === null) {
                    $i++;

                    continue;
                }

                $scalar = ['str', substr($stream, $i + 1, $end - $i - 2)];
                $i = $end;
            } elseif ($c === '<') {
                if (($stream[$i + 1] ?? '') === '<') {
                    $dictDepth++;
                    $i += 2;

                    continue;
                }

                // Only what can be part of a hex string is read, never all
                // the way to the next '>': stray '<' would each cross the
                // rest of the stream.
                $len = strspn($stream, self::HEX_STRING, $i + 1);
                $end = $i + 1 + $len;

                if (($stream[$end] ?? '') !== '>') {
                    $i++;

                    continue;
                }

                $scalar = ['hex', str_replace(self::WHITESPACE_CHARS, '', substr($stream, $i + 1, $len))];
                $i = $end + 1;
            } elseif ($c === '/') {
                $len = strcspn($stream, self::TOKEN_END, $i + 1);
                $scalar = ['name', substr($stream, $i + 1, $len)];
                $i += 1 + $len;
            } elseif ($c === '[') {
                $array ??= [];
                $i++;

                continue;
            } elseif ($c === ']') {
                if ($array !== null && $dictDepth === 0) {
                    $operands[] = ['arr', $array];
                }

                $array = null;
                $i++;

                continue;
            } elseif ($c === '>') {
                if (($stream[$i + 1] ?? '') === '>') {
                    $dictDepth = max(0, $dictDepth - 1);
                    $i++;
                }

                $i++;

                continue;
            } elseif ($c === '%') {
                $i += strcspn($stream, "\r\n", $i);

                continue;
            } elseif ($c === ')' || $c === '{' || $c === '}') {
                $i++;

                continue;
            } else {
                $len = strcspn($stream, self::TOKEN_END, $i);
                $word = substr($stream, $i, $len);
                $i += $len;

                if (is_numeric($word) && strpbrk($word, 'eE') === false) {
                    $number = (float) $word;
                    $scalar = ['num', is_finite($number) ? $number : 0.0];
                } elseif ($word === 'true' || $word === 'false' || $word === 'null') {
                    continue;
                } else {
                    // An operator. Only numbers, strings and names may sit
                    // inside an array or a dictionary, so reaching an
                    // operator while one is still open means the opening
                    // delimiter was stray: drop the nesting and carry on.
                    $array = null;
                    $dictDepth = 0;

                    if ($word === 'ID' && $afterBeginImage) {
                        $i = self::inlineImageEnd($stream, $i, $length);
                        $afterBeginImage = false;
                        $operands = [];

                        continue;
                    }

                    $afterBeginImage = $word === 'BI';

                    yield [$word, $operands];

                    $operands = [];

                    continue;
                }
            }

            if ($dictDepth > 0) {
                continue;
            }

            if ($array !== null) {
                if (count($array) < self::MAX_ARRAY_ITEMS) {
                    $array[] = $scalar;
                }
            } else {
                if (count($operands) >= self::MAX_OPERANDS) {
                    // Operators read their operands from the end.
                    $operands = array_slice($operands, -(self::MAX_OPERANDS >> 1));
                }

                $operands[] = $scalar;
            }
        }
    }

    /**
     * Finds the end of the literal string opening at $start.
     *
     * An escaped `\(` is text here, but once the string turns out to have
     * no end, the caller resumes right after $start and meets it again as
     * an opening parenthesis. It has no end either: nothing closes the one
     * that contains it.
     *
     * @param  array<int, true> $deadParens set to the offsets of every '('
     *                                      met that has no end, so that none
     *                                      of them is scanned twice
     * @return int|null offset just past the closing parenthesis
     */
    private static function literalEnd(string $stream, int $start, int $length, array &$deadParens): ?int
    {
        $open = [$start];
        /** @var array<int, list<int>> $escaped nesting level → offsets of the `\(` it contains */
        $escaped = [];
        $pending = 1;
        $i = $start + 1;

        while ($i < $length && $pending < self::MAX_PENDING_PARENS) {
            $i += strcspn($stream, '()\\', $i);

            if ($i >= $length) {
                break;
            }

            $c = $stream[$i];

            if ($c === '\\') {
                if (($stream[$i + 1] ?? '') === '(') {
                    $escaped[count($open)][] = $i + 1;
                    $pending++;
                }

                $i += 2;

                continue;
            }

            if ($c === '(') {
                $open[] = $i;
                $pending++;
            } else {
                $level = count($open);
                $pending -= 1 + count($escaped[$level] ?? []);
                unset($escaped[$level]);
                array_pop($open);

                if ($open === []) {
                    return $i + 1;
                }
            }

            $i++;
        }

        // Everything noted by an earlier scan lies before $start.
        $deadParens = array_fill_keys($open, true);

        foreach ($escaped as $offsets) {
            $deadParens += array_fill_keys($offsets, true);
        }

        return null;
    }

    /**
     * Skips the binary payload of an inline image (BI … ID <data> EI).
     *
     * @return int offset just past the EI operator, or the end of the data
     */
    private static function inlineImageEnd(string $stream, int $offset, int $length): int
    {
        $pattern = '/[\x00\t\n\x0C\r ]EI(?=[\x00\t\n\x0C\r ]|\z)/';

        if (preg_match($pattern, $stream, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            return $m[0][1] + strlen($m[0][0]);
        }

        return $length;
    }
}
