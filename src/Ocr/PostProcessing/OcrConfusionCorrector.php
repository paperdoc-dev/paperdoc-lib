<?php

declare(strict_types=1);

namespace Paperdoc\Ocr\PostProcessing;

use Paperdoc\Support\Cast;

/**
 * Layer 1 — Context-aware OCR character substitution.
 *
 * Fixes the most common OCR confusions using a confusion table
 * and context analysis (is the character inside a word or a number?).
 *
 * The built-in tables only act where the context gives the confusion away: most of
 * their entries also occur in correct text ("modern", "B12", "250GB"). Tables given
 * by the caller are applied as they are.
 */
class OcrConfusionCorrector implements PostProcessorInterface
{
    /**
     * Substitutions applied inside letter-only tokens (word context).
     * Key = wrong sequence, Value = replacement.
     *
     * @var array<int|string, string>
     */
    private array $wordSubstitutions;

    /**
     * Substitutions applied inside digit-heavy tokens (number context).
     *
     * @var array<int|string, string>
     */
    private array $digitSubstitutions;

    /**
     * Whole-text regex substitutions (ligatures, spacing, etc.).
     *
     * @var array<string, string>
     */
    private array $globalPatterns;

    private bool $customWordTable;

    private bool $customDigitTable;

    /** @var (\Closure(string): bool)|null */
    private ?\Closure $isKnownWord;

    /**
     * @param array<int|string, string>      $wordSubstitutions
     * @param array<int|string, string>      $digitSubstitutions
     * @param array<string, string>          $globalPatterns
     * @param (\Closure(string): bool)|null $isKnownWord Lexicon lookup of a lower-case word. The
     *        ambiguous built-in pairs (rn → m, vv → w, cI → d, 1 → l) are only corrected with its help.
     */
    public function __construct(
        array $wordSubstitutions = [],
        array $digitSubstitutions = [],
        array $globalPatterns = [],
        ?\Closure $isKnownWord = null,
    ) {
        $this->customWordTable = $wordSubstitutions !== [];
        $this->customDigitTable = $digitSubstitutions !== [];
        $this->isKnownWord = $isKnownWord;
        $this->wordSubstitutions = $wordSubstitutions !== [] ? $wordSubstitutions : self::defaultWordSubstitutions();
        $this->digitSubstitutions = $digitSubstitutions !== [] ? $digitSubstitutions : self::defaultDigitSubstitutions();
        $this->globalPatterns = $globalPatterns !== [] ? $globalPatterns : self::defaultGlobalPatterns();
    }

    public function getName(): string
    {
        return 'ocr_confusion';
    }

    /**
     * @param array<string, mixed> $context
     */
    public function process(string $text, array &$context): string
    {
        // Global regex patterns (ligatures, spacing, etc.)
        foreach ($this->globalPatterns as $pattern => $replacement) {
            $text = Cast::asString(preg_replace($pattern, $replacement, $text), $text);
        }

        // Token-level context-aware substitutions
        $text = Cast::asString(
            preg_replace_callback(
                '/\S+/u',
                fn (array $m): string => $this->correctToken(Cast::asString($m[0])),
                $text,
            ),
            $text,
        );

        return $text;
    }

    private function correctToken(string $token): string
    {
        $letters = Cast::asString(preg_replace('/[^\\p{L}]/u', '', $token));
        $digits = Cast::asString(preg_replace('/[^0-9]/', '', $token));

        $letterCount = mb_strlen($letters);
        $digitCount = strlen($digits);

        if ($letterCount === 0 && $digitCount === 0) {
            return $token;
        }

        if ($digitCount > $letterCount) {
            $token = $this->customDigitTable
                ? self::replaceAll($token, $this->digitSubstitutions)
                : $this->correctNumber($token);
        } elseif ($letterCount > $digitCount && $digitCount > 0) {
            $rules = array_filter($this->wordSubstitutions, self::isDigitRule(...), ARRAY_FILTER_USE_KEY);
            $token = $this->customWordTable
                ? self::replaceAll($token, $rules)
                : $this->correctDigitInWord($token, $rules);
        }

        if ($letterCount >= 3) {
            $rules = array_filter($this->wordSubstitutions, fn (int|string $from) => ! self::isDigitRule($from), ARRAY_FILTER_USE_KEY);
            $token = $this->customWordTable
                ? self::replaceAll($token, $rules)
                : $this->correctWord($token, $rules);
        }

        return $token;
    }

    /**
     * @param array<int|string, string> $rules
     */
    private static function replaceAll(string $token, array $rules): string
    {
        foreach ($rules as $from => $to) {
            $token = str_replace((string) $from, $to, $token);
        }

        return $token;
    }

    private static function isDigitRule(int|string $from): bool
    {
        return preg_match('/\d/', (string) $from) === 1;
    }

    private static function isAddress(string $token): bool
    {
        return preg_match('~@|://|^\W*www\.~i', $token) === 1;
    }

    /**
     * Letters among digits ("2O24", "12/O5/2024", "1.2S0,00").
     *
     * An O next to digits is a zero. The other letters belong to ordinary notations: litres
     * ("5l/100 km"), ordinals ("3o.2"), cable sizes ("3G1,5"), references ("12B34/5"). They are
     * only replaced when the whole token then reads as a date, a time, a year or an amount.
     */
    private function correctNumber(string $token): string
    {
        if (self::isAddress($token)) {
            return $token;
        }

        // Not the first zero of an octal literal ("0o755")
        $token = $this->toDigits('~(?<=\d)O+(?=\d|[.,:/]\d)|(?<=\d[.,:/])O+(?=\d)|(?<=[1-9]|\d\d)o+(?=\d)~', $token);

        // S, B and G need more than a year to give them away: "20B5" is a reference.
        $letters = preg_match('~\d[.,:/]\d~', $token) === 1 ? 'OolISBG' : 'OolI';
        $candidate = $this->toDigits("~(?<=\d)[{$letters}]+(?=\d)|(?<=\d[.,:/])[OolI]+(?=\d)|(?<=\d)[OolI]+(?=[:/]\d)~", $token);

        return $candidate !== $token
            && self::isNumericNotation($candidate)
            && preg_match('/^\P{N}*\d{1,2}G\d+(?:[.,]\d+)?\P{N}*$/u', $token) !== 1
                ? $candidate
                : $token;
    }

    private function toDigits(string $pattern, string $token): string
    {
        return Cast::asString(
            preg_replace_callback(
                $pattern,
                fn (array $m): string => strtr(Cast::asString($m[0]), $this->digitSubstitutions),
                $token,
            ),
            $token,
        );
    }

    /**
     * Whether a token is a whole year, amount with cents, time or date, punctuation aside.
     */
    private static function isNumericNotation(string $token): bool
    {
        $day = '(?:0?[1-9]|[12]\d|3[01])';
        $month = '(?:0?[1-9]|1[0-2])';

        return preg_match(
            '~^[^\p{L}\p{N}]*(?:'
            . '(?:19|20)\d{2}'
            . '|(?:\d{1,3}(?:[.,]\d{3})+|\d+)[.,]\d{2}'
            . '|(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?'
            . "|(?:{$day}([./-]){$month}|{$month}([./-]){$day})(?:\\1|\\2)(?:\d{4}|\d{2})"
            . ')[^\p{L}\p{N}]*$~u',
            $token,
        ) === 1;
    }

    /**
     * The only digit of a word, between two letters of the same case ("W0RLD" but not "HbA1c").
     *
     * A 1 is also a number inside a word ("v1beta", "sha1sum", "jan1er"): it is only corrected
     * when this gives a known word. In capitals it may stand for an I as well as for an L, and
     * is left alone.
     *
     * @param array<int|string, string> $rules
     */
    private function correctDigitInWord(string $token, array $rules): string
    {
        if (self::isAddress($token) || preg_match('/^\P{Nd}*?(\p{L}+\d\p{L}+)\P{Nd}*$/u', $token, $m) !== 1
            || preg_match_all('/\p{L}/u', $token) < 4
        ) {
            return $token;
        }

        foreach ($rules as $from => $to) {
            $from = (string) $from;
            if ($from !== '0' && ! $this->isKnown(str_replace($from, $to, $m[1]))) {
                continue;
            }

            $digit = preg_quote($from, '/');
            $token = Cast::asString(preg_replace("/(?<=\p{Ll}){$digit}(?=\p{Ll})/u", mb_strtolower($to), $token), $token);
            if (mb_strtoupper($to) === $to) {
                $token = Cast::asString(preg_replace("/(?<=\p{Lu}){$digit}(?=\p{Lu})/u", $to, $token), $token);
            }
        }

        return $token;
    }

    private function isKnown(string $word): bool
    {
        return $this->isKnownWord !== null && ($this->isKnownWord)(mb_strtolower($word));
    }

    /**
     * @param array<int|string, string> $rules
     */
    private function correctWord(string $token, array $rules): string
    {
        if (self::isAddress($token)) {
            return $token;
        }

        return Cast::asString(
            preg_replace_callback(
                '/\p{L}{3,}/u',
                function (array $m) use ($rules): string {
                    $word = Cast::asString($m[0]);

                    return $rules[$word] ?? $this->correctWithLexicon($word, $rules);
                },
                $token,
            ),
            $token,
        );
    }

    /**
     * An unknown word is replaced when undoing one confusion, or all of them, yields a known one.
     *
     * @param array<int|string, string> $rules
     */
    private function correctWithLexicon(string $word, array $rules): string
    {
        if ($this->isKnownWord === null || $this->isKnown($word)) {
            return $word;
        }

        foreach ($rules as $from => $to) {
            $from = (string) $from;
            if ($from === '') {
                continue;
            }

            $parts = explode($from, $word);
            $candidates = [];
            for ($i = 1, $count = count($parts); $i < $count; $i++) {
                $candidates[] = implode($from, array_slice($parts, 0, $i))
                    . $to . implode($from, array_slice($parts, $i));
            }
            if (count($candidates) > 1) {
                $candidates[] = implode($to, $parts);
            }

            foreach ($candidates as $candidate) {
                if ($this->isKnown($candidate)) {
                    return $candidate;
                }
            }
        }

        return $word;
    }

    // ──────────────────────────────────────────────────────────────
    //  Default confusion tables
    // ──────────────────────────────────────────────────────────────

    /** @return array<int|string, string> */
    public static function defaultWordSubstitutions(): array
    {
        return [
            // Digit→letter (when surrounded by letters)
            '0' => 'O',
            '1' => 'l',
            // Common character-pair confusions
            'rn' => 'm',
            'vv' => 'w',
            'cI' => 'd',
            'Iooking' => 'looking',
            'tbe' => 'the',
        ];
    }

    /** @return array<int|string, string> */
    public static function defaultDigitSubstitutions(): array
    {
        return [
            'O' => '0',
            'o' => '0',
            'l' => '1',
            'I' => '1',
            'S' => '5',
            'B' => '8',
            'G' => '6',
        ];
    }

    /** @return array<string, string> */
    public static function defaultGlobalPatterns(): array
    {
        return [
            // Broken ligatures
            '/\bﬁ/u'  => 'fi',
            '/\bﬂ/u'  => 'fl',
            '/\bﬀ/u'  => 'ff',
            '/\bﬃ/u'  => 'ffi',
            '/\bﬄ/u'  => 'ffl',
            // Stray pipe used as l or I inside words
            '/(?<=\\p{L})\|(?=\\p{L})/u' => 'l',
        ];
    }
}
