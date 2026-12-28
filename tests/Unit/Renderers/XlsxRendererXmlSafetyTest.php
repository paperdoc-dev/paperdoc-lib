<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table};
use Paperdoc\Renderers\XlsxRenderer;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;

/**
 * Whatever the text of a document contains, every part of the workbook
 * is well-formed XML and no text disappears.
 */
class XlsxRendererXmlSafetyTest extends TestCase
{
    use BuildsXlsxWorkbooks;

    public function test_control_characters_do_not_break_any_part(): void
    {
        $parts = $this->render("Ann\x01ual", "J\x0Cane", "Sa\x0Bles", [
            ["before\x0Bafter", "form\x0Cfeed", "nul\x00", "\u{FFFE}bom\u{FFFF}"],
            ["tab\tkept", "line\nkept", '<b>&"\'', '📈'],
        ]);

        $this->assertSame(
            ['beforeafter', 'formfeed', 'nul', 'bom', "tab\tkept", "line\nkept", '<b>&"\'', '📈'],
            $this->sharedStrings($parts),
        );
        $this->assertStringContainsString('name="Sales"', $parts['xl/workbook.xml']);
        $this->assertStringContainsString('>Annual<', $parts['docProps/core.xml']);
        $this->assertStringContainsString('>Jane<', $parts['docProps/core.xml']);
    }

    public function test_text_that_is_not_utf8_is_not_emptied(): void
    {
        // "café crème" in Latin-1.
        $parts = $this->render("R\xE9sum\xE9", "Zo\xE9", "Donn\xE9es", [["caf\xE9 cr\xE8me", 'ok']]);

        $this->assertSame(["caf\u{FFFD} cr\u{FFFD}me", 'ok'], $this->sharedStrings($parts));
        $this->assertStringContainsString("R\u{FFFD}sum\u{FFFD}", $parts['docProps/core.xml']);
        $this->assertStringContainsString("Zo\u{FFFD}", $parts['docProps/core.xml']);
        $this->assertStringContainsString("Donn\u{FFFD}es", $parts['xl/workbook.xml']);
    }

    /**
     * @param  list<list<string>> $rows
     * @return array<string, string> parts, all of them checked to be well-formed
     */
    private function render(string $title, string $author, string $sheet, array $rows): array
    {
        $table = new Table();
        foreach ($rows as $row) {
            $table->addRowFromArray($row);
        }

        $document = Document::make('xlsx', $title);
        $document->setMetadata('author', $author);
        $document->addSection((new Section($sheet))->addElement($table));

        $parts = $this->xlsxParts((new XlsxRenderer())->render($document));

        foreach ($parts as $xml) {
            $this->xlsxXPath($xml);
        }

        return $parts;
    }

    /**
     * @param  array<string, string> $parts
     * @return list<string>
     */
    private function sharedStrings(array $parts): array
    {
        $strings = [];

        foreach ($this->xlsxXPath($parts['xl/sharedStrings.xml'])->query('//s:si') ?: [] as $item) {
            $strings[] = $item->textContent;
        }

        return $strings;
    }
}
