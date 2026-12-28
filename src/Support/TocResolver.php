<?php

declare(strict_types=1);

namespace Paperdoc\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Blockquote, Bookmark, Heading, ListBlock, Paragraph, Table};

/**
 * Walks a document once, assigns every heading a stable anchor
 * (explicit id, or a generated one) and exposes the flat entry list
 * used by the TableOfContents renderers.
 *
 * A heading is a Heading element or a paragraph whose style has a heading
 * level (`Section::addHeading()` and the parsers create the latter).
 * Headings inside table cells are not listed: the renderers print the
 * content of a cell inline, where nothing can carry their anchor.
 */
final class TocResolver
{
    /** @var array<int, string> spl_object_id(Heading|Paragraph) => anchor */
    private array $anchors = [];

    /** @var array<string, true> anchors in use: explicit ids first, then the generated ones */
    private array $taken = [];

    /** Number of the last generated anchor. */
    private int $lastNumber = 0;

    /** @var list<array{level: int, text: string, anchor: string, generated: bool}> */
    private array $entries = [];

    public function __construct(DocumentInterface $document)
    {
        // Explicit ids first, wherever they are: a generated anchor must not
        // take one that only appears further down.
        foreach ($document->getSections() as $section) {
            $this->collectExplicitIds($section->getElements());
        }

        foreach ($document->getSections() as $section) {
            $this->walk($section->getElements());
        }
    }

    /**
     * The anchor of a heading; an empty string when the element is not one.
     */
    public function anchorFor(Heading|Paragraph $heading): string
    {
        return $this->anchors[spl_object_id($heading)]
            ?? ($heading instanceof Heading ? $heading->getId() : '');
    }

    /** @return list<array{level: int, text: string, anchor: string, generated: bool}> */
    public function entries(int $maxLevel = 6): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (array $e): bool => $e['level'] <= $maxLevel,
        ));
    }

    public function hasEntries(): bool
    {
        return $this->entries !== [];
    }

    /** @param iterable<mixed> $elements */
    private function collectExplicitIds(iterable $elements): void
    {
        foreach ($elements as $element) {
            if ($element instanceof Heading || $element instanceof Bookmark) {
                if ($element->getId() !== '') {
                    $this->taken[$element->getId()] = true;
                }
            } elseif ($element instanceof ListBlock) {
                foreach ($element->getItems() as $item) {
                    $this->collectExplicitIds($item->getBlocks());
                }
            } elseif ($element instanceof Blockquote) {
                $this->collectExplicitIds($element->getElements());
            } elseif ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    foreach ($row->getCells() as $cell) {
                        $this->collectExplicitIds($cell->getElements());
                    }
                }
            }
        }
    }

    /** @param iterable<mixed> $elements */
    private function walk(iterable $elements): void
    {
        foreach ($elements as $element) {
            if ($element instanceof Heading) {
                $this->addEntry($element, $element->getLevel(), $element->getPlainText(), $element->getId());
            } elseif ($element instanceof Paragraph) {
                $level = $element->getStyle()?->getHeadingLevel();

                // The renderers print any other level as body text. An empty
                // paragraph left in a heading style, common in Word files,
                // would only be a blank line of the table of contents.
                if ($level !== null && $level >= 1 && $level <= 6
                    && preg_match('/[^\s\x{00A0}]/u', $element->getPlainText()) !== 0) {
                    $this->addEntry($element, $level, $element->getPlainText());
                }
            } elseif ($element instanceof ListBlock) {
                foreach ($element->getItems() as $item) {
                    $this->walk($item->getBlocks());
                }
            } elseif ($element instanceof Blockquote) {
                $this->walk($element->getElements());
            }
        }
    }

    private function addEntry(Heading|Paragraph $element, int $level, string $text, string $id = ''): void
    {
        // The same object may be in the document several times. It is printed
        // with one anchor: all its entries have to point to that one.
        $anchor = $this->anchors[spl_object_id($element)]
            ??= $id !== '' ? $id : $this->generateAnchor();

        $this->entries[] = [
            'level'     => max(1, min(6, $level)),
            'text'      => $text,
            'anchor'    => $anchor,
            'generated' => $id === '',
        ];
    }

    private function generateAnchor(): string
    {
        // Every number between the position of the heading and the last one
        // given is taken. Searching them again for each heading would take a
        // time quadratic in the number of explicit ids of this form.
        $number = max(count($this->entries), $this->lastNumber) + 1;

        while (isset($this->taken['paperdoc-h' . $number])) {
            $number++;
        }

        $this->taken['paperdoc-h' . $number] = true;
        $this->lastNumber = $number;

        return 'paperdoc-h' . $number;
    }
}
