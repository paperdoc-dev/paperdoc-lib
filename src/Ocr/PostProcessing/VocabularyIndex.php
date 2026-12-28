<?php

declare(strict_types=1);

namespace Paperdoc\Ocr\PostProcessing;

/**
 * Finds the words of a vocabulary that are within a few edits of a given word.
 *
 * Distances count characters, not bytes: one wrong accented or Cyrillic letter is one edit.
 *
 * @internal
 */
final class VocabularyIndex
{
    /** Byte values that ASCII leaves free for distance(). Pairs of words too long for them are run-on text. */
    private const SPARE_CODES = 128;

    private const MAX_REMEMBERED = 10_000;

    /** @var list<string>|null Characters used by the vocabulary */
    private ?array $alphabet = null;

    /** @var array<int, array<array-key, string>>|null Words by length, with their encode() form */
    private ?array $byLength = null;

    /** @var array<array-key, string>|null Byte that stands for each multibyte character of the vocabulary */
    private ?array $codes = null;

    /** @var array<array-key, int>|null Position of each word */
    private ?array $positions = null;

    /** @var array<string, list<array{string, int}>> */
    private array $remembered = [];

    /**
     * @param array<array-key, int> $vocabulary Words are the keys
     */
    public function __construct(private readonly array $vocabulary) {}

    /**
     * The words within $maxDistance edits, the word itself excluded, in vocabulary order.
     *
     * @return list<array{string, int}> Word and distance
     */
    public function neighbours(string $word, int $maxDistance): array
    {
        $length = mb_strlen($word);
        if ($maxDistance < 1 || $length === 0 || 2 * $length + $maxDistance > self::SPARE_CODES) {
            return [];
        }

        $key = $maxDistance . ' ' . $word;
        if (isset($this->remembered[$key])) {
            return $this->remembered[$key];
        }

        // Trying every possible edit beats reading the vocabulary, unless the alphabet is huge (Han).
        $found = $maxDistance === 1 && 2 * $length * count($this->alphabet()) < count($this->vocabulary)
            ? $this->probe($word)
            : $this->scan($word, $length, $maxDistance);

        if (count($found) > 1) {
            $positions = $this->positions ??= array_flip(array_keys($this->vocabulary));
            usort($found, fn (array $a, array $b): int => $positions[$a[0]] <=> $positions[$b[0]]);
        }

        if (count($this->remembered) >= self::MAX_REMEMBERED) {
            $this->remembered = [];
        }

        return $this->remembered[$key] = $found;
    }

    /**
     * @return list<array{string, int}>
     */
    private function probe(string $word): array
    {
        $letters = mb_str_split($word);
        $found = [];

        for ($i = 0, $length = count($letters); $i <= $length; $i++) {
            $head = implode('', array_slice($letters, 0, $i));
            $tail = implode('', array_slice($letters, $i));
            $candidates = [];

            foreach ($this->alphabet() as $letter) {
                $candidates[] = $head . $letter . $tail;
            }
            if ($i < $length) {
                $rest = substr($tail, strlen($letters[$i]));
                $candidates[] = $head . $rest;
                foreach ($this->alphabet() as $letter) {
                    $candidates[] = $head . $letter . $rest;
                }
            }

            foreach ($candidates as $candidate) {
                if ($candidate !== $word && isset($this->vocabulary[$candidate])) {
                    $found[$candidate] = [$candidate, 1];
                }
            }
        }

        return array_values($found);
    }

    /**
     * @return list<array{string, int}>
     */
    private function scan(string $word, int $length, int $maxDistance): array
    {
        if ($this->byLength === null) {
            $this->byLength = [];
            foreach (array_keys($this->vocabulary) as $candidate) {
                $this->byLength[mb_strlen((string) $candidate)][$candidate] = $this->encode((string) $candidate);
            }
        }

        $encoded = $this->encode($word);
        $found = [];
        for ($l = max(0, $length - $maxDistance); $l <= $length + $maxDistance; $l++) {
            foreach ($this->byLength[$l] ?? [] as $candidate => $encodedCandidate) {
                // Never more than the real distance, and far cheaper: few words get past it.
                if (levenshtein($encoded, $encodedCandidate) > $maxDistance) {
                    continue;
                }

                $distance = self::distance($word, (string) $candidate);
                if ($distance >= 1 && $distance <= $maxDistance) {
                    $found[] = [(string) $candidate, $distance];
                }
            }
        }

        return $found;
    }

    /**
     * The word with one byte per character. Characters may share a byte, when there are more
     * of them than bytes or when the vocabulary does not use them.
     */
    private function encode(string $word): string
    {
        if (preg_match('/[\x80-\xFF]/', $word) !== 1) {
            return $word;
        }

        if ($this->codes === null) {
            $this->codes = [];
            foreach ($this->alphabet() as $letter) {
                if (strlen($letter) > 1) {
                    $this->codes[$letter] = chr(0x80 + count($this->codes) % 0x80);
                }
            }
        }

        $bytes = '';
        foreach (mb_str_split($word) as $letter) {
            $bytes .= $this->codes[$letter] ?? $letter[0];
        }

        return $bytes;
    }

    /**
     * Levenshtein distance in characters.
     *
     * The native function compares bytes: each multibyte character is given a byte of its own
     * first.
     */
    private static function distance(string $a, string $b): int
    {
        if (preg_match('/[\x80-\xFF]/', $a . $b) !== 1) {
            return levenshtein($a, $b);
        }

        $codes = [];
        foreach (mb_str_split($a . $b) as $letter) {
            if (strlen($letter) > 1 && ! isset($codes[$letter])) {
                $codes[$letter] = chr(0x80 + count($codes) % 0x80);
            }
        }

        return levenshtein(strtr($a, $codes), strtr($b, $codes));
    }

    /**
     * @return list<string>
     */
    private function alphabet(): array
    {
        if ($this->alphabet === null) {
            $letters = [];
            foreach (array_chunk(array_keys($this->vocabulary), 1000) as $words) {
                $text = mb_scrub(implode('', $words));
                $letters += array_flip(str_split((string) preg_replace('/[\x80-\xFF]+/', '', count_chars($text, 3))));
                preg_match_all('/[^\x00-\x7F]/u', $text, $multibyte);
                $letters += array_flip($multibyte[0]);
            }
            $this->alphabet = array_map(strval(...), array_keys($letters));
        }

        return $this->alphabet;
    }
}
