<?php

declare(strict_types=1);

namespace Paperdoc\Ocr\PostProcessing;

use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Support\Cast;

/**
 * Layer 3 — N-gram language model for contextual coherence.
 *
 * Train the model on your own corpus, save/load it,
 * and use it to score OCR words in context and pick better alternatives.
 *
 * Usage:
 *   $scorer = new NgramScorer();
 *   $scorer->train(file_get_contents('corpus.txt'));
 *   $scorer->saveModel('/path/to/model.json');
 *
 * Later:
 *   $scorer = NgramScorer::loadModel('/path/to/model.json');
 *   $pipeline->addLayer($scorer);
 */
class NgramScorer implements PostProcessorInterface
{
    /** @var array<string, int>  bigram "w1 w2" → count */
    private array $bigrams = [];

    /** @var array<string, int>  unigram "w" → count */
    private array $unigrams = [];

    private int $totalBigrams = 0;

    private int $totalUnigrams = 0;

    /** Minimum ratio current→candidate to accept a replacement */
    private float $minScoreRatio;

    /** Maximum Levenshtein distance for candidate generation */
    private int $maxEditDistance;

    /** Absolute minimum score a candidate must reach (prevents noise) */
    private float $minAbsoluteScore;

    /** @var array<string, mixed> Words that must never be replaced (e.g. from spell dictionary) */
    private array $protectedWords = [];

    /** Built on demand; reset by train(). */
    private ?VocabularyIndex $index = null;

    public function __construct(
        float $minScoreRatio = 3.0,
        int $maxEditDistance = 1,
        float $minAbsoluteScore = 0.0,
    ) {
        $this->minScoreRatio = $minScoreRatio;
        $this->maxEditDistance = $maxEditDistance;
        $this->minAbsoluteScore = $minAbsoluteScore;
    }

    public function setMinScoreRatio(float $ratio): self
    {
        $this->minScoreRatio = $ratio;

        return $this;
    }

    public function setMaxEditDistance(int $distance): self
    {
        $this->maxEditDistance = $distance;

        return $this;
    }

    /**
     * Mark words as protected — they will never be replaced.
     *
     * @param array<string, mixed> $words  Keys = lowercase words
     */
    public function setProtectedWords(array $words): self
    {
        $this->protectedWords = $words;

        return $this;
    }

    public function getName(): string
    {
        return 'ngram_scorer';
    }

    /** @return array{unique_unigrams: int, unique_bigrams: int, total_unigrams: int, total_bigrams: int} */
    public function getStats(): array
    {
        return [
            'unique_unigrams' => count($this->unigrams),
            'unique_bigrams'  => count($this->bigrams),
            'total_unigrams'  => $this->totalUnigrams,
            'total_bigrams'   => $this->totalBigrams,
        ];
    }

    // ──────────────────────────────────────────────────────────────
    //  Training
    // ──────────────────────────────────────────────────────────────

    public function train(string $text): void
    {
        $this->index = null;
        $words = $this->tokenize($text);

        foreach ($words as $w) {
            $this->unigrams[$w] = ($this->unigrams[$w] ?? 0) + 1;
            $this->totalUnigrams++;
        }

        for ($i = 0, $len = count($words) - 1; $i < $len; $i++) {
            $key = $words[$i] . ' ' . $words[$i + 1];
            $this->bigrams[$key] = ($this->bigrams[$key] ?? 0) + 1;
            $this->totalBigrams++;
        }
    }

    public function saveModel(string $path): void
    {
        $data = [
            'unigrams'       => $this->unigrams,
            'bigrams'        => $this->bigrams,
            'totalUnigrams'  => $this->totalUnigrams,
            'totalBigrams'   => $this->totalBigrams,
        ];

        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    public static function loadModel(string $path): self
    {
        if (! file_exists($path)) {
            throw new PaperdocException("N-gram model not found: {$path}");
        }

        $data = Cast::asMap(json_decode(Cast::asString(file_get_contents($path)), true));
        $instance = new self;
        $instance->unigrams = self::intMap($data['unigrams'] ?? null);
        $instance->bigrams = self::intMap($data['bigrams'] ?? null);
        $instance->totalUnigrams = Cast::asInt($data['totalUnigrams'] ?? 0);
        $instance->totalBigrams = Cast::asInt($data['totalBigrams'] ?? 0);

        return $instance;
    }

    // ──────────────────────────────────────────────────────────────
    //  Scoring
    // ──────────────────────────────────────────────────────────────

    /**
     * Score a bigram. Higher = more likely to appear together.
     */
    public function scoreBigram(string $w1, string $w2): float
    {
        $key = mb_strtolower($w1) . ' ' . mb_strtolower($w2);
        $bigramCount = $this->bigrams[$key] ?? 0;
        $unigramCount = $this->unigrams[mb_strtolower($w1)] ?? 0;

        if ($unigramCount === 0) {
            return 0.0;
        }

        return $bigramCount / $unigramCount;
    }

    /**
     * Score a word in isolation (unigram probability).
     */
    public function scoreWord(string $word): float
    {
        if ($this->totalUnigrams === 0) {
            return 0.0;
        }

        return ($this->unigrams[mb_strtolower($word)] ?? 0) / $this->totalUnigrams;
    }

    public function isKnownWord(string $word): bool
    {
        return isset($this->unigrams[mb_strtolower($word)]);
    }

    // ──────────────────────────────────────────────────────────────
    //  Processing
    // ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $context
     */
    public function process(string $text, array &$context): string
    {
        if ($this->totalUnigrams === 0) {
            return $text;
        }

        $lines = explode("\n", $text);
        $result = [];

        foreach ($lines as $line) {
            $result[] = $this->processLine($line, $context);
        }

        return implode("\n", $result);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function processLine(string $line, array &$context): string
    {
        // Words as tokenize() sees them, so that lookups agree with the trained model;
        // whatever surrounds them stays in place.
        preg_match_all('/\p{L}(?:[\p{L}\']*\p{L})?/u', $line, $matches, PREG_OFFSET_CAPTURE);
        $words = array_column($matches[0], 0);

        if (count($words) < 2) {
            return $line;
        }

        $result = '';
        $end = 0;

        // Try to improve unknown words using bigram context
        foreach ($matches[0] as $j => [$word, $offset]) {
            if (mb_strlen(str_replace("'", '', $word)) < 4 || $this->isRecognised($word)) {
                continue;
            }

            if (self::looksLikeProperName($word, $words, $j)) {
                continue;
            }

            $best = $this->findBestCandidate($word, $words[$j - 1] ?? null, $words[$j + 1] ?? null);

            if ($best !== null && $best !== mb_strtolower($word)) {
                $result .= substr($line, $end, $offset - $end) . self::matchCase($word, $best);
                $end = $offset + strlen($word);
                $corrections = Cast::asList($context['ngram_corrections'] ?? null);
                $corrections[] = ['from' => $word, 'to' => $best];
                $context['ngram_corrections'] = $corrections;
            }
        }

        return $result . substr($line, $end);
    }

    /**
     * Whether a word, or each part of an elided one ("d'entreprise"), is known or protected.
     */
    private function isRecognised(string $word): bool
    {
        $isRecognised = fn (string $w): bool => $this->isKnownWord($w) || isset($this->protectedWords[mb_strtolower($w)]);

        if ($isRecognised($word)) {
            return true;
        }

        $parts = array_filter(explode("'", $word), fn (string $part): bool => mb_strlen($part) >= 2);

        return str_contains($word, "'") && $parts !== [] && array_filter($parts, $isRecognised) === $parts;
    }

    /**
     * Generate candidates within edit distance and score them in context.
     *
     * Only replaces when the candidate has BOTH a high enough absolute score
     * AND a score significantly better than the current word.
     */
    private function findBestCandidate(string $word, ?string $prev, ?string $next): ?string
    {
        $lower = mb_strtolower($word);
        $currentScore = $this->contextScore($lower, $prev, $next);

        $minAbsolute = $this->minAbsoluteScore;
        if ($minAbsolute <= 0.0 && $this->totalUnigrams > 0) {
            $minAbsolute = 5.0 / $this->totalUnigrams;
        }

        $threshold = max($currentScore * $this->minScoreRatio, $minAbsolute);

        $bestCandidate = null;
        $bestScore = $threshold;

        $this->index ??= new VocabularyIndex($this->unigrams);

        // "d'entreprise" is one edit away from "l'entreprise", but another article is another word.
        $elision = substr($lower, 0, (int) strrpos($lower, "'"));

        foreach ($this->index->neighbours($lower, $this->maxEditDistance) as [$candidate]) {
            if (! str_starts_with($candidate, $elision)) {
                continue;
            }

            $candidateScore = $this->contextScore($candidate, $prev, $next);

            if ($candidateScore > $bestScore) {
                $bestScore = $candidateScore;
                $bestCandidate = $candidate;
            }
        }

        return $bestCandidate;
    }

    private function contextScore(string $word, ?string $prev, ?string $next): float
    {
        $score = $this->scoreWord($word);

        if ($prev !== null) {
            $score += $this->scoreBigram($prev, $word) * 2;
        }
        if ($next !== null) {
            $score += $this->scoreBigram($word, $next) * 2;
        }

        return $score;
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Detect probable proper names: capitalized word near other capitalized words.
     *
     * @param list<string> $tokens
     */
    private static function looksLikeProperName(string $word, array $tokens, int $index): bool
    {
        if (preg_match('/^\p{Lu}/u', $word) !== 1) {
            return false;
        }

        if (mb_strtoupper($word) === $word && mb_strlen($word) > 3) {
            return false;
        }

        $prev = $index > 0 ? $tokens[$index - 1] : null;
        $next = $index < count($tokens) - 1 ? $tokens[$index + 1] : null;

        if ($prev !== null && preg_match('/^\p{Lu}/u', $prev) === 1) {
            return true;
        }
        if ($next !== null && preg_match('/^\p{Lu}/u', $next) === 1) {
            return true;
        }

        return false;
    }

    /** @return list<string> */
    private function tokenize(string $text): array
    {
        $words = preg_split('/[^\\p{L}\']+/u', mb_strtolower($text)) ?: [];

        return array_values(array_filter($words, fn (string $w) => mb_strlen($w) >= 2));
    }

    private static function matchCase(string $original, string $suggestion): string
    {
        $letters = Cast::asString(preg_replace('/[^\\p{L}]/u', '', $original));

        if (mb_strtoupper($letters) === $letters) {
            return mb_strtoupper($suggestion);
        }

        if (preg_match('/^\\p{Lu}/u', $letters) === 1) {
            return mb_strtoupper(mb_substr($suggestion, 0, 1)) . mb_substr($suggestion, 1);
        }

        return $suggestion;
    }

    /**
     * @return array<string, int>
     */
    private static function intMap(mixed $value): array
    {
        $map = [];
        foreach (Cast::asMap($value) as $key => $item) {
            $map[$key] = Cast::asInt($item);
        }

        return $map;
    }
}
