<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Ole2\{Ole2Writer, SummaryInformation};
use Paperdoc\Tests\Support\{BuildsBiffWorkbooks, BuildsSummaryInformation};

class XlsParserSummaryInformationTest extends TestCase
{
    use BuildsBiffWorkbooks;
    use BuildsSummaryInformation;

    public function test_title_and_author_are_decoded_with_the_code_page_of_the_file(): void
    {
        $text = mb_convert_encoding('Квартальный отчёт', 'Windows-1251', 'UTF-8') . "\0";
        $document = $this->parseWith($this->buildSummaryInformation([2 => [30, $text], 4 => [30, $text]], 1251));

        $this->assertSame('Квартальный отчёт', $document->getTitle());
        $this->assertSame('Квартальный отчёт', $document->getMetadata()['author'] ?? null);
    }

    public function test_damaged_metadata_does_not_cost_the_sheets(): void
    {
        $document = $this->parseWith(str_repeat("\xFF", 60));

        $this->assertSame(['S' => [['7']]], $this->sheetsOf($document));
        $this->assertArrayNotHasKey('author', $document->getMetadata());
    }

    public function test_file_without_a_workbook_is_refused(): void
    {
        $this->expectException(ParserException::class);

        $this->parseXlsBytes((new Ole2Writer())->addStream('WordDocument', str_repeat('x', 5000))->build());
    }

    private function parseWith(string $summary): DocumentInterface
    {
        return $this->parseXlsBytes($this->biffWorkbook(
            ['S' => $this->biffNumber(0, 0, 7.0)],
            streams: [SummaryInformation::STREAM => $summary],
        ));
    }
}
