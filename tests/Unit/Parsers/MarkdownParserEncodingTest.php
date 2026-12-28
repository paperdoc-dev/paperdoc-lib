<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{Document, Paragraph};
use Paperdoc\Parsers\MarkdownParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarkdownParserEncodingTest extends TestCase
{
    private const TEXT = "# Résumé\n\nÀ Besançon, 12 € l’unité.\n";

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_md_encoding_' . uniqid() . '.md';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    private function parse(string $bytes): Document
    {
        file_put_contents($this->path, $bytes);
        $document = (new MarkdownParser())->parse($this->path);
        $this->assertInstanceOf(Document::class, $document);

        return $document;
    }

    /** @return iterable<string, array{string}> */
    public static function encodings(): iterable
    {
        yield 'UTF-8' => [self::TEXT];
        yield 'UTF-8 with BOM' => ["\xEF\xBB\xBF" . self::TEXT];
        yield 'UTF-16LE with BOM' => ["\xFF\xFE" . mb_convert_encoding(self::TEXT, 'UTF-16LE', 'UTF-8')];
        yield 'UTF-16BE with BOM' => ["\xFE\xFF" . mb_convert_encoding(self::TEXT, 'UTF-16BE', 'UTF-8')];
        yield 'Windows-1252' => [mb_convert_encoding(self::TEXT, 'Windows-1252', 'UTF-8')];
    }

    #[DataProvider('encodings')]
    public function test_text_is_read_whatever_the_encoding(string $bytes): void
    {
        $document = $this->parse($bytes);
        [$heading, $paragraph] = $document->getSections()[0]->getElements();

        $this->assertInstanceOf(Paragraph::class, $heading);
        $this->assertSame(1, $heading->getStyle()?->getHeadingLevel());
        $this->assertSame('Résumé', $heading->getPlainText());
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame('À Besançon, 12 € l’unité.', $paragraph->getPlainText());
        $this->assertJson((string) json_encode($document));
    }

    public function test_front_matter_behind_a_bom(): void
    {
        $document = $this->parse("\xEF\xBB\xBF---\ntitle: Quarterly report\nauthor: Jane\n---\n\nSummary\n");

        $this->assertSame('Quarterly report', $document->getTitle());
        $this->assertSame('Jane', $document->getMetadata()['author'] ?? null);
        $this->assertCount(1, $document->getSections()[0]->getElements());
    }

    /** "É»" in Windows-1252 happens to be a valid UTF-8 character. */
    public function test_windows_1252_with_a_pair_that_reads_as_utf8(): void
    {
        $document = $this->parse(mb_convert_encoding('Le «CAFÉ» de l’été à Orléans', 'Windows-1252', 'UTF-8'));

        $element = $document->getSections()[0]->getElements()[0];
        $this->assertInstanceOf(Paragraph::class, $element);
        $this->assertSame('Le «CAFÉ» de l’été à Orléans', $element->getPlainText());
    }

    /**
     * One damaged byte must not turn every accent of a UTF-8 file into
     * mojibake.
     */
    public function test_damaged_utf8_stays_utf8(): void
    {
        $paragraph = $this->parse("Déjà vu \xC3 été")->getSections()[0]->getElements()[0];

        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame("Déjà vu \u{FFFD} été", $paragraph->getPlainText());
    }
}
