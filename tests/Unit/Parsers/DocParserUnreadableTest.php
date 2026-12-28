<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Paragraph, Table};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\DocParser;
use Paperdoc\Renderers\DocRenderer;
use Paperdoc\Support\Ole2\{Ole2Reader, Ole2Writer};
use Paperdoc\Tests\Support\BuildsWordDocuments;

/**
 * A .doc whose text cannot be read is refused: an empty document, or
 * ciphertext, would pass for the content of the file.
 */
class DocParserUnreadableTest extends TestCase
{
    use BuildsWordDocuments;

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_doc_unreadable_' . uniqid() . '.doc';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /* =============================================================
     | Password
     |============================================================= */

    public function test_password_protected_file_written_by_libreoffice_is_refused(): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('mot de passe');

        (new DocParser())->parse(dirname(__DIR__, 2) . '/Fixtures/Doc/libreoffice-password.doc');
    }

    public function test_encryption_flag_is_enough_to_refuse_the_file(): void
    {
        // fEncrypted (0x0100) covers encryption and XOR obfuscation alike
        // ([MS-DOC] 2.5.2); 0x1200 is what the same file has without it.
        $bin = $this->withStreams(
            $this->buildWordDocument([["Text that would look like a normal paragraph.\r", true]]),
            static fn (string $wordDocument): string => substr_replace($wordDocument, pack('v', 0x1300), 10, 2),
        );

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('mot de passe');

        $this->parse($bin);
    }

    /* =============================================================
     | Truncated files
     |============================================================= */

    /**
     * @return iterable<string, array{bool}>
     */
    public static function streamOrders(): iterable
    {
        yield 'table stream before the text' => [true];
        yield 'table stream after the text' => [false];
    }

    /**
     * [MS-CFB] fixes no order for the sectors: when the directory comes
     * first, a file cut short still opens and only its streams are
     * incomplete.
     */
    #[DataProvider('streamOrders')]
    public function test_file_cut_short_is_never_read_as_something_else(bool $tableFirst): void
    {
        // The empty cell at the start of the second row is what makes the
        // rows unreadable without the paragraph properties, which come
        // after the text.
        $texts = array_map(static fn (int $i): string => sprintf('Paragraph %03d of the report.', $i), range(0, 299));
        $bin = $this->buildWordDocument(
            [[implode("\r", $texts) . "\rH1\x07H2\x07\x07\x07b\x07\x07End.\r", true]],
            [
                [300 * strlen($texts[0] . "\r"), ''],
                [3, "\x16\x24\x01"], [3, "\x16\x24\x01"], [1, "\x16\x24\x01\x17\x24\x01"],
                [1, "\x16\x24\x01"], [2, "\x16\x24\x01"], [1, "\x16\x24\x01\x17\x24\x01"],
                [5, ''],
            ],
        );

        $reader = new Ole2Reader($bin);
        $streams = ['1Table' => $reader->getStream('1Table'), 'WordDocument' => $reader->getStream('WordDocument')];
        $bin = $this->directoryFirst($tableFirst ? $streams : array_reverse($streams, true));

        $full = $this->parse($bin);
        $this->assertSame([...$texts, Table::class, 'End.'], $full);

        $refused = 0;

        for ($length = 512; $length < strlen($bin); $length += 512) {
            try {
                $this->assertSame($full, $this->parse(substr($bin, 0, $length)), "cut at {$length} bytes");
            } catch (ParserException) {
                $refused++;
            }
        }

        $this->assertGreaterThan(18, $refused, 'the text alone takes 17 sectors');
    }

    public function test_text_outside_the_stream_is_reported_even_when_other_pieces_are_readable(): void
    {
        $bin = $this->withStreams(
            $this->buildWordDocument([["First piece.\r", true], ["Second piece.\r", true]]),
            static fn (string $wordDocument): string => substr($wordDocument, 0, 1024 + 20),
        );

        $this->expectException(ParserException::class);
        $this->parse($bin);
    }

    public function test_piece_table_outside_the_table_stream_is_reported(): void
    {
        $bin = $this->withStreams(
            $this->buildWordDocument([[str_repeat('Text the raw scan would find. ', 100) . "\r", true]]),
            static fn (string $wordDocument): string => $wordDocument,
            static fn (string $table): string => substr($table, 0, 10),
        );

        $this->expectException(ParserException::class);
        $this->parse($bin);
    }

    public function test_missing_table_stream_is_reported(): void
    {
        $reader = new Ole2Reader($this->buildWordDocument([["Text.\r", true]]));

        $this->expectException(ParserException::class);
        $this->parse((new Ole2Writer())->addStream('WordDocument', $reader->getStream('WordDocument'))->build());
    }

    public function test_blank_main_stream_is_reported(): void
    {
        // A download that reserved the room before receiving the content.
        $bin = $this->withStreams(
            $this->buildWordDocument([["Text.\r", true]]),
            static fn (string $wordDocument): string => str_repeat("\x00", strlen($wordDocument)),
        );

        $this->expectException(ParserException::class);
        $this->parse($bin);
    }

    public function test_empty_documents_are_not_truncated_ones(): void
    {
        $this->assertSame([], $this->parse($this->buildWordDocument([["\r", true]])));
        $this->assertSame([], $this->parse($this->buildWordDocument([['', false]])));
        $this->assertSame([], $this->parse((new DocRenderer())->render(new Document('doc'))));
    }

    public function test_text_of_a_word_95_file_is_still_looked_for(): void
    {
        // nFib 0x0068: a FIB of another layout, where the bytes read as
        // lcbClx are something else, and no table stream. The text can
        // only come from the raw scan.
        $text = 'A paragraph written by Word 95 in single-byte characters.';
        $stream = str_repeat("\xFF", 1024) . str_repeat("\x00", 1024) . $text . "\r";
        $stream = substr_replace($stream, pack('v', 0xA5DC) . pack('v', 0x0068) . pack('V', 0) . pack('v', 0) . pack('v', 0), 0, 12);
        $stream = substr_replace($stream, pack('v', 14), 32, 2);
        $stream = substr_replace($stream, pack('v', 22), 62, 2);
        $stream = substr_replace($stream, pack('v', 93), 152, 2);

        $this->assertSame([$text], $this->parse((new Ole2Writer())->addStream('WordDocument', $stream)->build()));
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /** @return list<string> */
    private function parse(string $bin): array
    {
        file_put_contents($this->path, $bin);
        $texts = [];

        foreach ((new DocParser())->parse($this->path)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $texts[] = $element instanceof Paragraph ? $element->getPlainText() : $element::class;
            }
        }

        return $texts;
    }

    /**
     * The same compound file with its two Word streams rewritten.
     *
     * @param \Closure(string): string      $wordDocument
     * @param \Closure(string): string|null $table
     */
    private function withStreams(string $bin, \Closure $wordDocument, ?\Closure $table = null): string
    {
        $reader = new Ole2Reader($bin);
        $tableStream = $reader->getStream('1Table');

        return (new Ole2Writer())
            ->addStream('1Table', $table === null ? $tableStream : $table($tableStream))
            ->addStream('WordDocument', $wordDocument($reader->getStream('WordDocument')))
            ->build();
    }

    /**
     * A version 3 compound file with the FAT and the directory before the
     * streams, all of them in ordinary sectors.
     *
     * @param array<string, string> $streams
     */
    private function directoryFirst(array $streams): string
    {
        $fat = [0xFFFFFFFD, 0xFFFFFFFE];   // sector 0: the FAT itself, sector 1: the directory
        $entries = $this->directoryEntry('Root Entry', 5, 0xFFFFFFFE, 0, child: 1);
        $body = '';
        $id = 0;

        foreach ($streams as $name => $content) {
            // Below 4096 bytes a stream belongs to the mini-stream.
            $content = str_pad($content, max(4096, (int) ceil(strlen($content) / 512) * 512), "\x00");
            $start = count($fat);
            $end = $start + intdiv(strlen($content), 512) - 1;

            for ($sector = $start; $sector < $end; $sector++) {
                $fat[] = $sector + 1;
            }

            $fat[] = 0xFFFFFFFE;
            $body .= $content;
            $right = ++$id < count($streams) ? $id + 1 : 0xFFFFFFFF;
            $entries .= $this->directoryEntry($name, 2, $start, strlen($content), right: $right);
        }

        $this->assertLessThanOrEqual(128, count($fat), 'one FAT sector');

        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 16)
            . pack('v5', 0x3E, 3, 0xFFFE, 9, 6) . str_repeat("\x00", 6)
            . pack('V9', 0, 1, 1, 0, 4096, 0xFFFFFFFE, 0, 0xFFFFFFFE, 0)
            . pack('V', 0) . str_repeat("\xFF", 108 * 4);

        return $header . str_pad(pack('V*', ...$fat), 512, "\xFF") . str_pad($entries, 512, "\x00") . $body;
    }

    private function directoryEntry(
        string $name,
        int $type,
        int $start,
        int $size,
        int $right = 0xFFFFFFFF,
        int $child = 0xFFFFFFFF,
    ): string {
        $utf16 = mb_convert_encoding("{$name}\0", 'UTF-16LE', 'UTF-8');

        return str_pad($utf16, 64, "\x00") . pack('v', strlen($utf16)) . chr($type) . "\x01"
            . pack('V3', 0xFFFFFFFF, $right, $child) . str_repeat("\x00", 36) . pack('V3', $start, $size, 0);
    }
}
