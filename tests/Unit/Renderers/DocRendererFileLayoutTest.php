<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section};
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\DocRenderer;
use Paperdoc\Support\Ole2\Ole2Reader;

/**
 * Where a Word 97 file keeps its text, read from the bytes as [MS-DOC]
 * lays them out. DocParser is not used here on purpose: it finds the text
 * of a file whose piece table pointer is wrong, which Word and
 * LibreOffice do not.
 */
class DocRendererFileLayoutTest extends TestCase
{
    public function test_file_information_block_is_the_one_of_word_97(): void
    {
        [$word] = $this->streams('Первый абзац', '第二段落');

        $this->assertSame(0xA5EC, $this->uint16($word, 0), 'wIdent');
        $this->assertSame(0x00C1, $this->uint16($word, 2), 'nFib');
        $this->assertSame(14, $this->uint16($word, 32), 'csw');
        $this->assertSame(22, $this->uint16($word, 62), 'cslw');
        // [MS-DOC] 2.5.1: nFib 0x00C1 imposes 93 pairs and no FibRgCswNew.
        $this->assertSame(93, $this->uint16($word, 152), 'cbRgFcLcb');
        $this->assertSame(0, $this->uint16($word, 154 + 93 * 8), 'cswNew');
    }

    public function test_piece_table_is_found_at_its_place_and_leads_to_the_text(): void
    {
        [$word, $table] = $this->streams('Первый абзац', '第二段落 😀');
        $expected = mb_convert_encoding("Первый абзац\r第二段落 😀\r", 'UTF-16LE', 'UTF-8');
        $characters = intdiv(strlen($expected), 2);

        $fcClx  = $this->uint32($word, 0x1A2);
        $lcbClx = $this->uint32($word, 0x1A6);
        $clx = substr($table, $fcClx, $lcbClx);

        // One Pcdt holding a PlcPcd of one piece: 2 positions, 1 descriptor.
        $this->assertSame(21, strlen($clx));
        $this->assertSame("\x02", $clx[0]);
        $this->assertSame(16, $this->uint32($clx, 1));
        $this->assertSame([0, $characters], [$this->uint32($clx, 5), $this->uint32($clx, 9)]);

        $fc = $this->uint32($clx, 15);
        $this->assertSame(0, $fc & 0x40000000, 'UTF-16LE piece');
        $this->assertSame($expected, substr($word, $fc));

        $this->assertSame($characters, $this->uint32($word, 64 + 3 * 4), 'ccpText');
        $this->assertSame($fc, $this->uint32($word, 24), 'fcMin');
        $this->assertSame(strlen($word), $this->uint32($word, 28), 'fcMac');
        $this->assertSame(strlen($word), $this->uint32($word, 64), 'cbMac');
    }

    public function test_document_without_text_still_has_its_final_paragraph_mark(): void
    {
        [$word, $table] = $this->streams();

        $this->assertSame(1, $this->uint32($word, 64 + 3 * 4), 'ccpText');
        $this->assertSame([0, 1], [$this->uint32($table, 5), $this->uint32($table, 9)]);
        $this->assertSame("\r\x00", substr($word, $this->uint32($table, 15)));
    }

    public function test_failed_write_is_reported(): void
    {
        // A directory cannot be written as a file, not even by root.
        $directory = sys_get_temp_dir() . '/paperdoc_doc_save_' . uniqid();
        mkdir($directory . '/taken.doc', 0755, true);

        try {
            $this->expectException(RendererException::class);
            (new DocRenderer())->save($this->document('Text'), $directory . '/taken.doc');
        } finally {
            rmdir($directory . '/taken.doc');
            rmdir($directory);
        }
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * @return array{0: string, 1: string} WordDocument and 0Table
     */
    private function streams(string ...$paragraphs): array
    {
        $reader = new Ole2Reader((new DocRenderer())->render($this->document(...$paragraphs)));

        return [$reader->getStream('WordDocument'), $reader->getStream('0Table')];
    }

    private function document(string ...$paragraphs): Document
    {
        $section = new Section('main');

        foreach ($paragraphs as $paragraph) {
            $section->addText($paragraph);
        }

        return (new Document('doc'))->addSection($section);
    }

    private function uint16(string $data, int $offset): int
    {
        return ord($data[$offset]) | ord($data[$offset + 1]) << 8;
    }

    private function uint32(string $data, int $offset): int
    {
        return $this->uint16($data, $offset) | $this->uint16($data, $offset + 2) << 16;
    }
}
