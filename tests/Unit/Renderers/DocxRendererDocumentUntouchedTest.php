<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Heading, ListBlock, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\DocxRenderer;

/**
 * Rendering reads the document: it never changes it.
 */
class DocxRendererDocumentUntouchedTest extends TestCase
{
    private function documentXml(Document $document): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_same_');

        try {
            file_put_contents($tmp, (new DocxRenderer())->render($document));

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            return $xml;
        } finally {
            @unlink($tmp);
        }
    }

    private function documentWithStyledHeaderRow(): Document
    {
        $doc = Document::make('docx', 'Prices');
        $section = Section::make('main');
        $section->addElement(Heading::make('Prices', 1, 'prices'));

        $header = new TableRow();
        $header->setHeader(true);
        $header->addCell((new TableCell())->addElement(
            (new Paragraph())->addRun(new TextRun(
                'Old price',
                TextStyle::make()->setItalic()->setStrikethrough()->setHighlight('#FFF3B0')->setLetterSpacing(1.5),
            ))
        ));
        $header->addCell((new TableCell())->addElement(
            (new Paragraph())->addRun(new TextRun('Plain header'))
        ));
        $header->addCell((new TableCell())->addElement(
            (new Paragraph())->addRun(new TextRun('Linked', null, TextLink::make('https://example.com')))
        ));

        $table = new Table();
        $table->addRow($header);
        $table->addRowFromArray(['10', '20', '30']);
        $section->addElement($table);

        $list = ListBlock::ordered();
        $list->addText('one');
        $section->addElement($list);

        $doc->addSection($section);

        return $doc;
    }

    public function test_render_leaves_the_document_as_it_was_given(): void
    {
        $doc = $this->documentWithStyledHeaderRow();
        $before = json_encode($doc, JSON_THROW_ON_ERROR);

        (new DocxRenderer())->render($doc);

        $this->assertSame($before, json_encode($doc, JSON_THROW_ON_ERROR));
    }

    public function test_header_row_runs_keep_their_own_style_objects(): void
    {
        $doc = $this->documentWithStyledHeaderRow();

        $table = $doc->getSections()[0]->getElements()[1];
        $this->assertInstanceOf(Table::class, $table);
        $cells = $table->getRows()[0]->getCells();

        $styled = $cells[0]->getElements()[0];
        $plain = $cells[1]->getElements()[0];
        $this->assertInstanceOf(Paragraph::class, $styled);
        $this->assertInstanceOf(Paragraph::class, $plain);
        $style = $styled->getRuns()[0]->getStyle();

        (new DocxRenderer())->render($doc);

        $this->assertSame($style, $styled->getRuns()[0]->getStyle());
        $this->assertNotNull($style);
        $this->assertFalse($style->isBold());
        $this->assertTrue($style->isStrikethrough());
        $this->assertSame('#FFF3B0', $style->getHighlight());
        $this->assertNull($plain->getRuns()[0]->getStyle());
    }

    public function test_header_cells_are_bold_and_keep_strikethrough_and_highlight(): void
    {
        $xml = $this->documentXml($this->documentWithStyledHeaderRow());

        $this->assertStringContainsString(
            '<w:rPr><w:b/><w:bCs/><w:i/><w:iCs/><w:strike/><w:shd w:val="clear" w:color="auto" w:fill="FFF3B0"/></w:rPr>'
            . '<w:t>Old price</w:t>',
            $xml,
        );
        $this->assertStringContainsString('<w:rPr><w:b/><w:bCs/></w:rPr><w:t>Plain header</w:t>', $xml);
        // Body rows are not bold.
        $this->assertStringContainsString('<w:r><w:t>10</w:t></w:r>', $xml);
    }

    public function test_rendering_twice_gives_the_same_document_part(): void
    {
        $doc = $this->documentWithStyledHeaderRow();

        $first = $this->documentXml($doc);
        $second = $this->documentXml($doc);

        $this->assertSame($first, $second);
    }
}
