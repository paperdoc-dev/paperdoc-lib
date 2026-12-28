<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section, Table, TableCell, TableRow, TextZone};
use Paperdoc\Document\Style\{ParagraphStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Renderers\DocxRenderer;

/**
 * The text of a TextZone is part of the document: in DOCX it is written
 * as ordinary paragraphs, where the zone stands among the elements.
 */
class DocxRendererTextZoneTest extends TestCase
{
    private function documentXml(Document $document): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_zone_');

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

    public function test_text_zone_paragraphs_are_written_in_the_text_flow(): void
    {
        $doc = Document::make('docx', 'Cover');
        $section = Section::make('cover');
        $section->addParagraph('Before the zones');

        $title = $section->addTextZone(60, 200, 480, 80);
        $title->addText(
            'ANNUAL REPORT 2024',
            TextStyle::make()->setBold()->setFontSize(28),
            ParagraphStyle::make()->setAlignment(Alignment::CENTER),
        );
        $title->addText('Second line of the title zone');

        $section->addTextZone(60, 300, 480, 40)->addText('Prepared for the board of directors');
        $section->addParagraph('Flow paragraph after the zones');
        $doc->addSection($section);

        $xml = $this->documentXml($doc);

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $paragraphs = [];
        foreach ($dom->getElementsByTagName('p') as $p) {
            $paragraphs[] = $p->textContent;
        }

        $this->assertSame([
            'Before the zones',
            'ANNUAL REPORT 2024',
            'Second line of the title zone',
            'Prepared for the board of directors',
            'Flow paragraph after the zones',
        ], $paragraphs);

        // The paragraphs keep their own styles.
        $this->assertMatchesRegularExpression(
            '#<w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:bCs/><w:sz w:val="56"/><w:szCs w:val="56"/></w:rPr><w:t>ANNUAL REPORT 2024</w:t>#',
            $xml,
        );
    }

    public function test_empty_text_zone_writes_nothing(): void
    {
        $doc = Document::make('docx');
        $section = Section::make('main');
        $section->addTextZone(0, 0, 100, 100);
        $section->addParagraph('only');
        $doc->addSection($section);

        $xml = $this->documentXml($doc);

        $this->assertSame(1, substr_count($xml, '<w:p>'));
    }

    public function test_text_zone_inside_a_table_cell_keeps_its_text(): void
    {
        $zone = TextZone::at(0, 0, 100, 40);
        $zone->addText('zone in a cell');

        $table = new Table();
        $table->addRow((new TableRow())->addCell((new TableCell())->addElement($zone)));

        $doc = Document::make('docx');
        $doc->openSection()->addElement($table);

        $xml = $this->documentXml($doc);

        $this->assertStringContainsString('<w:t>zone in a cell</w:t></w:r></w:p></w:tc>', $xml);
    }
}
