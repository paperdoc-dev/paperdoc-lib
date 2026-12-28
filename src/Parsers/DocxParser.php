<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentElementInterface, DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image, ListBlock, ListItem, PageBreak, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{ParagraphStyle, TableStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\{Archive, Cast, Color, Memory};

/**
 * Parser DOCX natif utilisant ZipArchive + DOMDocument.
 *
 * Les fichiers .docx sont des archives ZIP contenant du XML
 * au format Office Open XML (OOXML). Le contenu principal se
 * trouve dans word/document.xml.
 *
 * @phpstan-type ParagraphPart array{startsPage: bool, shapes: list<Image|PageBreak>, runs: list<TextRun>, textBoxes: list<DocumentElementInterface>}
 */
class DocxParser extends AbstractParser implements ParserInterface
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS_REL  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const NS_WP   = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
    private const NS_R    = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_MC   = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** Namespace of the same elements in a file saved as "Strict Open XML". */
    private const NS_MAIN_STRICT = 'http://purl.oclc.org/ooxml/wordprocessingml/main';

    /** Main part of a package whose `_rels/.rels` does not name one. */
    private const MAIN_PART = 'word/document.xml';

    private const HEADING_STYLES = [
        'heading1' => 1, 'heading2' => 2, 'heading3' => 3, 'heading4' => 4,
        'heading5' => 5, 'heading6' => 6,
        'heading7' => 6, 'heading8' => 6, 'heading9' => 6,
        'titre'    => 1, 'titre1' => 1, 'titre2' => 2, 'titre3' => 3, 'titre4' => 4,
        'titre5'   => 5, 'titre6' => 6,
        'title'    => 1,
    ];

    /** Last level a list may have (`w:ilvl`, from 0): WordprocessingML defines nine. */
    private const MAX_LIST_LEVEL = 8;

    /** Styles followed through `w:basedOn` before giving up (a chain may loop). */
    private const MAX_STYLE_DEPTH = 16;

    /**
     * Stands for a page break in text collected as a plain string. A form
     * feed cannot occur in the text of an XML 1.0 part.
     */
    private const PAGE_BREAK_MARK = "\f";

    /**
     * Elements that only wrap runs: tracked insertions and moves, smart
     * tags, custom XML, simple fields, bidirectional overrides. Tracked
     * deletions (w:del, w:moveFrom) are left out on purpose.
     */
    private const RUN_WRAPPERS = ['ins', 'moveTo', 'smartTag', 'customXml', 'fldSimple', 'dir', 'bdo'];

    /**
     * What a paragraph holds between two explicit page breaks: whether it
     * starts with a rendering hint (w:lastRenderedPageBreak), the pictures
     * and the other hints, which go before the text, the text itself and
     * the content of the text boxes anchored there, which goes after it.
     */
    private const EMPTY_PART = ['startsPage' => false, 'shapes' => [], 'runs' => [], 'textBoxes' => []];

    /** Elements read between two looks at the memory left. */
    private const MEMORY_CHECK_INTERVAL = 1024;

    private string $mainPart = self::MAIN_PART;

    /** @var array<string, string> rId → target path */
    private array $relationships = [];

    /** @var array<string, true> rId of the relationships whose target is outside the package */
    private array $externalRelationships = [];

    /** @var array<string, string> last segment of a relationship type → name of the first part of that type */
    private array $partsByType = [];

    /** @var array<string, string> styleId → baseOn/name mapping for heading detection */
    private array $styleMap = [];

    /** @var array<string, array{name: string, basedOn: string, outlineLvl: int|null}> styleId → what decides whether the style is a heading */
    private array $styles = [];

    /** @var array<int, array{style: string, start: int}> */
    private array $numbering = [];

    /** @var array<int, string> */
    private array $abstractNumFormats = [];

    /**
     * Lists open at the current position, outermost first. `ilvl` is the
     * level the items of the list have in the file, which is not its depth
     * here: a list may start at level 1 or jump from level 0 to level 2.
     *
     * @var list<array{list: ListBlock, numId: int, ilvl: int, last_item: ListItem}>
     */
    private array $listStack = [];

    /** @var ParagraphPart what has been read of the current paragraph since its last explicit page break */
    private array $part = self::EMPTY_PART;

    /** @var list<ParagraphPart> what precedes each explicit page break met in the current paragraph */
    private array $closedParts = [];

    /**
     * Whether an mc:Choice already looked at carries text. The element is
     * kept with the answer: its object id is only its own while it exists.
     *
     * @var array<int, array{\DOMElement, bool}>
     */
    private array $choicesRead = [];

    private int $elementsRead = 0;

    /** Bytes in use before the document was read. */
    private int $memoryAtStart = 0;

    public function supports(string $extension): bool
    {
        return in_array(strtolower($extension), ['docx'], true);
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $zip = $this->openArchive($filename, 'DOCX');

        try {
            return $this->parsePackage($zip, $filename);
        } finally {
            $zip->close();
            $this->resetState();
        }
    }

    private function parsePackage(\ZipArchive $zip, string $filename): DocumentInterface
    {
        $this->memoryAtStart = memory_get_usage();
        $document = new Document('docx');

        $this->mainPart = $this->locateMainPart($zip);
        $this->loadRelationships($zip);
        $this->loadStyles($zip);
        $this->loadNumbering($zip);
        $this->extractMetadata($zip, $document);

        if (! Archive::has($zip, $this->mainPart)) {
            throw new ParserException('Fichier word/document.xml introuvable dans le DOCX');
        }

        $dom = Archive::xml($zip, $this->mainPart);

        // An optional part that cannot be read is done without; without
        // the main part there is no document, and returning an empty one
        // would pass a damaged file off as a blank page.
        if ($dom === null) {
            throw new ParserException(
                "Partie {$this->mainPart} illisible dans le fichier DOCX (vide, XML mal formé ou DOCTYPE déclaré) : {$filename}"
            );
        }

        // The prefix of the vocabulary is up to the file, "w" is only the
        // usual one.
        $root = $dom->documentElement;
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', $root?->namespaceURI === self::NS_MAIN_STRICT ? self::NS_MAIN_STRICT : self::NS_MAIN);

        $body = $this->queryElement($xpath, '//w:body');

        if ($body === null) {
            // The body is optional in a w:document; anything else is not
            // a document this parser can read.
            if ($root === null || $root->localName !== 'document' || ! $this->isWordElement($root)) {
                throw new ParserException("Partie {$this->mainPart} : ce n'est pas un document Word : {$filename}");
            }

            return $document;
        }

        $section = new Section('main');
        $this->parseBody($body, $section, $xpath, $zip);
        $document->addSection($section);

        return $document;
    }

    private function resetState(): void
    {
        $this->mainPart = self::MAIN_PART;
        $this->relationships = [];
        $this->externalRelationships = [];
        $this->partsByType = [];
        $this->styleMap = [];
        $this->styles = [];
        $this->numbering = [];
        $this->abstractNumFormats = [];
        $this->listStack = [];
        $this->part = self::EMPTY_PART;
        $this->closedParts = [];
        $this->choicesRead = [];
        $this->elementsRead = 0;
    }

    /* =============================================================
     | Package (OPC)
     |============================================================= */

    /**
     * The main part is the target of the package's officeDocument
     * relationship; `word/document.xml` is only where it usually is.
     */
    private function locateMainPart(\ZipArchive $zip): string
    {
        $dom = Archive::xml($zip, '_rels/.rels');

        if ($dom === null) {
            return self::MAIN_PART;
        }

        foreach ($this->relationshipElements($dom) as $rel) {
            if (! str_ends_with($rel->getAttribute('Type'), '/officeDocument')
                || $rel->getAttribute('TargetMode') === 'External') {
                continue;
            }

            $part = $this->resolveTarget('', $rel->getAttribute('Target'));

            if ($part !== '' && Archive::has($zip, $part)) {
                return $part;
            }
        }

        return self::MAIN_PART;
    }

    /**
     * Name of the part a relationship target designates: a target that
     * starts with "/" is read from the root of the package, any other from
     * the directory of the part the relationship belongs to.
     */
    private function resolveTarget(string $baseDir, string $target): string
    {
        $path = str_starts_with($target, '/') ? $target : $baseDir . '/' . $target;
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Name of the part the main part refers to by a relationship of the
     * given type, or of the part of that name next to the main part.
     */
    private function partOfType(string $type, string $defaultName): string
    {
        return $this->partsByType[$type] ?? $this->resolveTarget(dirname($this->mainPart), $defaultName);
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

        $titleNode = $dom->getElementsByTagNameNS(
            'http://purl.org/dc/elements/1.1/',
            'title'
        )->item(0);

        if ($titleNode && trim($titleNode->textContent) !== '') {
            $document->setTitle(trim($titleNode->textContent));
        }

        $creatorNode = $dom->getElementsByTagNameNS(
            'http://purl.org/dc/elements/1.1/',
            'creator'
        )->item(0);

        if ($creatorNode) {
            $document->setMetadata('author', trim($creatorNode->textContent));
        }
    }

    /* =============================================================
     | Relationships (word/_rels/document.xml.rels)
     |============================================================= */

    private function loadRelationships(\ZipArchive $zip): void
    {
        $this->relationships = [];
        $this->externalRelationships = [];
        $this->partsByType = [];

        $baseDir = dirname($this->mainPart);
        $dom = Archive::xml($zip, $this->resolveTarget($baseDir, '_rels/' . basename($this->mainPart) . '.rels'));

        if ($dom === null) {
            return;
        }

        foreach ($this->relationshipElements($dom) as $rel) {
            $id = $rel->getAttribute('Id');
            $target = $rel->getAttribute('Target');

            if (! $id || ! $target) {
                continue;
            }

            $this->ensureMemory();
            $this->relationships[$id] = $target;

            if ($rel->getAttribute('TargetMode') === 'External') {
                $this->externalRelationships[$id] = true;

                continue;
            }

            $type = $rel->getAttribute('Type');
            $slash = strrpos($type, '/');
            $part = $this->resolveTarget($baseDir, $target);

            // A target may name no part, or name it with other capitals:
            // the part is then the one that has the usual name, if any.
            if (Archive::has($zip, $part)) {
                $this->partsByType[$slash === false ? $type : substr($type, $slash + 1)] ??= $part;
            }
        }
    }

    /**
     * @return \Generator<int, \DOMElement>
     */
    private function relationshipElements(\DOMDocument $dom): \Generator
    {
        foreach ($this->childElements($dom->documentElement ?? $dom) as $child) {
            if ($child->localName === 'Relationship') {
                yield $child;
            }
        }
    }

    /* =============================================================
     | Styles (word/styles.xml)
     |============================================================= */

    private function loadStyles(\ZipArchive $zip): void
    {
        $this->styleMap = [];
        $this->styles = [];
        $dom = Archive::xml($zip, $this->partOfType('styles', 'styles.xml'));

        if ($dom === null) {
            return;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS_MAIN);

        foreach ($this->childElements($dom->documentElement ?? $dom) as $style) {
            if ($style->localName !== 'style' || $style->getAttributeNS(self::NS_MAIN, 'type') !== 'paragraph') {
                continue;
            }

            $styleId = $style->getAttributeNS(self::NS_MAIN, 'styleId');

            if (! $styleId) {
                continue;
            }

            $nameNode = $this->queryElement($xpath, 'w:name', $style);
            $name = $nameNode !== null ? $nameNode->getAttributeNS(self::NS_MAIN, 'val') : '';

            $basedOnNode = $this->queryElement($xpath, 'w:basedOn', $style);
            $basedOn = $basedOnNode !== null ? $basedOnNode->getAttributeNS(self::NS_MAIN, 'val') : '';

            $this->ensureMemory();
            $this->styleMap[strtolower($styleId)] = strtolower($name ?: $basedOn);

            $outlineNode = $this->queryElement($xpath, 'w:pPr/w:outlineLvl', $style);
            $outlineLvl = $outlineNode !== null ? $outlineNode->getAttributeNS(self::NS_MAIN, 'val') : '';

            $this->styles[strtolower($styleId)] = [
                // Word names its built-in headings "heading 1", other
                // producers "Heading 1" or "Heading1".
                'name' => preg_replace('/\s+/', '', strtolower($name)) ?? '',
                'basedOn' => strtolower($basedOn),
                'outlineLvl' => is_numeric($outlineLvl) ? Cast::asInt($outlineLvl) : null,
            ];
        }
    }

    private function loadNumbering(\ZipArchive $zip): void
    {
        $this->numbering = [];
        $this->abstractNumFormats = [];

        $dom = Archive::xml($zip, $this->partOfType('numbering', 'numbering.xml'));

        if ($dom === null) {
            return;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS_MAIN);

        $root = $dom->documentElement ?? $dom;

        foreach ($this->childElements($root) as $abstract) {
            if ($abstract->localName !== 'abstractNum') {
                continue;
            }

            $abstractId = Cast::asInt($this->getAttributeValue($abstract, 'abstractNumId'));
            $fmtNode = $this->queryElement($xpath, 'w:lvl[@w:ilvl="0"]/w:numFmt', $abstract);
            $fmtVal = $fmtNode !== null ? $this->getAttributeValue($fmtNode, 'val') : '';

            $this->ensureMemory();
            $this->abstractNumFormats[$abstractId] = $this->numFmtToStyle($fmtVal);
        }

        foreach ($this->childElements($root) as $num) {
            if ($num->localName !== 'num') {
                continue;
            }

            $numId = Cast::asInt($this->getAttributeValue($num, 'numId'));
            $abstractNode = $this->queryElement($xpath, 'w:abstractNumId', $num);
            if ($abstractNode === null) {
                continue;
            }

            $abstractId = Cast::asInt($this->getAttributeValue($abstractNode, 'val'));
            $style = $this->abstractNumFormats[$abstractId] ?? ListBlock::STYLE_BULLET;

            $startNode = $this->queryElement($xpath, 'w:lvlOverride/w:startOverride', $num);
            $start = $startNode !== null
                ? max(1, Cast::asInt($this->getAttributeValue($startNode, 'val')))
                : 1;

            $this->ensureMemory();
            $this->numbering[$numId] = [
                'style' => $style,
                'start' => $start,
            ];
        }
    }

    /* =============================================================
     | Body Parsing
     |============================================================= */

    private function parseBody(\DOMNode $body, Section $section, \DOMXPath $xpath, \ZipArchive $zip): void
    {
        foreach ($this->childElements($body) as $node) {
            $localName = $node->localName;

            if ($localName === 'p') {
                // A numbered heading ("1. Scope") carries both a heading
                // style and w:numPr: it is a heading, not a list item. A
                // style that merely has "title" in its name does not
                // outrank the numbering.
                $numInfo = $this->headingLevelOfStyle($this->paragraphStyleId($node, $xpath)) === null
                    ? $this->extractNumberingInfo($node, $xpath)
                    : null;

                if ($numInfo !== null) {
                    $this->handleListParagraph($node, $section, $xpath, $zip, $numInfo);
                    continue;
                }

                $this->resetListState();
                $this->parseParagraph($node, $section, $xpath, $zip);
            } elseif ($localName === 'tbl') {
                $this->resetListState();
                $this->parseTable($node, $section, $xpath, $zip);
            } elseif ($localName === 'sdt') {
                // A content control (table of contents, cover page, form
                // field…) only wraps the blocks it holds.
                $content = $this->queryElement($xpath, 'w:sdtContent', $node);

                if ($content !== null) {
                    $this->parseBody($content, $section, $xpath, $zip);
                }
            } elseif (in_array($localName, ['customXml', 'ins', 'moveTo'], true)) {
                $this->parseBody($node, $section, $xpath, $zip);
            } elseif ($this->isAlternateContent($node)) {
                $branch = $this->alternateContentBranch($node);

                if ($branch !== null) {
                    $this->parseBody($branch, $section, $xpath, $zip);
                }
            }

            // Whatever else sits between paragraphs (bookmarks, proofing
            // and comment marks) adds nothing to the section, and so does
            // not interrupt a list either.
        }
    }

    /* =============================================================
     | Paragraphs
     |============================================================= */

    private function parseParagraph(\DOMNode $node, Section $section, \DOMXPath $xpath, \ZipArchive $zip): void
    {
        $headingLevel = $this->detectHeadingLevel($node, $xpath);

        if ($headingLevel !== null) {
            $this->parseHeading($node, $section, $xpath, $zip, $headingLevel);

            return;
        }

        $style = $this->extractParagraphStyle($node, $xpath);

        foreach ($this->readParts($node, $xpath, $zip) as $index => $part) {
            $this->openPart($section, $index, $part['startsPage']);
            $this->addShapes($section, $part['shapes']);

            if ($part['runs'] !== []) {
                $paragraph = new Paragraph($style !== null ? clone $style : null);

                foreach ($part['runs'] as $run) {
                    $paragraph->addRun($run);
                }

                $section->addElement($paragraph);
            }

            foreach ($part['textBoxes'] as $element) {
                $section->addElement($element);
            }
        }
    }

    /**
     * A heading is kept in one piece, where its text starts: a page break
     * carried by its runs goes before it when no text precedes the break,
     * after it otherwise. Rendering hints do not count here.
     */
    private function parseHeading(\DOMNode $node, Section $section, \DOMXPath $xpath, \ZipArchive $zip, int $level): void
    {
        $texts = explode(self::PAGE_BREAK_MARK, $this->collectText($node, self::PAGE_BREAK_MARK));
        $text = trim(implode(' ', $texts));

        // The runs are read again for what the text of a heading cannot
        // hold: its pictures and the text boxes anchored in it.
        $parts = $this->readParts($node, $xpath, $zip);
        $position = 0;

        while ($position < count($parts) - 1 && trim($texts[$position] ?? '') === '') {
            $position++;
        }

        foreach ($parts as $index => $part) {
            $this->openPart($section, $index, false);

            foreach ($part['shapes'] as $shape) {
                if ($shape instanceof Image) {
                    $section->addElement($shape);
                }
            }

            if ($index === $position && $text !== '') {
                $section->addHeading($text, $level);
            }

            foreach ($part['textBoxes'] as $element) {
                $section->addElement($element);
            }
        }
    }

    /**
     * Reads the runs of a paragraph, cut at its explicit page breaks so
     * that text, pictures and text boxes all stay on their side of each.
     *
     * @return non-empty-list<ParagraphPart>
     */
    private function readParts(\DOMNode $node, \DOMXPath $xpath, \ZipArchive $zip): array
    {
        // The paragraphs of a text box are read in the middle of the one it
        // is anchored in.
        $outer = [$this->part, $this->closedParts];
        $this->part = self::EMPTY_PART;
        $this->closedParts = [];

        $this->parseRuns($node, $xpath, $zip);
        $parts = [...$this->closedParts, $this->part];

        [$this->part, $this->closedParts] = $outer;

        return $parts;
    }

    /**
     * Adds the page break that precedes a part of a paragraph: the one the
     * paragraph was cut at, or the one a rendering hint stands for.
     */
    private function openPart(Section $section, int $index, bool $startsPage): void
    {
        $this->ensureMemory();

        if ($index > 0) {
            $section->addPageBreak();
        }

        if ($startsPage) {
            $this->addRenderedPageBreak($section);
        }
    }

    /**
     * Word marks where its pages started the last time it laid the document
     * out. The mark becomes a page break unless one is already there: next
     * to an explicit break it designates the page that very break starts,
     * and a second one would leave a blank page.
     */
    private function addRenderedPageBreak(Section $section): void
    {
        if (! $this->endsWithPageBreak($section)) {
            $section->addPageBreak();
        }
    }

    private function endsWithPageBreak(Section $section): bool
    {
        $elements = $section->getElements();

        return $elements !== [] && $elements[count($elements) - 1] instanceof PageBreak;
    }

    /**
     * @param list<Image|PageBreak> $shapes
     */
    private function addShapes(Section $section, array $shapes): void
    {
        foreach ($shapes as $shape) {
            if ($shape instanceof PageBreak) {
                $this->addRenderedPageBreak($section);
            } else {
                $section->addElement($shape);
            }
        }
    }

    /**
     * @return array{numId: int, ilvl: int, style: string, start: int}|null
     */
    private function extractNumberingInfo(\DOMNode $node, \DOMXPath $xpath): ?array
    {
        $numPr = $this->queryElement($xpath, 'w:pPr/w:numPr', $node);

        if ($numPr === null) {
            return null;
        }

        $numIdNode = $this->queryElement($xpath, 'w:numId', $numPr);
        if ($numIdNode === null) {
            return null;
        }

        $numId = Cast::asInt($this->getAttributeValue($numIdNode, 'val'));
        $ilvlNode = $this->queryElement($xpath, 'w:ilvl', $numPr);
        $ilvl = $ilvlNode !== null ? Cast::asInt($this->getAttributeValue($ilvlNode, 'val')) : 0;

        return [
            'numId' => $numId,
            // Out-of-range levels would nest the lists without limit.
            'ilvl' => min(self::MAX_LIST_LEVEL, max(0, $ilvl)),
            'style' => $this->numbering[$numId]['style'] ?? ListBlock::STYLE_BULLET,
            'start' => $this->numbering[$numId]['start'] ?? 1,
        ];
    }

    /**
     * @param array{numId: int, ilvl: int, style: string, start: int} $numInfo
     */
    private function handleListParagraph(\DOMNode $node, Section $section, \DOMXPath $xpath, \ZipArchive $zip, array $numInfo): void
    {
        // The item is put together first: the list is only opened once the
        // item is known to have text.
        $parts = $this->readParts($node, $xpath, $zip);
        $item = new ListItem();
        $position = null;

        foreach ($parts as $index => $part) {
            if ($part['runs'] === []) {
                continue;
            }

            // An item cannot hold a page break: a line break keeps apart
            // the words on either side of it.
            if ($position !== null) {
                $item->addText("\n");
            }

            $position ??= $index;

            foreach ($part['runs'] as $run) {
                $item->addRun($run);
            }
        }

        // The list is a single element of the section: what comes after the
        // text of the item, pictures included, has to follow the whole list.
        foreach ($parts as $index => $part) {
            $this->openPart($section, $index, $part['startsPage']);

            if ($index === $position) {
                $this->addListItem($section, $numInfo, $item);
            }

            $this->addShapes($section, $part['shapes']);

            foreach ($part['textBoxes'] as $element) {
                $section->addElement($element);
            }
        }
    }

    /**
     * Puts an item in the list its numbering designates. No item is ever
     * dropped for want of a parent: sub-items that follow a plain
     * paragraph, a list that starts indented or a jump over a level are
     * attached to the deepest list that is open, or start a new one.
     *
     * @param array{numId: int, ilvl: int, style: string, start: int} $numInfo
     */
    private function addListItem(Section $section, array $numInfo, ListItem $item): void
    {
        $level = $numInfo['ilvl'];
        $numId = $numInfo['numId'];

        // Close what the item is not part of: deeper lists, and a list of
        // the same level that belongs to another numbering.
        while ($this->listStack !== []) {
            $top = $this->listStack[count($this->listStack) - 1];

            if ($top['ilvl'] < $level || ($top['ilvl'] === $level && $top['numId'] === $numId)) {
                break;
            }

            array_pop($this->listStack);
        }

        $depth = count($this->listStack) - 1;

        if ($depth >= 0 && $this->listStack[$depth]['ilvl'] === $level) {
            $this->listStack[$depth]['list']->addItem($item);
            $this->listStack[$depth]['last_item'] = $item;

            return;
        }

        $list = ListBlock::make($numInfo['style'], $numInfo['start']);
        $list->addItem($item);

        if ($depth >= 0) {
            $this->listStack[$depth]['last_item']->addList($list);
        } else {
            $section->addElement($list);
        }

        $this->listStack[] = [
            'list' => $list,
            'numId' => $numId,
            'ilvl' => $level,
            'last_item' => $item,
        ];
    }

    private function resetListState(): void
    {
        $this->listStack = [];
    }

    /**
     * Lower-cased id of the style of a paragraph, '' when it has none.
     */
    private function paragraphStyleId(\DOMNode $node, \DOMXPath $xpath): string
    {
        $pStyleNode = $this->queryElement($xpath, 'w:pPr/w:pStyle', $node);

        return $pStyleNode === null ? '' : strtolower($pStyleNode->getAttributeNS(self::NS_MAIN, 'val'));
    }

    private function detectHeadingLevel(\DOMNode $node, \DOMXPath $xpath): ?int
    {
        $styleId = $this->paragraphStyleId($node, $xpath);

        if ($styleId === '') {
            return null;
        }

        $level = $this->headingLevelOfStyle($styleId);

        if ($level !== null) {
            return $level;
        }

        if (isset($this->styleMap[$styleId])) {
            $resolvedName = $this->styleMap[$styleId];

            foreach (self::HEADING_STYLES as $key => $level) {
                if (str_contains($resolvedName, $key)) {
                    return $level;
                }
            }
        }

        $outlineLvl = $this->queryElement($xpath, 'w:pPr/w:outlineLvl', $node);
        if ($outlineLvl !== null) {
            return $this->outlineLevelToHeading(Cast::asInt($outlineLvl->getAttributeNS(self::NS_MAIN, 'val'), 9));
        }

        return null;
    }

    /**
     * Heading level a paragraph style stands for, looked up the way Word
     * does: the style itself, then the styles it is based on. A localized
     * Word names the style "berschrift1" or "Ttulo1" but keeps the name
     * "heading 1" and the outline level; a custom style based on a
     * heading inherits its level unless it sets an outline level of its
     * own, as "TOC Heading" does to stay out of the table of contents.
     * "Title" has no outline level, hence nothing to pass on: a paragraph
     * is a title by its own style only.
     */
    private function headingLevelOfStyle(string $styleId): ?int
    {
        for ($depth = 0; $styleId !== '' && $depth < self::MAX_STYLE_DEPTH; $depth++) {
            $level = $this->headingLevelOfName($styleId, $depth > 0);

            if ($level !== null) {
                return $level;
            }

            $style = $this->styles[$styleId] ?? null;

            if ($style === null) {
                return null;
            }

            if ($style['outlineLvl'] !== null) {
                return $this->outlineLevelToHeading($style['outlineLvl']);
            }

            $level = $this->headingLevelOfName($style['name'], $depth > 0);

            if ($level !== null) {
                return $level;
            }

            $styleId = $style['basedOn'];
        }

        return null;
    }

    private function headingLevelOfName(string $name, bool $inherited): ?int
    {
        if ($inherited && in_array($name, ['title', 'titre'], true)) {
            return null;
        }

        return self::HEADING_STYLES[$name] ?? null;
    }

    /**
     * Outline levels 0 to 8 are the nine heading levels of Word; 9 is
     * "body text", not a heading.
     */
    private function outlineLevelToHeading(int $outlineLvl): ?int
    {
        if ($outlineLvl < 0 || $outlineLvl > 8) {
            return null;
        }

        return min($outlineLvl + 1, 6);
    }

    private function extractParagraphStyle(\DOMNode $node, \DOMXPath $xpath): ?ParagraphStyle
    {
        $pPr = $this->queryElement($xpath, 'w:pPr', $node);

        if ($pPr === null) {
            return null;
        }

        $style = ParagraphStyle::make();
        $hasProps = false;

        $jcNode = $this->queryElement($xpath, 'w:jc', $pPr);
        if ($jcNode !== null) {
            $val = $jcNode->getAttributeNS(self::NS_MAIN, 'val');
            $alignment = match ($val) {
                'center' => Alignment::CENTER,
                'right', 'end' => Alignment::RIGHT,
                'both', 'distribute' => Alignment::JUSTIFY,
                default => Alignment::LEFT,
            };
            $style->setAlignment($alignment);
            $hasProps = true;
        }

        $spacingNode = $this->queryElement($xpath, 'w:spacing', $pPr);
        if ($spacingNode !== null) {
            $before = $spacingNode->getAttributeNS(self::NS_MAIN, 'before');
            $after = $spacingNode->getAttributeNS(self::NS_MAIN, 'after');
            $line = $spacingNode->getAttributeNS(self::NS_MAIN, 'line');

            if ($before !== '') {
                $style->setSpaceBefore($this->twipsToPt(Cast::asInt($before)));
                $hasProps = true;
            }
            if ($after !== '') {
                $style->setSpaceAfter($this->twipsToPt(Cast::asInt($after)));
                $hasProps = true;
            }
            if ($line !== '' && Cast::asInt($line) > 0) {
                $style->setLineSpacing(Cast::asInt($line) / 240.0);
                $hasProps = true;
            }
        }

        return $hasProps ? $style : null;
    }

    /* =============================================================
     | Runs (w:r)
     |============================================================= */

    /**
     * Adds what the runs found under a node hold to the current part of the
     * paragraph, {@see readParts()}.
     */
    private function parseRuns(\DOMNode $node, \DOMXPath $xpath, \ZipArchive $zip, ?TextLink $link = null): void
    {
        foreach ($this->childElements($node) as $child) {
            $localName = $child->localName;

            if ($localName === 'r') {
                $this->parseRun($child, $xpath, $zip, $link);
            } elseif ($localName === 'hyperlink') {
                $this->parseRunHyperlink($child, $xpath, $zip);
            } elseif ($localName === 'sdt') {
                $content = $this->queryElement($xpath, 'w:sdtContent', $child);

                if ($content !== null) {
                    $this->parseRuns($content, $xpath, $zip, $link);
                }
            } elseif (in_array($localName, self::RUN_WRAPPERS, true)) {
                $this->parseRuns($child, $xpath, $zip, $link);
            } elseif ($this->isAlternateContent($child)) {
                $branch = $this->alternateContentBranch($child);

                if ($branch !== null) {
                    $this->parseRuns($branch, $xpath, $zip, $link);
                }
            }
        }
    }

    private function parseRun(\DOMElement $run, \DOMXPath $xpath, \ZipArchive $zip, ?TextLink $link = null): void
    {
        $style = $this->extractRunStyle($run, $xpath);
        $text = '';

        // In document order: a run may hold text, a break and text again.
        foreach ($this->childElements($run) as $child) {
            if ($this->isAlternateContent($child)) {
                $branch = $this->alternateContentBranch($child);

                if ($branch !== null) {
                    $text .= $this->collectText($branch);
                    $this->collectTextBoxes($branch, $xpath, $zip);
                }

                continue;
            }

            if (! $this->isWordElement($child)) {
                continue;
            }

            $localName = $child->localName;

            if ($localName === 't') {
                $text .= $child->textContent;
            } elseif ($localName === 'tab') {
                // A tab before any text is a hand-made first-line indent:
                // layout, and one that Markdown would read as a code block.
                if ($text !== '' || $this->part['runs'] !== []) {
                    $text .= "\t";
                }
            } elseif ($localName === 'cr') {
                $text .= "\n";
            } elseif ($localName === 'noBreakHyphen') {
                $text .= "\u{2011}";
            } elseif ($localName === 'br') {
                if (! $this->isPageBreak($child)) {
                    $text .= "\n";

                    continue;
                }

                if ($text !== '') {
                    $this->part['runs'][] = new TextRun($text, $style, $link);
                    $text = '';
                }

                $this->closedParts[] = $this->part;
                $this->part = self::EMPTY_PART;
            } elseif ($localName === 'lastRenderedPageBreak') {
                if ($text === '' && $this->part['runs'] === [] && $this->part['shapes'] === []) {
                    $this->part['startsPage'] = true;
                } else {
                    $this->part['shapes'][] = new PageBreak();
                }
            } elseif ($localName === 'drawing') {
                $image = $this->parseDrawing($child, $zip);

                if ($image !== null) {
                    $this->part['shapes'][] = $image;
                }

                $this->collectTextBoxes($child, $xpath, $zip);
            } elseif ($localName === 'pict') {
                $this->collectTextBoxes($child, $xpath, $zip);
            }
        }

        if ($text !== '') {
            $this->part['runs'][] = new TextRun($text, $style, $link);
        }
    }

    private function isPageBreak(\DOMElement $br): bool
    {
        $type = $br->getAttributeNS(self::NS_MAIN, 'type');

        return $type === 'page' || $type === 'column';
    }

    private function parseRunHyperlink(\DOMElement $run, \DOMXPath $xpath, \ZipArchive $zip): void
    {
        $rId    = $run->getAttributeNS(self::NS_REL, 'id');
        $anchor = $run->getAttributeNS(self::NS_MAIN, 'anchor');
        $tooltip = $run->getAttributeNS(self::NS_MAIN, 'tooltip');

        $url = '';
        if ($rId !== '' && isset($this->relationships[$rId])) {
            $url = $this->relationships[$rId];
        }

        $link = null;
        if ($url !== '' || $anchor !== '') {
            $link = TextLink::make($url, $anchor, $tooltip);
        }

        $this->parseRuns($run, $xpath, $zip, $link);
    }

    private function extractRunStyle(\DOMNode $run, \DOMXPath $xpath): ?TextStyle
    {
        $rPr = $this->queryElement($xpath, 'w:rPr', $run);

        if ($rPr === null) {
            return null;
        }

        $style = TextStyle::make();
        $hasProps = false;

        $bNode = $this->queryElement($xpath, 'w:b', $rPr);
        if ($bNode !== null) {
            $val = $bNode->getAttributeNS(self::NS_MAIN, 'val');
            if ($val !== '0' && $val !== 'false') {
                $style->setBold();
                $hasProps = true;
            }
        }

        $iNode = $this->queryElement($xpath, 'w:i', $rPr);
        if ($iNode !== null) {
            $val = $iNode->getAttributeNS(self::NS_MAIN, 'val');
            if ($val !== '0' && $val !== 'false') {
                $style->setItalic();
                $hasProps = true;
            }
        }

        $uNode = $this->queryElement($xpath, 'w:u', $rPr);
        if ($uNode !== null) {
            $val = $uNode->getAttributeNS(self::NS_MAIN, 'val');
            if ($val !== 'none') {
                $style->setUnderline();
                $hasProps = true;
            }
        }

        $colorNode = $this->queryElement($xpath, 'w:color', $rPr);
        if ($colorNode !== null) {
            // Anything that is not a colour ("auto", a theme name, a
            // value made up to reach a style attribute) is left out.
            $hex = Color::toHex($colorNode->getAttributeNS(self::NS_MAIN, 'val'));
            if ($hex !== null) {
                $style->setColor('#' . $hex);
                $hasProps = true;
            }
        }

        $szNode = $this->queryElement($xpath, 'w:sz', $rPr);
        if ($szNode !== null) {
            $val = $szNode->getAttributeNS(self::NS_MAIN, 'val');
            if ($val !== '') {
                $style->setFontSize(Cast::asFloat($val) / 2.0);
                $hasProps = true;
            }
        }

        $fontNode = $this->queryElement($xpath, 'w:rFonts', $rPr);
        if ($fontNode !== null) {
            $ascii = $fontNode->getAttributeNS(self::NS_MAIN, 'ascii');
            $hAnsi = $fontNode->getAttributeNS(self::NS_MAIN, 'hAnsi');
            $font = $ascii ?: $hAnsi;
            if ($font) {
                $style->setFontFamily($font);
                $hasProps = true;
            }
        }

        return $hasProps ? $style : null;
    }

    /* =============================================================
     | Tables (w:tbl)
     |============================================================= */

    private function parseTable(\DOMNode $tblNode, Section $section, \DOMXPath $xpath, \ZipArchive $zip): void
    {
        $table = new Table();
        $tableStyle = $this->extractTableStyle($tblNode, $xpath);

        if ($tableStyle) {
            $table->setStyle($tableStyle);
        }

        $isFirstRow = true;

        foreach ($this->tableParts($tblNode, 'tr') as $tr) {
            $row = new TableRow();

            if ($this->queryElement($xpath, 'w:trPr/w:tblHeader', $tr) !== null || $isFirstRow) {
                $row->setHeader();
            }

            foreach ($this->tableParts($tr, 'tc') as $tc) {
                $this->ensureMemory();
                $cell = new TableCell();

                $gridSpan = $this->queryElement($xpath, 'w:tcPr/w:gridSpan', $tc);
                if ($gridSpan !== null) {
                    $span = Cast::asInt($gridSpan->getAttributeNS(self::NS_MAIN, 'val'));
                    if ($span > 1) {
                        $cell->setColspan($span);
                    }
                }

                // A vertical merge (w:vMerge) is not turned into a rowspan:
                // the cells it continues into stay in their rows, which
                // keeps the same number of columns in every row for the
                // renderers, most of which do not read rowspans.
                $cellContent = implode(' ', iterator_to_array($this->collectParagraphTexts($tc), false));
                $cell->addElement((new Paragraph())->addRun(new TextRun($cellContent)));
                $row->addCell($cell);
            }

            $table->addRow($row);
            $isFirstRow = false;
        }

        if (count($table->getRows()) > 0) {
            $section->addElement($table);
        }
    }

    /**
     * Rows of a table ('tr') or cells of a row ('tc'). They may be wrapped
     * in custom XML or in content controls, and in several of these: each
     * row of a repeating section is a control inside the one of the section.
     *
     * @return \Generator<int, \DOMElement>
     */
    private function tableParts(\DOMNode $node, string $name): \Generator
    {
        foreach ($this->childElements($node) as $child) {
            if ($child->localName === $name) {
                yield $child;
            } elseif (in_array($child->localName, ['sdt', 'sdtContent', 'customXml'], true)) {
                yield from $this->tableParts($child, $name);
            }
        }
    }

    private function extractTableStyle(\DOMNode $tblNode, \DOMXPath $xpath): ?TableStyle
    {
        $tblPr = $this->queryElement($xpath, 'w:tblPr', $tblNode);

        if ($tblPr === null) {
            return null;
        }

        $style = TableStyle::make();
        $hasProps = false;

        $jcNode = $this->queryElement($xpath, 'w:jc', $tblPr);
        if ($jcNode !== null) {
            $val = $jcNode->getAttributeNS(self::NS_MAIN, 'val');
            $alignment = match ($val) {
                'center' => Alignment::CENTER,
                'right', 'end' => Alignment::RIGHT,
                default => Alignment::LEFT,
            };
            $style->setAlignment($alignment);
            $hasProps = true;
        }

        $bordersNode = $this->queryElement($xpath, 'w:tblBorders', $tblPr);
        if ($bordersNode !== null) {
            $top = $this->queryElement($xpath, 'w:top', $bordersNode);

            if ($top !== null) {
                $sz = $top->getAttributeNS(self::NS_MAIN, 'sz');
                $color = $top->getAttributeNS(self::NS_MAIN, 'color');

                if ($sz !== '') {
                    $style->setBorderWidth(Cast::asInt($sz) / 8.0);
                    $hasProps = true;
                }

                $hex = Color::toHex($color);
                if ($hex !== null) {
                    $style->setBorderColor('#' . $hex);
                    $hasProps = true;
                }
            }
        }

        $cellMargin = $this->queryElement($xpath, 'w:tblCellMar/w:top', $tblPr)
            ?? $this->queryElement($xpath, 'w:tblCellMar/w:left', $tblPr);
        if ($cellMargin !== null) {
            $w = $cellMargin->getAttributeNS(self::NS_MAIN, 'w');

            if ($w !== '') {
                $style->setCellPadding($this->twipsToPt(Cast::asInt($w)));
                $hasProps = true;
            }
        }

        return $hasProps ? $style : null;
    }

    /* =============================================================
     | Drawings / Images
     |============================================================= */

    private function parseDrawing(\DOMNode $drawing, \ZipArchive $zip): ?Image
    {
        $blip = $this->findFirst($drawing, self::NS_DRAWING, 'blip');
        $rId = $blip?->getAttributeNS(self::NS_R, 'embed') ?? '';

        if ($rId === '' || ! isset($this->relationships[$rId]) || isset($this->externalRelationships[$rId])) {
            return null;
        }

        $target = $this->relationships[$rId];
        $directory = dirname($this->mainPart);
        $zipPath = $this->resolveTarget($directory, $target);

        // Some files write "/media/image1.png" for a picture that is next
        // to the main part.
        if (! Archive::has($zip, $zipPath)) {
            $zipPath = $this->resolveTarget($directory, ltrim($target, '/'));
        }

        $width = 0;
        $height = 0;

        $extentNode = $this->findFirst($drawing, self::NS_WP, 'extent');
        if ($extentNode !== null) {
            $cx = Cast::asInt($extentNode->getAttribute('cx'));
            $cy = Cast::asInt($extentNode->getAttribute('cy'));
            $width = (int) round($cx / 9525);
            $height = (int) round($cy / 9525);
        }

        $altText = '';
        $docPr = $this->findFirst($drawing, self::NS_WP, 'docPr');
        if ($docPr !== null) {
            $altText = $docPr->getAttribute('descr') ?: $docPr->getAttribute('name') ?: '';
        }

        $data = Archive::read($zip, $zipPath);

        if ($data === null) {
            return null;
        }

        $mimeType = $this->guessMimeType($zipPath);
        $image = Image::fromData($data, $mimeType, $width, $height, $altText);
        $image->setSrc($target);

        return $image;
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
            'tiff', 'tif' => 'image/tiff',
            'svg'         => 'image/svg+xml',
            'emf'         => 'image/x-emf',
            'wmf'         => 'image/x-wmf',
            default       => 'application/octet-stream',
        };
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    private function numFmtToStyle(string $fmt): string
    {
        return $fmt === 'bullet' ? ListBlock::STYLE_BULLET : ListBlock::STYLE_ORDERED;
    }

    private function getAttributeValue(\DOMElement $element, string $name): string
    {
        $value = $element->getAttributeNS(self::NS_MAIN, $name);
        if ($value !== '') {
            return $value;
        }

        $value = $element->getAttribute($name);
        if ($value !== '') {
            return $value;
        }

        return $element->getAttribute('w:' . $name);
    }

    /**
     * Text of a paragraph (or of any part of one) as a plain string, for
     * what is kept unstyled: headings and table cells. Tabs and line
     * breaks become spaces so that the words they separate stay apart.
     * Text boxes are not followed: their paragraphs are content of their
     * own, read by {@see findTextBoxes()}.
     *
     * @param string $pageBreak what stands for an explicit page break
     */
    private function collectText(\DOMNode $node, string $pageBreak = ' '): string
    {
        $text = '';

        foreach ($this->childElements($node) as $child) {
            if ($this->isAlternateContent($child)) {
                $branch = $this->alternateContentBranch($child);

                if ($branch !== null) {
                    $text .= $this->collectText($branch, $pageBreak);
                }

                continue;
            }

            if (! $this->isWordElement($child)) {
                $text .= $this->collectText($child, $pageBreak);

                continue;
            }

            $localName = $child->localName;

            if ($localName === 't') {
                $text .= $child->textContent;
            } elseif ($localName === 'tab' || $localName === 'cr') {
                $text .= ' ';
            } elseif ($localName === 'br') {
                $text .= $this->isPageBreak($child) ? $pageBreak : ' ';
            } elseif ($localName === 'noBreakHyphen') {
                $text .= "\u{2011}";
            } elseif (! in_array($localName, ['pPr', 'rPr', 'txbxContent', 'del', 'moveFrom'], true)) {
                $text .= $this->collectText($child, $pageBreak);
            }
        }

        return $text;
    }

    /**
     * Text of every paragraph found under a node, in document order, each
     * taken once: paragraphs of nested tables, of content controls and of
     * the text boxes anchored in a paragraph.
     *
     * @return \Generator<int, string>
     */
    private function collectParagraphTexts(\DOMNode $node): \Generator
    {
        foreach ($this->childElements($node) as $child) {
            if ($this->isAlternateContent($child)) {
                $child = $this->alternateContentBranch($child);

                if ($child === null) {
                    continue;
                }
            }

            if (! $this->isWordElement($child) || $child->localName !== 'p') {
                yield from $this->collectParagraphTexts($child);

                continue;
            }

            $text = trim($this->collectText($child));

            if ($text !== '') {
                yield $text;
            }

            foreach ($this->findTextBoxes($child) as $textBox) {
                yield from $this->collectParagraphTexts($textBox);
            }
        }
    }

    /* =============================================================
     | Text boxes
     |============================================================= */

    /**
     * Reads the text boxes found under a node (a drawing, a VML picture)
     * like a body of their own and keeps the result aside: their paragraphs
     * belong after the paragraph the shape is anchored in, and reading them
     * must not disturb the list that paragraph is part of.
     */
    private function collectTextBoxes(\DOMNode $node, \DOMXPath $xpath, \ZipArchive $zip): void
    {
        foreach ($this->findTextBoxes($node) as $textBox) {
            $openLists = $this->listStack;
            $this->listStack = [];

            $content = new Section();
            $this->parseBody($textBox, $content, $xpath, $zip);

            $this->listStack = $openLists;

            foreach ($content->getElements() as $element) {
                $this->part['textBoxes'][] = $element;
            }
        }
    }

    /**
     * The w:txbxContent elements under a node, outermost only: a text box
     * inside another one is met again when the paragraphs of the outer one
     * are read.
     *
     * @return \Generator<int, \DOMElement>
     */
    private function findTextBoxes(\DOMNode $node): \Generator
    {
        foreach ($this->childElements($node) as $child) {
            if ($this->isWordElement($child) && $child->localName === 'txbxContent') {
                yield $child;

                continue;
            }

            if ($this->isAlternateContent($child)) {
                $child = $this->alternateContentBranch($child);

                if ($child === null) {
                    continue;
                }
            }

            yield from $this->findTextBoxes($child);
        }
    }

    private function isWordElement(\DOMElement $element): bool
    {
        return $element->namespaceURI === self::NS_MAIN || $element->namespaceURI === self::NS_MAIN_STRICT;
    }

    private function isAlternateContent(\DOMElement $element): bool
    {
        return $element->namespaceURI === self::NS_MC && $element->localName === 'AlternateContent';
    }

    /**
     * The branch of an mc:AlternateContent to read. Its branches hold the
     * same content for different generations of readers (a text box as a
     * DrawingML shape and as VML), so reading more than one would repeat
     * the text. The first choice that carries text is taken; when none
     * does (a symbol or an effect only recent readers know), the fallback
     * is where the readable form is.
     */
    private function alternateContentBranch(\DOMElement $alternateContent): ?\DOMElement
    {
        $firstChoice = null;
        $fallback = null;

        foreach ($this->childElements($alternateContent) as $branch) {
            if ($branch->namespaceURI !== self::NS_MC) {
                continue;
            }

            if ($branch->localName === 'Choice') {
                if ($this->carriesText($branch)) {
                    return $branch;
                }

                $firstChoice ??= $branch;
            } elseif ($branch->localName === 'Fallback') {
                $fallback ??= $branch;
            }
        }

        return $fallback ?? $firstChoice;
    }

    /**
     * Whether there is text anywhere under a node. The walk stops at the
     * first text and the answer is kept for every mc:Choice it goes
     * through: alternate contents may be nested in one another, and
     * searching each level anew would read the innermost one as many times
     * as there are levels.
     */
    private function carriesText(\DOMElement $element): bool
    {
        $isChoice = $element->namespaceURI === self::NS_MC && $element->localName === 'Choice';

        if ($isChoice && isset($this->choicesRead[spl_object_id($element)])) {
            return $this->choicesRead[spl_object_id($element)][1];
        }

        $carriesText = false;

        foreach ($this->childElements($element) as $child) {
            if (($child->localName === 't' && $this->isWordElement($child)) || $this->carriesText($child)) {
                $carriesText = true;

                break;
            }
        }

        if ($isChoice && $element->hasChildNodes()) {
            $this->ensureMemory();
            $this->choicesRead[spl_object_id($element)] = [$element, $carriesText];
        }

        return $carriesText;
    }

    private function twipsToPt(int $twips): float
    {
        return $twips / 20.0;
    }

    /**
     * Refuses a document whose content does not fit in the memory left:
     * exceeding the limit is a fatal error the caller cannot catch, and
     * markup without much text ("<w:tc/>") becomes objects that take many
     * times its size, which the size of the part does not tell. Called for
     * every element read, and again where one takes more than an object and
     * its place in a list: table cells, entries of a map.
     */
    private function ensureMemory(): void
    {
        if (++$this->elementsRead % self::MEMORY_CHECK_INTERVAL !== 0) {
            return;
        }

        $available = Memory::available();
        $taken = max(0, memory_get_usage() - $this->memoryAtStart);

        // Storage that is full is copied into one twice as large: 32 bytes
        // for each entry of a list, 16 for each object PHP keeps track of,
        // and never more than twice what the document already takes. The
        // second term is what may be allocated before the next look. Both
        // follow the size of the document, so that a small one is still
        // read when little memory is left.
        $needed = min(48 * $this->elementsRead, 2 * $taken) + min($taken, 4 * 1024 * 1024);

        if ($available !== null && $available < $needed) {
            throw new ParserException(sprintf(
                'Document DOCX trop volumineux pour la mémoire disponible (memory_limit : %s)',
                (string) ini_get('memory_limit'),
            ));
        }
    }

    /**
     * Child elements of a node. Every loop over the content of a part goes
     * through here, which is what lets {@see ensureMemory()} follow what
     * the document takes.
     *
     * @return \Generator<int, \DOMElement>
     */
    private function childElements(\DOMNode $node): \Generator
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $this->ensureMemory();

                yield $child;
            }
        }
    }

    /**
     * The first element of that name under a node, in document order. Text
     * boxes are not entered: what they hold belongs to the paragraphs they
     * contain, and a shape nested in many others would be searched again
     * for each of them.
     */
    private function findFirst(\DOMNode $node, string $namespace, string $localName): ?\DOMElement
    {
        foreach ($this->childElements($node) as $child) {
            if ($child->localName === $localName && $child->namespaceURI === $namespace) {
                return $child;
            }

            if ($child->localName === 'txbxContent' && $this->isWordElement($child)) {
                continue;
            }

            $found = $this->findFirst($child, $namespace, $localName);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The first element a location path selects. The position is part of the
     * expression because query() builds an object for every node selected.
     */
    private function queryElement(\DOMXPath $xpath, string $path, ?\DOMNode $contextNode = null): ?\DOMElement
    {
        $nodes = $xpath->query("({$path})[1]", $contextNode);
        $node = $nodes === false ? null : $nodes->item(0);

        return $node instanceof \DOMElement ? $node : null;
    }
}
