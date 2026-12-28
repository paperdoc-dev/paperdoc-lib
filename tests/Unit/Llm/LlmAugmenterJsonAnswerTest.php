<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Llm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\LlmProviderInterface;
use Paperdoc\Exceptions\LlmException;
use Paperdoc\Llm\LlmAugmenter;

/**
 * Every call is billed: an answer that holds the requested JSON must be understood at once.
 */
class LlmAugmenterJsonAnswerTest extends TestCase
{
    private const JSON = '{"title":"Invoice {42}","paragraphs":["He said \"}\" and \\\\"],"tables":[],"confidence":0.93}';

    /** @return array<string, array{string}> */
    public static function answers(): array
    {
        return [
            'JSON only'                   => [self::JSON],
            'leading remark'              => ["Here is the result:\n" . self::JSON],
            'trailing remark'             => [self::JSON . "\n\nLet me know if you need anything else."],
            'trailing remark with braces' => [self::JSON . "\n\nNote: {the total} was hard to read :-}"],
            'leading remark with braces'  => ["The fields {title} and {} are below.\n" . self::JSON],
            'remarks on both sides'       => ['Result: ' . self::JSON . ' (end)'],
            'fenced'                      => ["```json\n" . self::JSON . "\n```"],
            'fenced with trailing remark' => ["```json\n" . self::JSON . "\n```\nThe confidence is {approximate}."],
            'wrapped in an array'         => ['[' . self::JSON . ']'],
            'array and trailing remark'   => ['[' . self::JSON . "]\nOne page."],
            'JSON in a leading remark'    => ["The page shows the setting {\"debug\": true}; here is the result:\n" . self::JSON],
            'JSON in a trailing remark'   => [self::JSON . "\nThe page shows the setting {\"debug\": true}."],
            'format recalled first'       => ["Format: {\"title\": \"...\"}\n" . self::JSON],
            'format quoted as requested'  => ["{\n  \"title\": string,  // \"\" if none\n  \"tables\": string[][][]\n}\n" . self::JSON],
            'byte order mark'             => ["\u{FEFF}" . self::JSON],
        ];
    }

    #[DataProvider('answers')]
    public function test_the_object_is_found_with_a_single_call(string $answer): void
    {
        $calls = 0;
        $result = $this->augmenter($answer, $calls)->structureDocument('raw');

        $this->assertSame('Invoice {42}', $result['title']);
        $this->assertSame(['He said "}" and \\'], $result['paragraphs']);
        $this->assertSame(0.93, $result['confidence']);
        $this->assertSame(1, $calls);
    }

    /** @return array<string, array{string}> */
    public static function unusableAnswers(): array
    {
        return [
            'prose'          => ['Sorry, I cannot read this page.'],
            'truncated JSON' => ['{"title":"Invoice","paragraphs":["first'],
            'truncated, nested object' => ['{"title":"Invoice","tables":[{"title":"inner"},{"title'],
            'several pages'  => ['[' . self::JSON . ',' . self::JSON . ']'],
            'several pages, trailing remark' => ['[' . self::JSON . ',' . self::JSON . "]\nTwo pages."],
            'several pages, one of them a title' => ['[' . self::JSON . ", {\"title\": \"Annex\"}]\nTwo pages."],
            'one page per line' => [self::JSON . "\n" . self::JSON],
            'second page cut short' => [self::JSON . "\n{\"title\":\"Annex\",\"paragraphs\":[\"first"],
            'other JSON'     => ['{"error": "The page is unreadable"}'],
            'page in an envelope' => ['{"page": ' . self::JSON . '}'],
            'empty object'   => ['{}'],
            'empty list'     => ['[]'],
            'braces only'    => [str_repeat('{', 20_000)],
            'not JSON'       => ['{title: Invoice}'],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_answers_without_the_object_are_asked_again(string $answer): void
    {
        $calls = 0;

        try {
            $this->augmenter($answer, $calls)->structureDocument('raw');
            $this->fail('No JSON in the answer.');
        } catch (LlmException) {
            $this->assertSame(3, $calls);
        }
    }

    /** @return array<string, array{string}> */
    public static function titlesAlone(): array
    {
        return [
            'title only'                  => ['{"title":"Annual report"}'],
            'title only, trailing remark' => ["{\"title\":\"Annual report\",\"confidence\":0.8}\nThis is a cover page."],
        ];
    }

    #[DataProvider('titlesAlone')]
    public function test_a_cover_page_may_be_a_title_alone(string $answer): void
    {
        $calls = 0;
        $result = $this->augmenter($answer, $calls)->structureDocument('raw');

        $this->assertSame('Annual report', $result['title']);
        $this->assertSame([], $result['paragraphs']);
        $this->assertSame(1, $calls);
    }

    private function augmenter(string $answer, int &$calls): LlmAugmenter
    {
        $provider = $this->createStub(LlmProviderInterface::class);
        $provider->method('chat')->willReturnCallback(function () use ($answer, &$calls): string {
            $calls++;

            return $answer;
        });

        return new LlmAugmenter([], $provider);
    }
}
