<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\{DocumentElementInterface, DocumentInterface, RendererInterface};
use Paperdoc\Document\{Blockquote, CodeBlock, Heading, ListBlock, Paragraph, TableCell, TextRun, TextZone};
use Paperdoc\Document\Style\{ParagraphStyle, TextStyle};
use Paperdoc\Exceptions\RendererException;

abstract class AbstractRenderer implements RendererInterface
{
    public function save(DocumentInterface $document, string $filename): void
    {
        $this->ensureDirectoryWritable($filename);
        $this->writeFile($filename, $this->render($document));
    }

    /**
     * Writes a rendered document to disk and reports a failure: a save()
     * that returns normally has produced the file.
     *
     * @throws RendererException
     */
    protected function writeFile(string $filename, string $content): void
    {
        // Silenced for the same reason as mkdir() below: the exception
        // says it, once.
        if (@file_put_contents($filename, $content) === false) {
            throw new RendererException("Impossible d'écrire le fichier : {$filename}");
        }
    }

    /**
     * The text of a table cell on one line, for the formats whose cells hold
     * nothing else. `TableCell::getPlainText()` only knows paragraphs: lists,
     * headings, code blocks and quotations are kept here.
     */
    protected function textOfCell(TableCell $cell): string
    {
        $parts = [];

        foreach ($this->flattenBlocks($cell->getElements()) as $element) {
            if ($element instanceof Paragraph) {
                $parts[] = $element->getPlainText();
            }
        }

        return implode(' ', $parts);
    }

    /**
     * The same content with headings, lists, code blocks, quotations and
     * text zones turned into plain paragraphs, for the formats that have
     * no construct of their own for them (CSV, XLS, XLSX, DOC, PPT, PPTX):
     * their text is kept instead of being left out of the output.
     *
     * - a heading becomes a paragraph carrying its runs and its level
     *   (`ParagraphStyle::getHeadingLevel()`);
     * - a list becomes one paragraph per item, prefixed with `• ` or its
     *   number and indented by two spaces per nesting level, followed by
     *   the blocks nested in the item;
     * - a code block becomes one monospaced paragraph per line;
     * - a quotation and a text zone are replaced by what they contain.
     *
     * Every other element (paragraph, table, image, page break…) is
     * returned as it is, in document order.
     *
     * @param  iterable<DocumentElementInterface> $elements
     * @return list<DocumentElementInterface>
     */
    protected function flattenBlocks(iterable $elements, int $depth = 0): array
    {
        $flat = [];

        foreach ($elements as $element) {
            if ($element instanceof Heading) {
                $paragraph = new Paragraph(ParagraphStyle::make()->setHeadingLevel($element->getLevel()));

                foreach ($element->getRuns() as $run) {
                    $paragraph->addRun($run);
                }

                $flat[] = $paragraph;
            } elseif ($element instanceof ListBlock) {
                $number = $element->getStart();

                foreach ($element->getItems() as $item) {
                    $marker = $element->isOrdered() ? $number++ . '. ' : '• ';
                    $paragraph = new Paragraph();
                    $paragraph->addRun(new TextRun(str_repeat('  ', $depth) . $marker));

                    foreach ($item->getRuns() as $run) {
                        $paragraph->addRun($run);
                    }

                    $flat[] = $paragraph;

                    foreach ($this->flattenBlocks($item->getBlocks(), $depth + 1) as $nested) {
                        $flat[] = $nested;
                    }
                }
            } elseif ($element instanceof CodeBlock) {
                $monospace = TextStyle::make()->setFontFamily('Courier');

                foreach ($element->getLines() as $line) {
                    $paragraph = new Paragraph();
                    $paragraph->addRun(new TextRun($line, $monospace));
                    $flat[] = $paragraph;
                }
            } elseif ($element instanceof Blockquote) {
                foreach ($this->flattenBlocks($element->getElements(), $depth) as $nested) {
                    $flat[] = $nested;
                }
            } elseif ($element instanceof TextZone) {
                foreach ($element->getParagraphs() as $paragraph) {
                    $flat[] = $paragraph;
                }
            } else {
                $flat[] = $element;
            }
        }

        return $flat;
    }

    /**
     * @throws RendererException
     */
    protected function ensureDirectoryWritable(string $filename): void
    {
        $dir = dirname($filename);

        // The failure is reported by the exception below; the PHP warning
        // would say the same thing a second time (and pre-empt the
        // exception wherever warnings are turned into errors). The second
        // is_dir() covers a directory created concurrently.
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RendererException("Impossible de créer le répertoire : {$dir}");
        }

        if (! is_writable($dir)) {
            throw new RendererException("Répertoire non accessible en écriture : {$dir}");
        }
    }
}
