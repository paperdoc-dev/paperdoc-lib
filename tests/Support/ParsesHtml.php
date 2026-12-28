<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Image, ListBlock, ListItem, PageBreak, Paragraph, Table, TableCell, TextRun};
use Paperdoc\Parsers\HtmlParser;

/**
 * Parses HTML given as a string and describes the resulting model in a
 * compact form, so that a test can compare a whole paragraph (or a whole
 * document) at once.
 */
trait ParsesHtml
{
    private function parseHtml(string $html): DocumentInterface
    {
        $file = tempnam(sys_get_temp_dir(), 'paperdoc_html_');
        file_put_contents($file, $html);

        try {
            return (new HtmlParser())->parse($file);
        } finally {
            unlink($file);
        }
    }

    /**
     * Elements of the single section made of a body fragment.
     *
     * @return list<object>
     */
    private function elementsOf(string $body): array
    {
        $sections = $this->parseHtml('<html><body>' . $body . '</body></html>')->getSections();
        $this->assertCount(1, $sections);

        return array_values($sections[0]->getElements());
    }

    private function onlyTable(string $body): Table
    {
        $elements = $this->elementsOf($body);
        $this->assertCount(1, $elements);
        $this->assertInstanceOf(Table::class, $elements[0]);

        return $elements[0];
    }

    /**
     * One string per element: the text of a paragraph, `img:src`,
     * `ul[item, item]`, `table[cell | cell / cell]`, `---` for a page break.
     *
     * @param iterable<object> $elements
     * @return list<string>
     */
    private function describe(iterable $elements): array
    {
        $out = [];

        foreach ($elements as $element) {
            $out[] = match (true) {
                $element instanceof Paragraph => $element->getPlainText(),
                $element instanceof Image     => 'img:' . $element->getSrc(),
                $element instanceof PageBreak => '---',
                $element instanceof ListBlock => ($element->isOrdered() ? 'ol[' : 'ul[')
                    . implode(', ', array_map($this->describeItem(...), $element->getItems())) . ']',
                $element instanceof Table     => 'table[' . implode(' / ', array_map(
                    fn ($row) => implode(' | ', array_map($this->describeCell(...), $row->getCells())),
                    $element->getRows(),
                )) . ']',
                default                       => $element::class,
            };
        }

        return $out;
    }

    private function describeItem(ListItem $item): string
    {
        return implode(' + ', [$item->getPlainText(), ...$this->describe($item->getBlocks())]);
    }

    private function describeCell(TableCell $cell): string
    {
        return implode(' + ', $this->describe($cell->getElements()));
    }

    /**
     * Each run as `text`, followed by the marks it carries:
     * `text{b,i,u,#color,->href}`.
     *
     * @param iterable<TextRun> $runs
     * @return list<string>
     */
    private function describeRuns(iterable $runs): array
    {
        $out = [];

        foreach ($runs as $run) {
            $style = $run->getStyle();
            $marks = array_filter([
                $style?->isBold() ? 'b' : null,
                $style?->isItalic() ? 'i' : null,
                $style?->isUnderline() ? 'u' : null,
                $style !== null && $style->getColor() !== '#000000' ? $style->getColor() : null,
                $run->getLink() !== null ? '->' . $run->getLink()->getHref() : null,
            ]);

            $out[] = $run->getText() . ($marks === [] ? '' : '{' . implode(',', $marks) . '}');
        }

        return $out;
    }

    /**
     * Runs of a fragment that makes exactly one paragraph.
     *
     * @return list<string>
     */
    private function runsOf(string $body): array
    {
        $elements = $this->elementsOf($body);
        $this->assertCount(1, $elements, implode(' // ', $this->describe($elements)));
        $this->assertInstanceOf(Paragraph::class, $elements[0]);

        return $this->describeRuns($elements[0]->getRuns());
    }
}
