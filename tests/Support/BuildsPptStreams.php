<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Paragraph;
use Paperdoc\Parsers\PptParser;
use Paperdoc\Support\Ole2\Ole2Writer;

/**
 * Hand-written .ppt files ([MS-PPT]): a test lays out the exact records it
 * is about, including those the library's own renderer never produces.
 */
trait BuildsPptStreams
{
    private function pptAtom(int $type, string $data, int $instance = 0, int $version = 0): string
    {
        return pack('v', ($instance << 4) | $version) . pack('v', $type) . pack('V', strlen($data)) . $data;
    }

    private function pptContainer(int $type, string $content, int $instance = 0): string
    {
        return $this->pptAtom($type, $content, $instance, 0x0F);
    }

    /** A text as PowerPoint stores it: its type, then its characters. */
    private function pptText(string $text, int $type = 4): string
    {
        return $this->pptAtom(0x0F9F, pack('V', $type))
            . (mb_check_encoding($text, 'ASCII')
                ? $this->pptAtom(0x0FA8, $text)
                : $this->pptAtom(0x0FA0, mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')));
    }

    /** A shape whose text box holds the given records. */
    private function pptShape(string $records): string
    {
        return $this->pptContainer(0xF004, $this->pptContainer(0xF00D, $records));
    }

    /** The drawing of a slide, a master or a notes page. */
    private function pptDrawing(string $shapes): string
    {
        return $this->pptContainer(0x040C, $this->pptContainer(0xF002, $this->pptContainer(0xF003, $shapes)));
    }

    /** What PowerPoint adds to slides to say which version wrote them. */
    private function pptTags(): string
    {
        return $this->pptContainer(0x1388, $this->pptContainer(
            0x138A,
            $this->pptAtom(0x0FBA, mb_convert_encoding('___PPT10', 'UTF-16LE', 'UTF-8')) . $this->pptAtom(0x138B, str_repeat("\0", 8)),
        ));
    }

    private function pptSlide(string $shapes): string
    {
        return $this->pptContainer(0x03EE, $this->pptAtom(0x03EF, str_repeat("\0", 24), 0, 2) . $this->pptDrawing($shapes) . $this->pptTags());
    }

    private function pptMaster(): string
    {
        return $this->pptContainer(0x03F8, $this->pptDrawing(
            $this->pptShape($this->pptText('Click to edit Master title style', 0))
            . $this->pptShape($this->pptText("Click to edit Master text styles\rSecond level", 1)),
        ));
    }

    /** Announces a slide in the list of the document. */
    private function pptSlidePersist(int $persistId, int $slideId): string
    {
        return $this->pptAtom(0x03F3, pack('V5', $persistId, 0, 0, $slideId, 0));
    }

    /**
     * @param string $slideList records of the list of slides
     */
    private function pptDocument(string $slideList): string
    {
        return $this->pptContainer(0x03E8,
            $this->pptAtom(0x03E9, str_repeat("\0", 40), 0, 1)
            . $this->pptContainer(0x0FF0, $this->pptSlidePersist(2, 0x80000000), 1)
            . $this->pptContainer(0x0FF0, $slideList, 0)
            . $this->pptAtom(0x03EA, ''));
    }

    /**
     * A persist directory and the user edit it belongs to.
     *
     * @param int             $position   where the records will sit in the stream
     * @param array<int, int> $offsets    persist id => offset
     * @param int             $lastEdit   offset of the previous user edit, 0 when there is none
     * @param int             $documentId persist id of the document
     *
     * @return array{string, int} the records, and the offset of the user edit
     */
    private function pptEdit(int $position, array $offsets, int $lastEdit = 0, int $documentId = 1): array
    {
        $directory = '';

        foreach ($offsets as $id => $offset) {
            $directory .= pack('V2', $id | (1 << 20), $offset);
        }

        $directory = $this->pptAtom(0x1772, $directory);
        $edit = $this->pptAtom(0x0FF5, pack('V', 256) . "\0\0\0\3" . pack('V5', $lastEdit, $position, $documentId, 10, 1));

        return [$directory . $edit, $position + strlen($directory)];
    }

    /**
     * Writes a file whose objects are reached through a persist directory.
     *
     * @param array<int, string> $objects persist id => record (1 is the document)
     */
    private function writePpt(string $path, array $objects): void
    {
        $stream = '';
        $offsets = [];

        foreach ($objects as $id => $record) {
            $offsets[$id] = strlen($stream);
            $stream .= $record;
        }

        [$records, $edit] = $this->pptEdit(strlen($stream), $offsets);
        $this->writePptStream($path, $stream . $records, $edit);
    }

    private function writePptStream(string $path, string $stream, int $currentEdit = 0): void
    {
        file_put_contents($path, (new Ole2Writer())
            ->addStream('PowerPoint Document', $stream)
            ->addStream('Current User', $this->pptAtom(0x0FF6, pack('V3', 0x14, 0xE391C05F, $currentEdit) . str_repeat("\0", 8)))
            ->build());
    }

    private function pptPath(): string
    {
        return sys_get_temp_dir() . '/paperdoc_ppt_' . uniqid('', true) . '.ppt';
    }

    /**
     * Parses a file and removes it.
     *
     * @return array<string, list<string>> section name => text of its paragraphs
     */
    private function parsePpt(string $path): array
    {
        try {
            return $this->pptSections((new PptParser())->parse($path));
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function pptSections(DocumentInterface $document): array
    {
        $sections = [];

        foreach ($document->getSections() as $section) {
            $sections[$section->getName()] = [];

            foreach ($section->getElements() as $element) {
                if ($element instanceof Paragraph) {
                    $sections[$section->getName()][] = $element->getPlainText();
                }
            }
        }

        return $sections;
    }
}
