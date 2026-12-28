<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Parsers\DocParser;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};
use Paperdoc\Tests\Support\BuildsWordDocuments;

/**
 * The piece table (CLX) is located through fcClx/lcbClx, the pair of
 * index 33 of FibRgFcLcb97 — byte 0x1A2 of the FIB ([MS-DOC] 2.5.6).
 * The fixtures below are laid out from the specification or written by
 * LibreOffice, never by DocRenderer: parser and renderer once shared the
 * same wrong offset, and a round trip between the two saw nothing.
 */
class DocParserPieceTableTest extends TestCase
{
    use BuildsWordDocuments;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/paperdoc_doc_pieces_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->tmpDir);
    }

    public function test_each_piece_is_decoded_with_its_own_encoding(): void
    {
        $latin    = 'Hello world, a compressed cp1252 piece: café — déjà vu.';
        $cyrillic = 'Привет, мир! Юникод-фрагмент в UTF-16LE.';
        $third    = 'Back to Latin text in a third piece.';

        $document = $this->parse($this->buildWordDocument([
            ["{$latin}\r", true],
            ["{$cyrillic}\r", false],
            ["{$third}\r", true],
        ]));

        $this->assertSame([$latin, $cyrillic, $third], $this->paragraphs($document));
    }

    public function test_text_that_starts_with_non_latin_characters_is_read(): void
    {
        $paragraphs = ['Привет, мир! Это первый абзац на русском языке.', 'Второй абзац.', '日本語のテキスト'];

        $document = $this->parse($this->buildWordDocument([[implode("\r", $paragraphs) . "\r", false]]));

        $this->assertSame($paragraphs, $this->paragraphs($document));
    }

    public function test_characters_outside_the_basic_plane_survive(): void
    {
        // U+1F600 is a surrogate pair in the text stream: two characters
        // for Word, one for the document model.
        $document = $this->parse($this->buildWordDocument([["Smile 😀 end\r", false]]));

        $this->assertSame(['Smile 😀 end'], $this->paragraphs($document));
    }

    public function test_text_stops_at_the_end_of_the_main_document(): void
    {
        // The piece table also covers what follows the main text
        // (footnotes, headers…): ccpText is where the body ends.
        $bin = $this->buildWordDocument([["Body paragraph.\r", false], ["Footnote text.\r", false]]);
        $bin = $this->patchWordDocument($bin, static function (string $stream): string {
            // FibRgLw97 starts at byte 64; ccpText is its 4th value.
            return substr_replace($stream, pack('V', 16), 64 + 3 * 4, 4);
        });

        $this->assertSame(['Body paragraph.'], $this->paragraphs($this->parse($bin)));
    }

    public function test_file_written_by_libreoffice_is_read_through_its_piece_table(): void
    {
        $document = (new DocParser())->parse(dirname(__DIR__, 2) . '/Fixtures/Doc/libreoffice-mixed-scripts.doc');

        $paragraphs = $this->paragraphs($document);

        $this->assertSame('Quarterly report — café déjà vu', $paragraphs[0]);
        $this->assertSame('Привет, мир! Это абзац на русском языке.', $paragraphs[1]);
        $this->assertSame('日本語のテキスト、中文文本。', $paragraphs[2]);
        $this->assertContains('After table paragraph.', $paragraphs);
    }

    /**
     * paperdoc <= 1.1.5 wrote a FibRgFcLcb of 67 pairs with the CLX in
     * the last one (index 66). No other producer does, and those files
     * must stay readable.
     */
    public function test_files_written_by_paperdoc_1_1_5_stay_readable(): void
    {
        $text = "Chapitre 1 — Résumé\rПривет, мир\r";
        $textBytes = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $ccpText = intdiv(strlen($textBytes), 2);
        $fibSize = 32 + 2 + 14 * 2 + 2 + 22 * 4 + 2 + 67 * 8;

        $fib  = pack('v', 0xA5EC) . pack('v', 0x00C1) . pack('v', 0) . pack('v', 0x0409) . pack('v', 0);
        $fib .= pack('v', 0x1000) . pack('v', 0x00BF) . pack('V', 0) . "\x00\x00" . str_repeat("\x00", 12);
        $fib .= pack('v', 14) . str_repeat("\x00", 28);
        $fib .= pack('v', 22) . substr_replace(str_repeat("\x00", 88), pack('V', $ccpText), 12, 4);
        $fib .= pack('v', 67) . substr_replace(str_repeat("\x00", 67 * 8), pack('V', 0) . pack('V', 21), 66 * 8, 8);

        $clx = "\x02" . pack('V', 16) . pack('V', 0) . pack('V', $ccpText) . pack('v', 0) . pack('V', $fibSize) . pack('v', 0);

        $bin = (new Ole2Writer())
            ->addStream('WordDocument', $fib . $textBytes)
            ->addStream('0Table', $clx)
            ->build();

        $this->assertSame(['Chapitre 1 — Résumé', 'Привет, мир'], $this->paragraphs($this->parse($bin)));
    }

    public function test_piece_table_that_repeats_the_stream_does_not_multiply_the_text(): void
    {
        // 1 000 pieces that all point to the same 10 000 characters: a
        // few kilobytes of piece table must not become 10 million
        // characters of text.
        $text = str_repeat('0123456789', 1000);
        $bin = $this->buildWordDocument([[$text, true]]);

        $count = 1000;
        $cps = '';
        $pcds = '';

        for ($i = 0; $i <= $count; $i++) {
            $cps .= pack('V', $i * strlen($text));
        }

        for ($i = 0; $i < $count; $i++) {
            $pcds .= pack('v', 0) . pack('V', (1024 * 2) | 0x40000000) . pack('v', 0);
        }

        $clx = "\x02" . pack('V', strlen($cps . $pcds)) . $cps . $pcds;

        $bin = $this->rebuild($bin, $clx, static function (string $stream) use ($clx, $count, $text): string {
            $stream = substr_replace($stream, pack('V', $count * strlen($text)), 64 + 3 * 4, 4);   // ccpText

            return substr_replace($stream, pack('V', strlen($clx)), 0x1A6, 4);                      // lcbClx
        });

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $document = $this->parse($bin);
        $length = array_sum(array_map('strlen', $this->paragraphs($document)));

        $this->assertLessThanOrEqual(3 * strlen($text), $length);
        $this->assertLessThan(4_000_000, memory_get_peak_usage() - $before);
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    private function parse(string $bin): DocumentInterface
    {
        $path = $this->tmpDir . '/' . uniqid('doc_', true) . '.doc';
        file_put_contents($path, $bin);

        return (new DocParser())->parse($path);
    }

    /** @return list<string> */
    private function paragraphs(DocumentInterface $document): array
    {
        $paragraphs = [];

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $paragraphs[] = $element->getPlainText();
                } elseif (! $element instanceof Table) {
                    $this->fail('unexpected element ' . $element::class);
                }
            }
        }

        return $paragraphs;
    }

    /**
     * @param \Closure(string): string $patch
     */
    private function patchWordDocument(string $bin, \Closure $patch): string
    {
        $reader = new Ole2Reader($bin);

        return $this->rebuild($bin, $reader->getStream('1Table'), $patch);
    }

    /**
     * @param \Closure(string): string $patch
     */
    private function rebuild(string $bin, string $tableStream, \Closure $patch): string
    {
        $reader = new Ole2Reader($bin);

        return (new Ole2Writer())
            ->addStream('1Table', $tableStream)
            ->addStream('WordDocument', $patch($reader->getStream('WordDocument')))
            ->build();
    }
}
