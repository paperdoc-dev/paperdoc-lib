<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Parsers\DocParser;
use Paperdoc\Renderers\DocRenderer;
use Paperdoc\Tests\Support\BuildsWordDocuments;

/**
 * In a line of text a tab separates two columns — it is how DocRenderer
 * writes a table row —, so the tabs at both ends stand for empty cells.
 */
class DocParserTabsTest extends TestCase
{
    use BuildsWordDocuments;

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_doc_tabs_' . uniqid() . '.doc';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function test_empty_cells_at_both_ends_of_a_rendered_row_keep_their_column(): void
    {
        $table = new Table();

        foreach ([['H1', 'H2', 'H3'], ['', 'b', 'c'], ['a', '', '']] as $texts) {
            $row = new TableRow();

            foreach ($texts as $text) {
                $row->addCell((new TableCell())->addElement((new Paragraph())->addRun(new TextRun($text))));
            }

            $table->addRow($row);
        }

        $document = (new Document('doc'))->addSection((new Section('main'))->addElement($table));

        $this->assertSame(["H1\tH2\tH3", "\tb\tc", "a\t\t"], $this->parse((new DocRenderer())->render($document)));
    }

    public function test_empty_first_cell_without_paragraph_properties(): void
    {
        $bin = $this->buildWordDocument([["H1\x07H2\x07H3\x07\x07\x07b\x07c\x07\x07End\r", false]]);

        $this->assertSame(["H1\tH2\tH3", "\tb\tc", 'End'], $this->parse($bin));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function paragraphs(): iterable
    {
        yield 'tab indent' => ["\tIndented\r", ["\tIndented"]];
        yield 'spaces around the text' => ["  text  \r", ['text']];
        yield 'spaces outside the tabs' => [" \ta\t \r", ["\ta\t"]];
        yield 'line breaks around the text' => ["\x0Btext\x0B\r", ['text']];
        yield 'blank lines stay out, tabs or not' => ["a\r \r\t\r\t \t\r\x0B\t\x0B\rb\r", ['a', 'b']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('paragraphs')]
    public function test_blanks_around_a_paragraph(string $text, array $expected): void
    {
        $this->assertSame($expected, $this->parse($this->buildWordDocument([[$text, true]])));
    }

    /** @return list<string> */
    private function parse(string $bin): array
    {
        file_put_contents($this->path, $bin);
        $texts = [];

        foreach ((new DocParser())->parse($this->path)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $this->assertInstanceOf(Paragraph::class, $element);
                $texts[] = $element->getPlainText();
            }
        }

        return $texts;
    }
}
