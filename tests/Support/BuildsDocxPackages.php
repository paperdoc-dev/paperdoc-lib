<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\{DocumentElementInterface, DocumentInterface};
use Paperdoc\Document\{Image, ListBlock, PageBreak, Paragraph, Table};
use Paperdoc\Parsers\DocxParser;

/**
 * Builds .docx packages part by part, with the markup Word writes and
 * independently of DocxRenderer: a test that only reads back what the
 * library wrote cannot see a mistake made on both sides.
 */
trait BuildsDocxPackages
{
    /**
     * @param array<string, string> $parts other parts of the package, by name
     */
    private function parseBody(string $body, array $parts = []): DocumentInterface
    {
        return $this->parsePackage(['word/document.xml' => $this->documentXml($body)] + $parts);
    }

    /**
     * @param array<string, string> $parts
     */
    private function parsePackage(array $parts): DocumentInterface
    {
        $path = sys_get_temp_dir() . '/paperdoc_docx_' . uniqid('', true) . '.docx';

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);

        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        try {
            return (new DocxParser())->parse($path);
        } finally {
            unlink($path);
        }
    }

    private function documentXml(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"'
            . ' xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"'
            . ' xmlns:v="urn:schemas-microsoft-com:vml">'
            . '<w:body>' . $body . '</w:body></w:document>';
    }

    /**
     * @param array<string, string> $targets relationship id → target of an image
     */
    private function imageRelationships(array $targets): string
    {
        $xml = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        foreach ($targets as $id => $target) {
            $xml .= '<Relationship Id="' . $id . '" Target="' . $target . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"/>';
        }

        return $xml . '</Relationships>';
    }

    /** A run holding some text. */
    private function r(string $text): string
    {
        return '<w:r><w:t xml:space="preserve">' . $text . '</w:t></w:r>';
    }

    /** A paragraph holding some runs. */
    private function p(string $runs, string $properties = ''): string
    {
        return '<w:p>' . ($properties === '' ? '' : "<w:pPr>{$properties}</w:pPr>") . $runs . '</w:p>';
    }

    /** A run holding an inline picture. */
    private function picture(string $relationshipId): string
    {
        return '<w:r><w:drawing><wp:inline><wp:extent cx="95250" cy="95250"/><wp:docPr id="1" name="Picture"/>'
            . '<a:graphic><a:graphicData><a:blip r:embed="' . $relationshipId . '"/></a:graphicData></a:graphic>'
            . '</wp:inline></w:drawing></w:r>';
    }

    /**
     * A run holding a text box the way Word writes one: a shape for recent
     * readers and the same content again, in VML, for older ones.
     */
    private function textBox(string $content): string
    {
        return '<w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><wp:anchor><a:graphic><a:graphicData>'
            . '<wps:wsp><wps:txbx><w:txbxContent>' . $content . '</w:txbxContent></wps:txbx></wps:wsp>'
            . '</a:graphicData></a:graphic></wp:anchor></w:drawing></mc:Choice><mc:Fallback><w:pict><v:shape><v:textbox>'
            . '<w:txbxContent>' . $content . '</w:txbxContent>'
            . '</v:textbox></v:shape></w:pict></mc:Fallback></mc:AlternateContent></w:r>';
    }

    /**
     * Elements of the whole document in order, one line each: `text` for a
     * paragraph, `H2 text` for a heading, `- a > (- a1) | - b` for a list,
     * `[a][b] / [c][d]` for a table, `<page break>`, `<image source>`.
     *
     * @return list<string>
     */
    private function outline(DocumentInterface $document): array
    {
        $lines = [];

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $lines[] = $this->describe($element);
            }
        }

        return $lines;
    }

    private function describe(DocumentElementInterface $element): string
    {
        if ($element instanceof Paragraph) {
            $level = $element->getStyle()?->getHeadingLevel();

            return ($level === null ? '' : "H{$level} ") . $element->getPlainText();
        }

        if ($element instanceof ListBlock) {
            $items = [];

            foreach ($element->getItems() as $item) {
                $line = ($element->isOrdered() ? '1. ' : '- ') . $item->getPlainText();

                foreach ($item->getBlocks() as $block) {
                    $line .= ' > (' . $this->describe($block) . ')';
                }

                $items[] = $line;
            }

            return implode(' | ', $items);
        }

        if ($element instanceof Table) {
            $rows = [];

            foreach ($element->getRows() as $row) {
                $cells = '';

                foreach ($row->getCells() as $cell) {
                    $cells .= '[' . $cell->getPlainText() . ']';
                }

                $rows[] = $cells;
            }

            return implode(' / ', $rows);
        }

        return match (true) {
            $element instanceof PageBreak => '<page break>',
            $element instanceof Image => '<image ' . $element->getSrc() . '>',
            default => '<' . $element->getType() . '>',
        };
    }
}
