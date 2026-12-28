<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Image, Paragraph, Section, Table};
use Paperdoc\Parsers\PptxParser;

/**
 * Hand-written .pptx packages: a test writes the exact markup it is
 * about, which is often markup the library's own renderer never produces.
 */
trait BuildsPptxPackages
{
    private const PPTX_NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const PPTX_NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';
    private const PPTX_NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PPTX_NS_MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /**
     * Writes a presentation.
     *
     * @param list<string>          $slides       shapes of each slide (content of its `p:spTree`)
     * @param array<string, string> $parts        parts to add, or to write instead of the generated ones
     * @param string                $targetPrefix what precedes `slide1.xml` in the slide relationships
     */
    private function writePptx(string $path, array $slides, array $parts = [], string $targetPrefix = 'slides/'): void
    {
        $ids = '';
        $rels = '';
        $generated = [];

        foreach ($slides as $i => $shapes) {
            $n = $i + 1;
            $ids .= '<p:sldId id="' . (255 + $n) . '" r:id="rId' . $n . '"/>';
            $rels .= $this->pptxRelationship("rId{$n}", 'slide', "{$targetPrefix}slide{$n}.xml");
            $generated["ppt/slides/slide{$n}.xml"] = $this->pptxSlide($shapes);
        }

        $generated['ppt/presentation.xml'] = '<?xml version="1.0"?><p:presentation xmlns:p="' . self::PPTX_NS_P
            . '" xmlns:r="' . self::PPTX_NS_R . '"><p:sldIdLst>' . $ids . '</p:sldIdLst></p:presentation>';
        $generated['ppt/_rels/presentation.xml.rels'] = $this->pptxRelationships($rels);

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($parts + $generated as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    private function pptxSlide(string $shapes): string
    {
        return '<?xml version="1.0"?><p:sld xmlns:a="' . self::PPTX_NS_A . '" xmlns:p="' . self::PPTX_NS_P
            . '" xmlns:r="' . self::PPTX_NS_R . '" xmlns:mc="' . self::PPTX_NS_MC . '"><p:cSld><p:spTree>'
            . $shapes . '</p:spTree></p:cSld></p:sld>';
    }

    private function pptxRelationships(string $relationships): string
    {
        return '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $relationships . '</Relationships>';
    }

    private function pptxRelationship(string $id, string $type, string $target): string
    {
        return "<Relationship Id=\"{$id}\" Type=\"" . self::PPTX_NS_R . "/{$type}\" Target=\"{$target}\"/>";
    }

    /**
     * A shape holding the given `a:p` elements.
     *
     * @param string $placeholder type of the placeholder the shape fills, '' when it is a plain text box
     */
    private function pptxShape(string $paragraphs, string $placeholder = ''): string
    {
        $nvPr = $placeholder === '' ? '<p:nvPr/>' : "<p:nvPr><p:ph type=\"{$placeholder}\"/></p:nvPr>";

        return '<p:sp><p:nvSpPr><p:cNvPr id="2" name="Shape"/><p:cNvSpPr/>' . $nvPr . '</p:nvSpPr><p:spPr/>'
            . '<p:txBody><a:bodyPr/><a:lstStyle/>' . $paragraphs . '</p:txBody></p:sp>';
    }

    private function pptxParagraph(string $text): string
    {
        return '<a:p>' . $this->pptxRun($text) . '</a:p>';
    }

    private function pptxRun(string $text): string
    {
        return "<a:r><a:rPr lang=\"en-US\"/><a:t>{$text}</a:t></a:r>";
    }

    /**
     * @param string $rows the `a:tr` elements
     */
    private function pptxTable(string $rows): string
    {
        return '<p:graphicFrame><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table">'
            . '<a:tbl><a:tblPr/><a:tblGrid/>' . $rows . '</a:tbl></a:graphicData></a:graphic></p:graphicFrame>';
    }

    private function parsePptx(string $path): DocumentInterface
    {
        try {
            return (new PptxParser())->parse($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * What each section holds, in order: the text of a paragraph, the
     * cells of a table as a list of rows, `<image>` for a picture.
     *
     * @return array<string, list<string|list<list<string>>>> section name => content
     */
    private function sectionContents(DocumentInterface $document): array
    {
        $contents = [];

        foreach ($document->getSections() as $section) {
            $contents[$section->getName()] = $this->sectionContent($section);
        }

        return $contents;
    }

    /**
     * @return list<string|list<list<string>>>
     */
    private function sectionContent(Section $section): array
    {
        $content = [];

        foreach ($section->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $content[] = $element->getPlainText();
            } elseif ($element instanceof Table) {
                $rows = [];

                foreach ($element->getRows() as $row) {
                    $cells = [];

                    foreach ($row->getCells() as $cell) {
                        $cells[] = $cell->getPlainText();
                    }

                    $rows[] = $cells;
                }

                $content[] = $rows;
            } elseif ($element instanceof Image) {
                $content[] = '<image>';
            }
        }

        return $content;
    }

    private function pptxPath(): string
    {
        return sys_get_temp_dir() . '/paperdoc_pptx_' . uniqid('', true) . '.pptx';
    }
}
