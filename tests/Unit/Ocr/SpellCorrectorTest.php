<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\PostProcessing\SpellCorrector;

class SpellCorrectorTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function oneWrongCharacter(): array
    {
        return [
            'ASCII'            => ['conpany', 'company'],
            'missing accent'   => ['societé', 'société'],
            'other accent'     => ['sociétè', 'société'],
            'cedilla'          => ['facade', 'façade'],
            'sharp s'          => ['strase', 'straße'],
            'Polish'           => ['mozliwość', 'możliwość'],
            'Cyrillic'         => ['привед', 'привет'],
            'missing letter'   => ['привт', 'привет'],
            'additional one'   => ['приветт', 'привет'],
            'first letter'     => ['xompany', 'company'],
            'Han'              => ['增值锐', '增值税'],
        ];
    }

    #[DataProvider('oneWrongCharacter')]
    public function test_one_wrong_character_is_one_edit(string $word, string $expected): void
    {
        $dictionary = array_fill_keys(['company', 'société', 'façade', 'straße', 'możliwość', 'привет', '增值税'], 100);

        // A handful of words is scanned, a real dictionary is probed.
        $this->assertSame($expected, (new SpellCorrector($dictionary))->findClosest($word));
        $this->assertSame($expected, (new SpellCorrector($dictionary + self::filler(4000)))->findClosest($word));
    }

    public function test_two_wrong_characters_need_a_larger_distance(): void
    {
        $dictionary = ['société' => 100, 'company' => 100];

        $this->assertNull((new SpellCorrector($dictionary))->findClosest('societe'));
        $this->assertSame('société', (new SpellCorrector($dictionary, 2))->findClosest('societe'));
        $this->assertSame('company', (new SpellCorrector($dictionary, 2))->findClosest('conpanv'));
    }

    /** On ASCII words the suggestions are those of a plain scan, ties and frequency veto included. */
    #[DataProvider('distances')]
    public function test_suggestions_equal_those_of_a_full_scan(int $maxDistance, int $minFrequency, int $size): void
    {
        mt_srand(11);
        $dictionary = [];
        while (count($dictionary) < $size) {
            $dictionary[self::randomWord()] = mt_rand(1, 6); // many equal frequencies
        }
        $corrector = new SpellCorrector($dictionary, $maxDistance, 1, $minFrequency);

        $differences = [];
        $suggestions = 0;
        foreach ([...array_rand($dictionary, 20), ...array_map(fn () => self::randomWord(), range(1, 250))] as $word) {
            $expected = self::scan($dictionary, (string) $word, $maxDistance, $minFrequency);
            $actual = $corrector->findClosest((string) $word);
            $suggestions += $actual === null ? 0 : 1;
            if ($actual !== $expected) {
                $differences[$word] = [$expected, $actual];
            }
        }

        $this->assertSame([], $differences);
        $this->assertGreaterThan(20, $suggestions);
    }

    /** @return array<string, array{int, int, int}> */
    public static function distances(): array
    {
        return [
            'distance 1, probed'      => [1, 1, 1500],
            'distance 1, veto'        => [1, 5, 1500],
            'distance 1, scanned'     => [1, 1, 60],
            'distance 2'              => [2, 2, 400],
        ];
    }

    /** @return array<string, array{list<string>, list<string>}> */
    public static function alphabets(): array
    {
        $han = array_map(static fn (int $i): string => mb_chr(0x4E00 + $i), range(0, 399));

        return [
            'accented' => [mb_str_split('aéèçoü'), []],
            'Cyrillic' => [mb_str_split('абвгде'), []],
            // More characters than there are bytes: some of those of the words share one.
            'Han'      => [[$han[0], $han[1], $han[128], $han[129], $han[256], $han[257]], $han],
        ];
    }

    /**
     * @param list<string> $letters    What the words are made of
     * @param list<string> $characters Other characters of the dictionary
     */
    #[DataProvider('alphabets')]
    public function test_suggestions_at_distance_two_count_characters(array $letters, array $characters): void
    {
        mt_srand(7);
        $dictionary = array_fill_keys(array_map(implode(...), array_chunk($characters, 20)), 1);
        while (count($dictionary) < 150) {
            $dictionary[self::randomWord($letters)] = mt_rand(1, 6);
        }
        $corrector = new SpellCorrector($dictionary, 2, 1, 1);

        $differences = [];
        $suggestions = 0;
        for ($i = 0; $i < 100; $i++) {
            // "ž" and "語" are not in the dictionary.
            $word = self::randomWord([...$letters, 'ž', '語']);
            $expected = self::scan($dictionary, $word, 2, 1, self::characterDistance(...));
            $actual = $corrector->findClosest($word);
            $suggestions += $actual === null ? 0 : 1;
            if ($actual !== $expected) {
                $differences[$word] = [$expected, $actual];
            }
        }

        $this->assertSame([], $differences);
        $this->assertGreaterThan(20, $suggestions);
    }

    public function test_accented_words_cost_about_as_much_as_ascii_ones(): void
    {
        $plain = ['company' => 100] + self::filler(20_000);
        $accents = ['w' => 'é', 't' => 'è', 'z' => 'ç', 'p' => 'à', 's' => 'ô', 'd' => 'û'];
        $accented = [];
        foreach ($plain as $word => $frequency) {
            $accented[strtr($word, $accents)] = $frequency;
        }

        $ratio = self::lookupTime($accented, strtr('zzwtpsdfgq', $accents)) / self::lookupTime($plain, 'zzwtpsdfgq');

        // About 1; from 5 to 10 when characters are converted for every pair of words.
        $this->assertLessThan(3.0, $ratio);
    }

    /**
     * Shortest time a lookup at distance 2 takes, once the index is built.
     *
     * @param array<string, int> $dictionary
     */
    private static function lookupTime(array $dictionary, string $word): float
    {
        $corrector = new SpellCorrector($dictionary, 2);
        $corrector->findClosest($word);

        $shortest = INF;
        foreach (['q', 'w', 'h', 'f', 'g'] as $end) {
            $start = hrtime(true);
            $corrector->findClosest($word . $end);
            $shortest = min($shortest, (hrtime(true) - $start) / 1e6);
        }

        return $shortest;
    }

    public function test_unusual_words_raise_no_diagnostic(): void
    {
        $letters = array_map(static fn (int $i): string => mb_chr(0x4E00 + $i), range(0, 131));
        $long = implode('', array_slice($letters, 0, 64));
        $longer = implode('', array_slice($letters, 64, 66));
        $corrector = new SpellCorrector([$longer => 100, "caf\xE9" => 100, 'company' => 100] + self::filler(4000), 2);
        $probing = new SpellCorrector(["caf\xE9" => 100, 'company' => 100] + self::filler(4000));

        $diagnostics = [];
        set_error_handler(function (int $level, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });

        try {
            $this->assertNull($corrector->findClosest($long));
            $this->assertNull($corrector->findClosest(str_repeat('a', 5000)));
            $this->assertSame('company', $corrector->findClosest('conpany'));
            $this->assertSame('company', $probing->findClosest('conpany'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $diagnostics);
    }

    public function test_dictionary_changes_are_taken_into_account(): void
    {
        $corrector = new SpellCorrector(['company' => 100], 1, 5, 100);
        $this->assertNull($corrector->findClosest('invoise'));

        $corrector->addWord('invoice', 100);
        $this->assertSame('invoice', $corrector->findClosest('invoise'));

        $corrector->trainFromText(str_repeat('letter ', 120));
        $this->assertSame('letter', $corrector->findClosest('lettar'));

        $corrector->filterByFrequency(110);
        $this->assertNull($corrector->findClosest('invoise'));
        $this->assertSame('letter', $corrector->findClosest('lettar'));

        $file = (string) tempnam(sys_get_temp_dir(), 'pd_dict_');
        file_put_contents($file, "invoice\t200\n");
        $corrector->loadFile($file);
        unlink($file);
        $this->assertSame('invoice', $corrector->findClosest('invoise'));
    }

    public function test_correction_keeps_case_and_punctuation(): void
    {
        $context = [];
        $corrector = new SpellCorrector(['société' => 100, 'company' => 100]);

        $this->assertSame(
            '(Société), "COMPANY".',
            $corrector->process('(Societé), "CONPANY".', $context),
        );
        $this->assertSame(
            [['from' => 'Societé', 'to' => 'Société'], ['from' => 'CONPANY', 'to' => 'COMPANY']],
            $context['corrections'],
        );
    }

    public function test_only_corrections_made_in_the_text_are_reported(): void
    {
        $context = [];
        $corrector = new SpellCorrector(['entreprise' => 100]);

        $this->assertSame("l'entreprise", $corrector->process("l'entreprise", $context));
        $this->assertSame([], $context['corrections']);
    }

    public function test_cost_does_not_follow_the_size_of_the_dictionary(): void
    {
        $corrector = new SpellCorrector(['company' => 100] + self::filler(60_000));

        $start = hrtime(true);
        for ($i = 0; $i < 200; $i++) {
            $corrector->findClosest('unknownword' . chr(97 + $i % 26) . chr(97 + intdiv($i, 26)));
        }
        $milliseconds = (hrtime(true) - $start) / 1e6;

        // Around 500 ms when every word reads the whole dictionary, 20 when none does.
        $this->assertLessThan(200.0, $milliseconds);
    }

    /** @return array<string, int> */
    private static function filler(int $count): array
    {
        $words = [];
        for ($i = 0; $i < $count; $i++) {
            $words['zz' . strtr(sprintf('%08d', $i * 7919), '0123456789', 'qwtzpsdfgh')] = 1;
        }

        return $words;
    }

    /** @param list<string> $letters */
    private static function randomWord(array $letters = ['a', 'b', 'c', 'd', 'e', 'f']): string
    {
        $word = '';
        for ($i = mt_rand(2, 5); $i > 0; $i--) {
            $word .= $letters[mt_rand(0, count($letters) - 1)];
        }

        return $word;
    }

    /** The textbook algorithm, on characters. */
    private static function characterDistance(string $a, string $b): int
    {
        $row = range(0, mb_strlen($b));
        foreach (mb_str_split($a) as $i => $letter) {
            $previous = $row;
            $row = [$i + 1];
            foreach (mb_str_split($b) as $j => $other) {
                $row[] = min($previous[$j + 1] + 1, $row[$j] + 1, $previous[$j] + ($letter === $other ? 0 : 1));
            }
        }

        return $row[array_key_last($row)];
    }

    /**
     * @param array<string, int>                  $dictionary
     * @param (\Closure(string, string): int)|null $distanceBetween
     */
    private static function scan(array $dictionary, string $word, int $maxDistance, int $minFrequency, ?\Closure $distanceBetween = null): ?string
    {
        $distanceBetween ??= levenshtein(...);
        [$best, $bestDistance, $bestFrequency] = [null, $maxDistance + 1, -1];
        foreach ($dictionary as $candidate => $frequency) {
            $distance = $distanceBetween($word, (string) $candidate);
            if ($distance < $bestDistance || ($distance === $bestDistance && $frequency > $bestFrequency)) {
                [$best, $bestDistance, $bestFrequency] = [(string) $candidate, $distance, $frequency];
            }
        }

        return $bestDistance > $maxDistance || $bestFrequency < $minFrequency ? null : $best;
    }
}
