<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Document\Document;
use Paperdoc\Parsers\PdfParser;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\Pdf\PdfDocEncoding;
use Paperdoc\Support\Pdf\PdfEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Info entries and bookmark titles are PDF text strings: a reader takes
 * them for PDFDocEncoding or UTF-16BE, never for the WinAnsi bytes of a
 * page content stream.
 */
class PdfEngineTextStringTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function titles(): iterable
    {
        yield 'ASCII with delimiters' => ['Report (Q3) C:\\temp'];
        yield 'French typography' => ['L’été — prix : 5 €'];
        yield 'Greek' => ['Κεφάλαιο πρώτο'];
        // U+5929 is 59 29 and U+0429 is 04 29: 0x29 is ")".
        yield 'Chinese with a delimiter byte' => ['今天的报告'];
        yield 'Cyrillic with a delimiter byte' => ['Щука (и) Шар'];
        // U+5C0F is 5C 0F, U+0D28 is 0D 28.
        yield 'backslash and carriage return bytes' => ['小ന'];
        yield 'emoji' => ['Report 📄'];
    }

    #[DataProvider('titles')]
    public function test_title_author_and_bookmark_are_written_as_text_strings(string $text): void
    {
        $engine = new PdfEngine();
        $engine->setTitle($text);
        $engine->setAuthor($text);
        $engine->setSubject($text);
        $engine->setKeywords($text);
        $engine->addOutlineEntry(1, $text);
        $engine->writeText('body');

        $pdf = $engine->output();

        foreach (['/Title', '/Author', '/Subject', '/Keywords'] as $key) {
            $values = $this->textStrings($pdf, $key);

            $this->assertCount($key === '/Title' ? 2 : 1, $values);
            $this->assertSame([$text], array_values(array_unique($values)), $key);
        }
    }

    /**
     * An extractor that stops at the first ")" — the library's own
     * parser does — must still read these titles whole.
     */
    public function test_non_latin_titles_survive_a_render_and_parse_round_trip(): void
    {
        foreach (['Κεφάλαιο πρώτο', '今天的报告', 'Щука и Шар', 'Été 2026'] as $title) {
            $this->assertTitleSurvivesARoundTrip($title);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function typographicTitles(): iterable
    {
        yield 'apostrophe, em dash and euro' => ['L’été — prix : 5 €'];
        yield 'quotes and ellipsis' => ['“Quoted” title…'];
        yield 'ligature' => ['Œuvre complète'];
        yield 'en dash between parentheses' => ['Bilan (2025 – 2026) définitif'];
        yield 'caron' => ['Škoda Žižkov'];
    }

    /**
     * PDFDocEncoding has codes for these characters, but not those of
     * Windows-1252, which many extractors read every single-byte string
     * with (the library's own parser does).
     */
    #[DataProvider('typographicTitles')]
    public function test_typographic_titles_survive_a_render_and_parse_round_trip(string $title): void
    {
        $this->assertTitleSurvivesARoundTrip($title);
    }

    private function assertTitleSurvivesARoundTrip(string $title): void
    {
        $path = sys_get_temp_dir() . '/paperdoc_title_' . uniqid() . '.pdf';
        $document = Document::make('pdf', $title);
        $document->openSection()->addText('body');

        try {
            file_put_contents($path, (new PdfRenderer())->render($document));

            $this->assertSame($title, (new PdfParser())->parse($path)->getTitle());
        } finally {
            @unlink($path);
        }
    }

    /**
     * Every literal string that follows `$key`, unescaped the way a
     * reader does it (ISO 32000-1 §7.3.4.2) and decoded to UTF-8.
     *
     * @return list<string>
     */
    private function textStrings(string $pdf, string $key): array
    {
        preg_match_all('/' . preg_quote($key, '/') . ' \(((?:\\\\.|[^\\\\()])*)\)/s', $pdf, $matches);

        return array_map(static function (string $raw): string {
            $bytes = (string) preg_replace_callback(
                '/\\\\([0-7]{3}|.)/s',
                static fn (array $m): string => match (true) {
                    strlen($m[1]) === 3 => chr((int) octdec($m[1]) & 0xFF),
                    $m[1] === 'r' => "\r",
                    default => $m[1],
                },
                $raw,
            );

            return PdfDocEncoding::toUtf8($bytes);
        }, $matches[1]);
    }
}
