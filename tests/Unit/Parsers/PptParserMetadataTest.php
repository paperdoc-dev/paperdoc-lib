<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Parsers\PptParser;
use Paperdoc\Support\Ole2\{Ole2Writer, SummaryInformation};
use Paperdoc\Tests\Support\{BuildsPptStreams, BuildsSummaryInformation};

class PptParserMetadataTest extends TestCase
{
    use BuildsPptStreams;
    use BuildsSummaryInformation;

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function strings(): iterable
    {
        $title = 'Квартальный отчёт';

        yield 'in the code page the file declares' => [1251, 30, mb_convert_encoding($title, 'Windows-1251', 'UTF-8') . "\0"];
        yield 'in UTF-16, whose length counts characters' => [1200, 31, mb_convert_encoding("{$title}\0", 'UTF-16LE', 'UTF-8')];
    }

    #[DataProvider('strings')]
    public function test_title_and_author_are_decoded(int $codePage, int $type, string $bytes): void
    {
        $document = $this->parseWith($this->buildSummaryInformation([2 => [$type, $bytes], 4 => [$type, $bytes]], $codePage));

        $this->assertSame('Квартальный отчёт', $document->getTitle());
        $this->assertSame('Квартальный отчёт', $document->getMetadata()['author'] ?? null);
    }

    public function test_damaged_metadata_does_not_cost_the_slides(): void
    {
        $document = $this->parseWith(str_repeat("\xFF", 60));

        $this->assertSame(['slide-1' => ['Text']], $this->pptSections($document));
        $this->assertStringStartsWith('paperdoc_ppt_', $document->getTitle());
        $this->assertArrayNotHasKey('author', $document->getMetadata());
    }

    private function parseWith(string $summary): DocumentInterface
    {
        $path = $this->pptPath();
        file_put_contents($path, (new Ole2Writer())
            ->addStream('PowerPoint Document', $this->pptDocument($this->pptSlidePersist(3, 256))
                . $this->pptSlide($this->pptShape($this->pptText('Text'))))
            ->addStream(SummaryInformation::STREAM, $summary)
            ->build());

        try {
            return (new PptParser())->parse($path);
        } finally {
            unlink($path);
        }
    }
}
