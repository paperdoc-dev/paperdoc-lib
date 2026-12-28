<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\DocParser;
use Paperdoc\Support\Ole2\Ole2Writer;
use Paperdoc\Tests\Support\{BuildsSummaryInformation, BuildsWordDocuments};

class DocParserMetadataTest extends TestCase
{
    use BuildsSummaryInformation;
    use BuildsWordDocuments;

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_doc_metadata_' . uniqid() . '.doc';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function test_title_and_author_are_decoded_with_the_declared_code_page(): void
    {
        // What a Russian Word writes: VT_LPSTR in code page 1251.
        $document = $this->parse($this->buildSummaryInformation([
            2 => [30, "\xCA\xE2\xE0\xF0\xF2\xE0\xEB\xFC\xED\xFB\xE9 \xEE\xF2\xF7\xB8\xF2\0"],
            4 => [30, "\xC8\xE2\xE0\xED \xCF\xE5\xF2\xF0\xEE\xE2\0"],
            6 => [30, "\xD7\xE5\xF0\xED\xEE\xE2\xE8\xEA\0"],
        ], 1251));

        $this->assertSame('Квартальный отчёт', $document->getTitle());
        $this->assertSame(['author' => 'Иван Петров', 'comments' => 'Черновик'], $document->getMetadata());
    }

    public function test_wide_strings_are_read_in_full(): void
    {
        $document = $this->parse($this->buildSummaryInformation([
            2 => [31, mb_convert_encoding("Annual report 2024\0", 'UTF-16LE', 'UTF-8')],
            4 => [31, mb_convert_encoding("Jane Doe\0", 'UTF-16LE', 'UTF-8')],
        ], 1252));

        $this->assertSame('Annual report 2024', $document->getTitle());
        $this->assertSame(['author' => 'Jane Doe'], $document->getMetadata());
    }

    public function test_damaged_summary_leaves_the_file_name_as_title(): void
    {
        $document = $this->parse(str_repeat("\xFF", 100));

        $this->assertSame(pathinfo($this->path, PATHINFO_FILENAME), $document->getTitle());
        $this->assertSame([], $document->getMetadata());
    }

    public function test_compound_file_without_a_word_document_is_refused(): void
    {
        // An .xls renamed to .doc, an encrypted .docx…: an empty document
        // would pass for the content of the file.
        file_put_contents($this->path, (new Ole2Writer())->addStream('Workbook', 'not a Word document')->build());

        $this->expectException(ParserException::class);
        (new DocParser())->parse($this->path);
    }

    private function parse(string $summary): DocumentInterface
    {
        file_put_contents($this->path, $this->buildWordDocument([["Body.\r", true]], [], [
            "\x05SummaryInformation" => $summary,
        ]));

        return (new DocParser())->parse($this->path);
    }
}
