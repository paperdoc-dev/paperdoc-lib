<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\{ParagraphStyle, TextStyle};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Archive;

/**
 * Parser PPTX natif utilisant ZipArchive + XML.
 *
 * Les fichiers .pptx sont des archives ZIP contenant du XML
 * au format Office Open XML (PresentationML).
 * Chaque slide est stockée dans ppt/slides/slide{n}.xml.
 */
class PptxParser extends AbstractParser implements ParserInterface
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/presentationml/2006/main';
    private const NS_DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** Namespace of the heading level PptxRenderer records in a paragraph. */
    private const NS_PAPERDOC = 'https://paperdoc.dev/ns/pptx';

    public function supports(string $extension): bool
    {
        return in_array(strtolower($extension), ['pptx'], true);
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $zip = $this->openArchive($filename, 'PPTX');

        try {
            return $this->parsePackage($zip, $filename);
        } finally {
            $zip->close();
        }
    }

    private function parsePackage(\ZipArchive $zip, string $filename): DocumentInterface
    {
        $document = new Document('pptx');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        $this->extractMetadata($zip, $document);

        $slideOrder = $this->getSlideOrder($zip);

        foreach ($slideOrder as $index => $slidePath) {
            $section = $this->parseSlide($zip, $slidePath, $index + 1);

            if ($section !== null) {
                $document->addSection($section);
            }
        }

        return $document;
    }

    /**
     * The presentation part or a slide; null when the package has no such
     * part.
     *
     * One that is there but empty, not well-formed or carrying a DOCTYPE
     * is not skipped like a missing one: the presentation would come back
     * without its slides and look intact.
     *
     * @throws ParserException
     */
    private function loadPart(\ZipArchive $zip, string $name): ?\DOMDocument
    {
        $dom = Archive::xml($zip, $name);

        if ($dom === null && Archive::has($zip, $name)) {
            throw new ParserException("Partie {$name} illisible dans le fichier PPTX");
        }

        return $dom;
    }

    /* =============================================================
     | Slide Order (ppt/presentation.xml)
     |============================================================= */

    /**
     * @return string[] ordered slide paths
     *
     * @throws ParserException
     */
    private function getSlideOrder(\ZipArchive $zip): array
    {
        $dom = $this->loadPart($zip, 'ppt/presentation.xml');

        if ($dom === null) {
            $slides = $this->discoverSlides($zip);

            // Another kind of archive under a .pptx name: an empty document
            // would pass for the content of the file.
            if ($slides === []) {
                throw new ParserException('Fichier ppt/presentation.xml introuvable dans le PPTX');
            }

            return $slides;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('p', self::NS_MAIN);
        $xpath->registerNamespace('r', self::NS_REL);

        $rels = $this->loadRelationships($zip, 'ppt/_rels/presentation.xml.rels');

        $slides = [];
        $found = false;

        foreach ($this->queryElements($xpath, '//p:sldIdLst/p:sldId') as $node) {
            $rId = $node->getAttributeNS(self::NS_REL, 'id');

            if (isset($rels[$rId])) {
                $path = $this->resolveRelPath('ppt', $rels[$rId]);
                $slides[] = $path;
                $found = $found || Archive::has($zip, $path);
            }
        }

        // Relationships that lead nowhere are not proof that the package
        // has no slides.
        return $found ? $slides : $this->discoverSlides($zip);
    }

    /**
     * @return string[]
     */
    private function discoverSlides(\ZipArchive $zip): array
    {
        $slides = [];

        for ($i = 1; $i <= 200; $i++) {
            $path = "ppt/slides/slide{$i}.xml";

            if (Archive::has($zip, $path)) {
                $slides[] = $path;
            } else {
                break;
            }
        }

        return $slides;
    }

    /* =============================================================
     | Slide Parsing
     |============================================================= */

    private function parseSlide(\ZipArchive $zip, string $slidePath, int $slideNumber): ?Section
    {
        $dom = $this->loadPart($zip, $slidePath);

        if ($dom === null) {
            return null;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('p', self::NS_MAIN);
        $xpath->registerNamespace('a', self::NS_DRAWING);
        $xpath->registerNamespace('r', self::NS_REL);
        $xpath->registerNamespace('mc', self::NS_MC);
        $xpath->registerNamespace('pd', self::NS_PAPERDOC);

        $this->resolveAlternateContent($xpath);

        $section = new Section("slide-{$slideNumber}");

        $this->extractShapeText($xpath, $section);
        $this->extractSlideTable($xpath, $section);
        $this->extractSlideImages($zip, $slidePath, $xpath, $section);

        $elements = $section->getElements();
        if (empty($elements)) {
            return null;
        }

        return $section;
    }

    /**
     * Replaces every `mc:AlternateContent` by the content of one of its
     * branches: they are the same object written for different versions of
     * PowerPoint, and reading them all would return it several times.
     *
     * The first `mc:Choice` holding something this parser reads wins,
     * otherwise `mc:Fallback`: the preview picture of an embedded object,
     * for one, is only there.
     */
    private function resolveAlternateContent(\DOMXPath $xpath): void
    {
        // Innermost first, so that a branch is already resolved when the
        // element around it is.
        foreach (array_reverse($this->queryElements($xpath, '//mc:AlternateContent')) as $alternate) {
            $kept = null;

            foreach ($this->queryElements($xpath, 'mc:Choice', $alternate) as $choice) {
                if ($this->queryElement($xpath, './/a:t[normalize-space()] | .//a:tbl | .//a:blip[@r:embed]', $choice) !== null) {
                    $kept = $choice;
                    break;
                }
            }

            $kept ??= $this->queryElement($xpath, 'mc:Fallback', $alternate);

            while ($kept?->firstChild !== null) {
                $alternate->parentNode?->insertBefore($kept->firstChild, $alternate);
            }

            $alternate->parentNode?->removeChild($alternate);
        }
    }

    /* =============================================================
     | Text Extraction (shapes, text bodies)
     |============================================================= */

    private function extractShapeText(\DOMXPath $xpath, Section $section): void
    {
        foreach ($this->queryElements($xpath, '//p:sp') as $sp) {
            $txBody = $this->queryElement($xpath, './/p:txBody', $sp);

            if ($txBody === null) {
                continue;
            }

            $placeholder = $this->queryElement($xpath, 'p:nvSpPr/p:nvPr/p:ph', $sp);

            $headingLevel = match ($placeholder?->getAttribute('type')) {
                'title', 'ctrTitle' => 1,
                'subTitle'          => 2,
                default             => null,
            };

            foreach ($this->queryElements($xpath, 'a:p', $txBody) as $pNode) {
                $this->parseParagraph($pNode, $section, $xpath, $headingLevel);
            }
        }
    }

    /**
     * @param int|null $defaultHeadingLevel level given by the shape, for a paragraph that states none
     */
    private function parseParagraph(
        \DOMElement $pNode,
        Section $section,
        \DOMXPath $xpath,
        ?int $defaultHeadingLevel = null,
    ): void {
        $paragraph = new Paragraph();
        $hasContent = false;

        foreach ($this->inlineNodes($pNode) as $node) {
            if ($node->localName === 'br') {
                $paragraph->addRun(new TextRun("\n"));

                continue;
            }

            $text = $this->queryElement($xpath, 'a:t', $node)->textContent ?? '';

            if ($text === '') {
                continue;
            }

            $paragraph->addRun(new TextRun($text, $this->extractRunStyle($node, $xpath)));
            $hasContent = true;
        }

        if ($hasContent) {
            $pPr = $this->queryElement($xpath, 'a:pPr', $pNode);
            $headingLevel = $this->detectHeadingLevel($pPr, $xpath) ?? $defaultHeadingLevel;

            if ($headingLevel !== null) {
                $paraStyle = ParagraphStyle::make()->setHeadingLevel($headingLevel);
                $paragraph->setStyle($paraStyle);
            }

            $section->addElement($paragraph);
        }
    }

    /**
     * Runs, fields and line breaks of a paragraph, in document order.
     *
     * @return list<\DOMElement>
     */
    private function inlineNodes(\DOMElement $pNode): array
    {
        $nodes = [];

        foreach ($pNode->childNodes as $child) {
            if ($child instanceof \DOMElement
                && $child->namespaceURI === self::NS_DRAWING
                && in_array($child->localName, ['r', 'fld', 'br'], true)) {
                $nodes[] = $child;
            }
        }

        return $nodes;
    }

    private function detectHeadingLevel(?\DOMElement $pPr, \DOMXPath $xpath): ?int
    {
        if ($pPr === null) {
            return null;
        }

        $heading = $this->queryElement($xpath, 'a:extLst/a:ext/pd:heading', $pPr);

        if ($heading !== null) {
            $level = (int) $heading->getAttribute('level');

            return $level >= 1 && $level <= 6 ? $level : null;
        }

        $lvl = $pPr->getAttribute('lvl');

        if ($lvl !== '' && (int) $lvl === 0) {
            $defRPr = $this->queryElement($xpath, 'a:defRPr', $pPr);

            if ($defRPr !== null) {
                $sz = $defRPr->getAttribute('sz');

                if ($sz !== '' && (int) $sz >= 2400) {
                    return 1;
                }
                if ($sz !== '' && (int) $sz >= 2000) {
                    return 2;
                }
            }
        }

        return null;
    }

    private function extractRunStyle(\DOMElement $run, \DOMXPath $xpath): ?TextStyle
    {
        $rPr = $this->queryElement($xpath, 'a:rPr', $run);

        if ($rPr === null) {
            return null;
        }

        $style = TextStyle::make();
        $hasProps = false;

        if ($rPr->getAttribute('b') === '1') {
            $style->setBold();
            $hasProps = true;
        }

        if ($rPr->getAttribute('i') === '1') {
            $style->setItalic();
            $hasProps = true;
        }

        if ($rPr->getAttribute('u') !== '' && $rPr->getAttribute('u') !== 'none') {
            $style->setUnderline();
            $hasProps = true;
        }

        $sz = $rPr->getAttribute('sz');
        if ($sz !== '') {
            $style->setFontSize((float) $sz / 100.0);
            $hasProps = true;
        }

        $solidFill = $this->queryElement($xpath, 'a:solidFill/a:srgbClr', $rPr);
        if ($solidFill !== null) {
            $color = $solidFill->getAttribute('val');
            if ($color !== '') {
                $style->setColor('#' . $color);
                $hasProps = true;
            }
        }

        $latin = $this->queryElement($xpath, 'a:latin', $rPr);
        if ($latin !== null) {
            $typeface = $latin->getAttribute('typeface');
            if ($typeface !== '') {
                $style->setFontFamily($typeface);
                $hasProps = true;
            }
        }

        return $hasProps ? $style : null;
    }

    /* =============================================================
     | Table Extraction
     |============================================================= */

    private function extractSlideTable(\DOMXPath $xpath, Section $section): void
    {
        foreach ($this->queryElements($xpath, '//a:tbl') as $tblNode) {
            $table = new Table();
            $isFirstRow = true;

            foreach ($this->queryElements($xpath, 'a:tr', $tblNode) as $tr) {
                $row = new TableRow();

                if ($isFirstRow) {
                    $row->setHeader();
                    $isFirstRow = false;
                }

                foreach ($this->queryElements($xpath, 'a:tc', $tr) as $tc) {
                    // Already covered by the colspan of the cell it continues.
                    if (in_array($tc->getAttribute('hMerge'), ['1', 'true'], true)) {
                        continue;
                    }

                    $cell = new TableCell();
                    $text = $this->extractTextFromBody($tc, $xpath);
                    $cell->addElement((new Paragraph())->addRun(new TextRun($text)));

                    $gridSpan = $tc->getAttribute('gridSpan');
                    if ($gridSpan !== '' && (int) $gridSpan > 1) {
                        $cell->setColspan((int) $gridSpan);
                    }

                    // A vertical merge is not turned into a rowspan: the
                    // cells it continues into (vMerge) stay in their rows,
                    // which keeps the columns aligned for the renderers,
                    // most of which do not read rowspans.

                    $row->addCell($cell);
                }

                $table->addRow($row);
            }

            if (count($table->getRows()) > 0) {
                $section->addElement($table);
            }
        }
    }

    private function extractTextFromBody(\DOMElement $node, \DOMXPath $xpath): string
    {
        $paragraphs = [];

        foreach ($this->queryElements($xpath, './/a:p', $node) as $pNode) {
            $text = '';

            foreach ($this->inlineNodes($pNode) as $inline) {
                $text .= $inline->localName === 'br'
                    ? "\n"
                    : $this->queryElement($xpath, 'a:t', $inline)->textContent ?? '';
            }

            if (trim($text) !== '') {
                $paragraphs[] = $text;
            }
        }

        return implode("\n", $paragraphs);
    }

    /* =============================================================
     | Image Extraction
     |============================================================= */

    private function extractSlideImages(
        \ZipArchive $zip,
        string $slidePath,
        \DOMXPath $xpath,
        Section $section,
    ): void {
        $slideDir = dirname($slidePath);
        $slideFile = basename($slidePath);
        $relsPath = $slideDir . '/_rels/' . $slideFile . '.rels';
        $rels = $this->loadRelationships($zip, $relsPath);

        foreach ($this->queryElements($xpath, '//a:blip') as $blip) {
            $rEmbed = $blip->getAttributeNS(self::NS_REL, 'embed');

            if ($rEmbed === '' || ! isset($rels[$rEmbed])) {
                continue;
            }

            $target = $rels[$rEmbed];
            $imagePath = $this->resolveRelPath($slideDir, $target);

            $data = Archive::read($zip, $imagePath);

            if ($data === null) {
                continue;
            }

            $mimeType = $this->guessMimeType($imagePath);
            $image = Image::fromData($data, $mimeType);
            $image->setSrc($target);

            $section->addElement($image);
        }
    }

    /* =============================================================
     | Metadata
     |============================================================= */

    private function extractMetadata(\ZipArchive $zip, Document $document): void
    {
        $dom = Archive::xml($zip, 'docProps/core.xml');

        if ($dom === null) {
            return;
        }

        $titleNode = $dom->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'title')->item(0);

        if ($titleNode && trim($titleNode->textContent) !== '') {
            $document->setTitle(trim($titleNode->textContent));
        }

        $creatorNode = $dom->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'creator')->item(0);

        if ($creatorNode) {
            $document->setMetadata('author', trim($creatorNode->textContent));
        }
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * @return array<string, string> rId → target
     */
    private function loadRelationships(\ZipArchive $zip, string $relsPath): array
    {
        $rels = [];
        $dom = Archive::xml($zip, $relsPath);

        if ($dom === null) {
            return $rels;
        }

        foreach ($dom->getElementsByTagName('Relationship') as $rel) {
            /** @var \DOMElement $rel */
            $id = $rel->getAttribute('Id');
            $target = $rel->getAttribute('Target');

            if ($id && $target) {
                $rels[$id] = $target;
            }
        }

        return $rels;
    }

    private function resolveRelPath(string $baseDir, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }

        $parts = explode('/', $baseDir . '/' . $target);
        $resolved = [];

        foreach ($parts as $part) {
            if ($part === '..') {
                array_pop($resolved);
            } elseif ($part !== '.' && $part !== '') {
                $resolved[] = $part;
            }
        }

        return implode('/', $resolved);
    }

    private function guessMimeType(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'gif'         => 'image/gif',
            'bmp'         => 'image/bmp',
            'webp'        => 'image/webp',
            'svg'         => 'image/svg+xml',
            'emf'         => 'image/x-emf',
            'wmf'         => 'image/x-wmf',
            'tiff', 'tif' => 'image/tiff',
            default       => 'application/octet-stream',
        };
    }

    /**
     * @return list<\DOMElement>
     */
    private function queryElements(\DOMXPath $xpath, string $expression, ?\DOMNode $contextNode = null): array
    {
        $list = $xpath->query($expression, $contextNode);
        if ($list === false) {
            return [];
        }

        $elements = [];
        foreach ($list as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    private function queryElement(\DOMXPath $xpath, string $expression, ?\DOMNode $contextNode = null): ?\DOMElement
    {
        $elements = $this->queryElements($xpath, $expression, $contextNode);

        return $elements[0] ?? null;
    }
}
