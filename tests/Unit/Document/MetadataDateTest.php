<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Metadata};
use Paperdoc\Exceptions\InvalidDocumentException;

/**
 * PHP reads nearly any text as a date, completed with the current one: a
 * payload has to give a date that exists, or none.
 */
class MetadataDateTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function textsThatAreNotDates(): iterable
    {
        yield 'a year' => ['2024'];
        yield 'a year that is also an hour' => ['1959'];
        yield 'a time' => ['10:30'];
        yield 'a letter' => ['x'];
        yield 'now' => ['now'];
        yield 'a relative date' => ['last monday'];
        yield 'a date and a move' => ['2024-01-02 +1 day'];
        yield 'a date and a letter' => ['2024-01-02 x'];
        yield 'a day that does not exist' => ['2024-02-30'];
        yield 'a day that does not exist, with a time' => ['2023-02-29T12:00:00Z'];
        yield 'an hour that does not exist' => ['2024-01-02T25:00:00Z'];
        yield 'a second that does not exist' => ['2024-01-02T12:00:60Z'];
        yield 'an offset that does not exist' => ['2024-01-02T12:00:00+99:99'];
        yield 'the zero date of MySQL' => ['0000-00-00 00:00:00'];
        yield 'day and month in an unknown order' => ['02/01/2024'];
        yield 'two-digit year' => ['24-01-02'];
        yield 'words' => ['not a date'];
    }

    #[DataProvider('textsThatAreNotDates')]
    public function test_a_text_that_is_not_a_full_date_is_reported(string $text): void
    {
        foreach (['createdAt', 'modifiedAt'] as $key) {
            try {
                Document::fromArray(['properties' => [$key => $text]]);
                $this->fail("{$key}: the payload was accepted.");
            } catch (InvalidDocumentException $e) {
                $this->assertStringContainsString("\"{$key}\"", $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function dates(): iterable
    {
        yield 'as saved by the library' => ['2024-01-02T03:04:05+02:00', '2024-01-02T03:04:05+02:00'];
        yield 'as saved by the library, before the common era' => ['-0044-03-15T00:00:00+00:00', '-0044-03-15T00:00:00+00:00'];
        yield 'JavaScript' => ['2024-01-02T03:04:05.678Z', '2024-01-02T03:04:05+00:00'];
        yield 'MySQL' => ['2024-01-02 03:04:05', '2024-01-02T03:04:05+00:00'];
        yield 'PostgreSQL' => ['2024-01-02 03:04:05.678901+02', '2024-01-02T03:04:05+02:00'];
        yield 'compact offset' => ['2024-01-02 03:04:05 -0530', '2024-01-02T03:04:05-05:30'];
        yield 'named UTC' => ['2024-01-02 03:04 UTC', '2024-01-02T03:04:00+00:00'];
        yield 'date alone' => ['2024-02-29', '2024-02-29T00:00:00+00:00'];
        yield 'spaces around' => [" 2024-01-02\n", '2024-01-02T00:00:00+00:00'];
    }

    #[DataProvider('dates')]
    public function test_a_full_date_is_accepted(string $text, string $expected): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            $created = Metadata::fromArray(['createdAt' => $text])->getCreatedAt();
        } finally {
            date_default_timezone_set($timezone);
        }

        $this->assertSame($expected, $created?->format(\DateTimeInterface::ATOM));
    }

    public function test_a_date_object_is_accepted(): void
    {
        $metadata = Metadata::fromArray(['createdAt' => new \DateTime('@1700000000')]);

        $this->assertSame(1700000000, $metadata->getCreatedAt()?->getTimestamp());
    }

    public function test_a_blank_text_is_no_date(): void
    {
        foreach (['', " \n", "\0"] as $blank) {
            $this->assertNull(Metadata::fromArray(['modifiedAt' => $blank])->getModifiedAt());
        }
    }
}
