<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\{BlockElementInterface, DocumentElementInterface, DocumentInterface};
use Paperdoc\Document\{
    Blockquote,
    Bookmark,
    CodeBlock,
    Document,
    Heading,
    HorizontalRule,
    Image,
    ListBlock,
    ListItem,
    Metadata,
    PageBreak,
    Paragraph,
    Section,
    Table,
    TableCell,
    TableRow,
    TextRun,
    TextZone,
};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{PageSetup, ParagraphStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Cast;
use Paperdoc\Support\Color;
use Paperdoc\Support\ImageSource;
use Paperdoc\Support\TextDirection;
use Paperdoc\Support\Xml;

/**
 * Native DOCX renderer producing a valid Office Open XML
 * (WordprocessingML) package via ZipArchive — no third-party deps.
 *
 * Supports the full v0.4.0 model core: paragraphs (run-level styling),
 * typed headings (Heading1..Heading6), ordered/bullet lists with
 * arbitrary nesting, blockquotes, code blocks, bookmarks (as internal
 * link targets), hyperlinks (external + anchor, with preserved run
 * styling), tables with colspan, embedded images and page breaks.
 */
class DocxRenderer extends AbstractRenderer
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    // US Letter with 1" margins: the page of a document that asks for none.
    private const DEFAULT_PAGE_WIDTH_TWIPS = 12240;
    private const DEFAULT_PAGE_HEIGHT_TWIPS = 15840;
    private const MARGIN_TWIPS = 1440;
    // Page sides Word accepts: 0.1" to 22".
    private const MIN_PAGE_TWIPS = 144;
    private const MAX_PAGE_TWIPS = 31680;

    // Columns Word allows in a table.
    private const MAX_TABLE_COLUMNS = 63;

    // Abstract numbering definitions: one for the bullet lists, then one
    // per nesting rank of the ordered lists.
    private const BULLET_ABSTRACT_ID = 1;
    private const FIRST_ORDERED_ABSTRACT_ID = 2;

    private const EMU_PER_PIXEL = 9525;
    // 914400 EMU/inch ÷ 1440 twips/inch.
    private const EMU_PER_TWIP = 635;

    /* -------------------------------------------------------------
     | Per-render state (reset in buildDocx)
     |------------------------------------------------------------- */

    private int $bookmarkSeq = 0;
    private int $relSeq = 1;

    /** @var array<string, string> heading / bookmark id => Word bookmark name */
    private array $bookmarkNames = [];

    /** @var array<string, true> bookmark names given out, lower-cased */
    private array $bookmarkNamesTaken = [];

    /** @var array<string, int> first characters of a bookmark name, lower-cased => last number appended to one of them */
    private array $bookmarkNumbers = [];

    /** @var array<string, array{type: string, target: string, targetMode?: string}> */
    private array $relationships = [];

    /** @var array<string, array{id: int, mimeType: string, data: string, extension: string}> */
    private array $images = [];

    /** @var array<int, array{abstractId: int, start: int|null, level: int}> one "num" entry per list in the document */
    private array $lists = [];

    /** Ordered lists being written: the one at hand and those around it. */
    private int $openOrderedLists = 0;

    private ?string $headerXml = null;
    private ?string $footerXml = null;
    private ?string $headerRelId = null;
    private ?string $footerRelId = null;

    /** @var list<string> */
    private array $documentFootnotes = [];

    private int $columnCount = 1;
    private float $columnGapPt = 18.0;

    private int $pageWidthTwips = self::DEFAULT_PAGE_WIDTH_TWIPS;
    private int $pageHeightTwips = self::DEFAULT_PAGE_HEIGHT_TWIPS;

    public function getFormat(): string { return 'docx'; }

    public function render(DocumentInterface $document): string
    {
        // Silenced: it falls back to another directory with a notice.
        $tmp = @tempnam(sys_get_temp_dir(), 'paperdoc_docx_');

        if ($tmp === false) {
            throw new RendererException('Unable to create a temporary file for the DOCX');
        }

        try {
            $this->buildDocx($document, $tmp);

            $bytes = @file_get_contents($tmp);

            if ($bytes === false) {
                throw new RendererException("Unable to read back DOCX file: {$tmp}");
            }

            return $bytes;
        } finally {
            @unlink($tmp);
        }
    }

    public function save(DocumentInterface $document, string $filename): void
    {
        $this->ensureDirectoryWritable($filename);
        $this->buildDocx($document, $filename);
    }

    private function buildDocx(DocumentInterface $document, string $filename): void
    {
        $this->bookmarkSeq  = 0;
        $this->bookmarkNames = [];
        $this->bookmarkNamesTaken = [];
        $this->bookmarkNumbers = [];
        $this->relSeq       = 1;
        $this->relationships = [];
        $this->images       = [];
        $this->lists        = [];
        $this->openOrderedLists = 0;
        $this->headerXml    = null;
        $this->footerXml    = null;
        $this->headerRelId  = null;
        $this->footerRelId  = null;
        $this->documentFootnotes = [];
        $this->columnCount = 1;
        $this->columnGapPt = 18.0;
        $this->pageWidthTwips = self::DEFAULT_PAGE_WIDTH_TWIPS;
        $this->pageHeightTwips = self::DEFAULT_PAGE_HEIGHT_TWIPS;

        $bodyXml = $this->buildDocumentBody($document);
        $this->prepareRunningElements($document);

        $parts = ['word/document.xml' => $this->wrapDocument($bodyXml)];

        if ($this->headerXml !== null) {
            $parts['word/header1.xml'] = $this->headerXml;
        }
        if ($this->footerXml !== null) {
            $parts['word/footer1.xml'] = $this->footerXml;
        }
        $parts['word/styles.xml'] = $this->buildStyles();
        $parts['word/numbering.xml'] = $this->buildNumbering();
        $parts['word/_rels/document.xml.rels'] = $this->buildDocumentRels();
        $parts['_rels/.rels'] = $this->buildRootRels();
        $parts['[Content_Types].xml'] = $this->buildContentTypes();
        $parts['docProps/core.xml'] = $this->buildCoreProps($document);
        $parts['docProps/app.xml'] = $this->buildAppProps();

        foreach ($this->images as $image) {
            $parts['word/media/image' . $image['id'] . '.' . $image['extension']] = $image['data'];
        }

        // Only now that everything is rendered: a document that cannot be
        // must not cost the file it was to replace.
        if (file_exists($filename)) {
            @unlink($filename);
        }

        $zip = new \ZipArchive();

        if ($zip->open($filename, \ZipArchive::CREATE) !== true) {
            throw new RendererException("Unable to create DOCX file: {$filename}");
        }

        foreach ($parts as $name => $content) {
            if ($zip->addFromString($name, $content) !== true) {
                // Closing would write the parts added so far: a package
                // with a part missing must not be left behind.
                @$zip->close();
                @unlink($filename);

                throw new RendererException("Unable to write {$name} to DOCX file: {$filename}");
            }
        }

        // Silenced: the failure is reported by the exception, the PHP
        // warning would say it a second time.
        if (@$zip->close() !== true) {
            throw new RendererException("Unable to finalize DOCX file: {$filename}");
        }
    }

    /* =============================================================
     | word/document.xml
     |============================================================= */

    private function wrapDocument(string $body): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<w:document xmlns:w="' . self::NS_W . '" xmlns:r="' . self::NS_R . '"';
        $xml .= ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"';
        $xml .= ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';
        $xml .= ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">';
        $xml .= '<w:body>';
        $xml .= $body;
        $xml .= $this->buildSectPr();
        $xml .= '</w:body></w:document>';

        return $xml;
    }

    private function buildDocumentBody(DocumentInterface $document): string
    {
        $sections = $document->getSections();

        if (empty($sections)) {
            return '<w:p/>';
        }

        // Before anything is rendered: table and image widths depend on it.
        $this->resolvePageSize($sections);

        $xml = '';

        foreach ($sections as $section) {
            $setup = $section->getPageSetup();
            if ($setup !== null && $setup->getColumnCount() > $this->columnCount) {
                $this->columnCount = $setup->getColumnCount();
                $this->columnGapPt = $setup->getColumnGap();
            }
            $xml .= $this->renderSection($section);
        }

        if ($this->documentFootnotes !== []) {
            $xml .= '<w:p><w:pPr><w:pBdr><w:top w:val="single" w:sz="6" w:space="1" w:color="999999"/></w:pBdr></w:pPr></w:p>';
            foreach ($this->documentFootnotes as $i => $text) {
                $xml .= '<w:p><w:r><w:rPr><w:sz w:val="18"/></w:rPr>'
                    . $this->renderRunText(sprintf('[%d] %s', $i + 1, $text), true)
                    . '</w:r></w:p>';
            }
        }

        return $xml;
    }

    /**
     * The package has one section for the whole document, so one page
     * size: that of the first section that asks for one.
     *
     * A PageSetup is also created behind the scenes by setColumnCount()
     * or setPagePadding(). Its default dimensions are then nobody's
     * choice, and they do not replace the US Letter default.
     *
     * @param array<Section> $sections
     */
    private function resolvePageSize(array $sections): void
    {
        $untouched = new PageSetup();

        foreach ($sections as $section) {
            $setup = $section->getPageSetup();

            if ($setup === null || ! ($setup->getWidth() > 0 && $setup->getHeight() > 0)) {
                continue;
            }

            if ($setup->getSize() === null
                && $setup->getWidth() === $untouched->getWidth()
                && $setup->getHeight() === $untouched->getHeight()) {
                continue;
            }

            $this->pageWidthTwips  = $this->pageSideTwips($setup->getWidth());
            $this->pageHeightTwips = $this->pageSideTwips($setup->getHeight());

            return;
        }
    }

    private function pageSideTwips(float $points): int
    {
        return (int) round(max(self::MIN_PAGE_TWIPS, min(self::MAX_PAGE_TWIPS, $points * 20)));
    }

    /**
     * Margin of a page side: 1", less on a page too small for it. The
     * padding of a PageSetup is not used: it belongs to one section (0 on
     * a full-bleed cover) while this margin applies to all the pages.
     */
    private function marginTwips(int $pageSideTwips): int
    {
        return min(self::MARGIN_TWIPS, intdiv($pageSideTwips, 4));
    }

    private function contentWidthTwips(): int
    {
        return $this->pageWidthTwips - 2 * $this->marginTwips($this->pageWidthTwips);
    }

    private function renderSection(Section $section): string
    {
        $xml = '';

        foreach ($section->getElements() as $element) {
            $xml .= $this->renderBlock($element);
        }

        return $xml;
    }

    private function renderBlock(DocumentElementInterface $element, int $indentTwips = 0): string
    {
        return match (true) {
            $element instanceof Heading        => $this->renderHeading($element, $indentTwips),
            $element instanceof Paragraph      => $this->renderParagraph($element, $indentTwips),
            $element instanceof ListBlock      => $this->renderList($element, 0, $indentTwips),
            $element instanceof Blockquote     => $this->renderBlockquote($element, $indentTwips),
            $element instanceof CodeBlock     => $this->renderCodeBlock($element, $indentTwips),
            $element instanceof Bookmark       => $this->renderBookmark($element),
            $element instanceof Table          => $this->renderTable($element),
            $element instanceof Image          => $this->renderImageBlock($element),
            $element instanceof HorizontalRule => $this->renderHorizontalRule($element),
            $element instanceof TextZone       => $this->renderTextZone($element, $indentTwips),
            $element instanceof \Paperdoc\Document\TableOfContents => $this->renderTableOfContents($element),
            $element instanceof PageBreak      => '<w:p><w:r><w:br w:type="page"/></w:r></w:p>',
            default                            => '',
        };
    }

    /**
     * A zone is positioned on the page in PDF and HTML only. Its text is
     * still part of the document: here its paragraphs are written in the
     * text flow, where the zone stands among the elements.
     */
    private function renderTextZone(TextZone $zone, int $indentTwips = 0): string
    {
        $xml = '';

        foreach ($zone->getParagraphs() as $paragraph) {
            $xml .= $this->renderParagraph($paragraph, $indentTwips);
        }

        return $xml;
    }

    /**
     * Native Word TOC field — readers prompt to update it, which fills
     * in real page numbers and links.
     */
    private function renderTableOfContents(\Paperdoc\Document\TableOfContents $toc): string
    {
        $xml = '';

        if ($toc->getTitle() !== '') {
            $xml .= '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r>'
                . $this->renderRunText($toc->getTitle(), true) . '</w:r></w:p>';
        }

        $instr = sprintf(' TOC \o "1-%d" \h \z \u ', $toc->getMaxLevel());

        $xml .= '<w:p>'
            . '<w:r><w:fldChar w:fldCharType="begin" w:dirty="true"/></w:r>'
            . '<w:r><w:instrText xml:space="preserve">' . $this->escapeXml($instr) . '</w:instrText></w:r>'
            . '<w:r><w:fldChar w:fldCharType="separate"/></w:r>'
            . '<w:r><w:t xml:space="preserve">Right-click and choose "Update Field" to build the table of contents.</w:t></w:r>'
            . '<w:r><w:fldChar w:fldCharType="end"/></w:r>'
            . '</w:p>';

        return $xml;
    }

    /**
     * Renders a {@see HorizontalRule} as the canonical Word
     * "horizontal line": an empty paragraph carrying a bottom border
     * with the requested colour and thickness. Word measures border
     * thickness in eighths-of-a-point ("sz" attribute), so we convert.
     */
    private function renderHorizontalRule(HorizontalRule $rule): string
    {
        $color = Color::toHex($rule->getColor()) ?? '999999';

        // Word's "sz" border attribute is in eighths-of-a-point. We
        // clamp to the practical Word range [4..96] so the rule is
        // always visibly drawn.
        $sz = (int) round($rule->getThickness() * 8.0);
        $sz = max(4, min(96, $sz));

        // marginTop/Bottom translated to Word "spacing" (in twips).
        $before = (int) round($rule->getMarginTop() * 20.0);
        $after  = (int) round($rule->getMarginBottom() * 20.0);

        // pBdr precedes spacing in the pPr sequence.
        return sprintf(
            '<w:p><w:pPr>'
            . '<w:pBdr><w:bottom w:val="single" w:sz="%d" w:space="1" w:color="%s"/></w:pBdr>'
            . '<w:spacing w:before="%d" w:after="%d"/>'
            . '</w:pPr></w:p>',
            $sz,
            $color,
            $before,
            $after,
        );
    }

    /* =============================================================
     | Paragraph / Heading
     |============================================================= */

    private function renderParagraph(Paragraph $paragraph, int $indentTwips = 0): string
    {
        $xml = '<w:p>';
        $xml .= $this->renderParagraphProperties(
            $paragraph->getStyle(),
            indent: $indentTwips,
            rtl: TextDirection::isRtl($paragraph->getPlainText()),
        );

        foreach ($paragraph->getRuns() as $run) {
            $xml .= $this->renderRun($run);
        }

        $xml .= '</w:p>';

        return $xml;
    }

    private function renderHeading(Heading $heading, int $indentTwips = 0): string
    {
        $level = max(1, min(6, $heading->getLevel()));

        $bookmarkOpen  = '';
        $bookmarkClose = '';

        if ($heading->hasId()) {
            [$bookmarkOpen, $bookmarkClose] = $this->wrapBookmark($heading->getId());
        }

        $xml = '<w:p><w:pPr>';
        $xml .= '<w:pStyle w:val="Heading' . $level . '"/>';

        if ($indentTwips > 0) {
            $xml .= '<w:ind w:left="' . $indentTwips . '"/>';
        }

        $xml .= '</w:pPr>';
        $xml .= $bookmarkOpen;

        foreach ($heading->getRuns() as $run) {
            $xml .= $this->renderRun($run);
        }

        $xml .= $bookmarkClose;
        $xml .= '</w:p>';

        return $xml;
    }

    private function renderParagraphProperties(
        ?ParagraphStyle $style,
        ?string $extraStyleId = null,
        int $indent = 0,
        bool $preserveSpaces = false,
        bool $indentFromStyleOnly = false,
        bool $rtl = false,
    ): string {
        $pStyle = '';
        $jc = '';
        $spacing = '';

        if ($extraStyleId !== null) {
            $pStyle = '<w:pStyle w:val="' . $extraStyleId . '"/>';
        }

        if ($style !== null) {
            $heading = $style->getHeadingLevel();

            if ($extraStyleId === null && $heading !== null && $heading >= 1 && $heading <= 6) {
                $pStyle = '<w:pStyle w:val="Heading' . $heading . '"/>';
            }

            $alignmentVal = match ($style->getAlignment()) {
                Alignment::CENTER  => 'center',
                Alignment::RIGHT   => 'right',
                Alignment::JUSTIFY => 'both',
                default            => null,
            };

            if ($alignmentVal !== null) {
                $jc = '<w:jc w:val="' . $alignmentVal . '"/>';
            }

            if ($style->getSpaceBefore() > 0) {
                $spacing .= ' w:before="' . (int) round($style->getSpaceBefore() * 20) . '"';
            }
            if ($style->getSpaceAfter() > 0) {
                $spacing .= ' w:after="' . (int) round($style->getSpaceAfter() * 20) . '"';
            }
            if ($style->getLineSpacing() > 0 && abs($style->getLineSpacing() - 1.0) > 0.001) {
                $spacing .= ' w:line="' . (int) round($style->getLineSpacing() * 240) . '" w:lineRule="auto"';
            }
            if ($spacing !== '') {
                $spacing = '<w:spacing' . $spacing . '/>';
            }
        }

        // pPr is a sequence (ECMA-376 Part 1, §17.3.1.26): Word expects
        // pStyle, bidi, spacing, ind, jc and rPr in that order.
        $parts = $pStyle;

        // <w:bidi/> pose le sens du paragraphe : Word applique alors
        // l'algorithme bidirectionnel et aligne à droite par défaut.
        if ($rtl) {
            $parts .= '<w:bidi/>';
        }

        $parts .= $spacing;

        if ($indent > 0 && ! $indentFromStyleOnly) {
            $parts .= '<w:ind w:left="' . $indent . '"/>';
        }

        $parts .= $jc;

        if ($preserveSpaces) {
            $parts .= '<w:rPr><w:noProof/></w:rPr>';
        }

        return $parts === '' ? '' : '<w:pPr>' . $parts . '</w:pPr>';
    }

    /* =============================================================
     | Lists
     |============================================================= */

    private function renderList(ListBlock $list, int $depth, int $baseIndent = 0): string
    {
        $numId = $this->registerList($list, $depth);
        $xml = '';

        if ($list->isOrdered()) {
            $this->openOrderedLists++;
        }

        foreach ($list->getItems() as $item) {
            $xml .= $this->renderListItem($item, $numId, $depth, $baseIndent);
        }

        if ($list->isOrdered()) {
            $this->openOrderedLists--;
        }

        return $xml;
    }

    private function renderListItem(ListItem $item, int $numId, int $depth, int $baseIndent): string
    {
        $xml = '<w:p><w:pPr>';
        $xml .= '<w:pStyle w:val="ListParagraph"/>';
        $xml .= '<w:numPr>';
        $xml .= '<w:ilvl w:val="' . min(8, $depth) . '"/>';
        $xml .= '<w:numId w:val="' . $numId . '"/>';
        $xml .= '</w:numPr>';

        if ($baseIndent > 0) {
            $xml .= '<w:ind w:left="' . ($baseIndent + (($depth + 1) * 360)) . '"/>';
        }

        $xml .= '</w:pPr>';

        foreach ($item->getRuns() as $run) {
            $xml .= $this->renderRun($run);
        }

        $xml .= '</w:p>';

        foreach ($item->getBlocks() as $block) {
            if ($block instanceof ListBlock) {
                $xml .= $this->renderList($block, $depth + 1, $baseIndent);
                continue;
            }

            $xml .= $this->renderBlock($block, $baseIndent + (($depth + 1) * 720));
        }

        return $xml;
    }

    /**
     * Lists that use the same abstract definition at the same level share
     * one counter. An ordered list inside another one can sit at the same
     * level (in a blockquote or a table cell of an item, or past the ninth
     * level) and the outer list would go on from the numbers of the inner
     * one: each takes the definition of its nesting rank.
     */
    private function registerList(ListBlock $list, int $depth): int
    {
        $this->lists[] = [
            'abstractId' => $list->isOrdered()
                ? self::FIRST_ORDERED_ABSTRACT_ID + $this->openOrderedLists
                : self::BULLET_ABSTRACT_ID,
            'start' => $list->isOrdered() ? $list->getStart() : null,
            'level' => min(8, $depth),
        ];

        return count($this->lists);
    }

    /* =============================================================
     | Blockquote + CodeBlock + Bookmark + Image
     |============================================================= */

    private function renderBlockquote(Blockquote $quote, int $indent = 0): string
    {
        $quoteIndent = $indent + 720;
        $xml = '';

        foreach ($quote->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $xml .= $this->renderQuotedParagraph($element, $quoteIndent);
                continue;
            }

            $xml .= $this->renderBlock($element, $quoteIndent);
        }

        return $xml;
    }

    private function renderQuotedParagraph(Paragraph $paragraph, int $indent): string
    {
        $xml = '<w:p><w:pPr>';
        $xml .= '<w:pStyle w:val="Quote"/>';
        $xml .= '<w:ind w:left="' . $indent . '"/>';
        $xml .= '</w:pPr>';

        foreach ($paragraph->getRuns() as $run) {
            $xml .= $this->renderRun($run);
        }

        $xml .= '</w:p>';

        return $xml;
    }

    private function renderCodeBlock(CodeBlock $code, int $indent = 0): string
    {
        $xml = '<w:p><w:pPr>';
        $xml .= '<w:pStyle w:val="Code"/>';

        if ($indent > 0) {
            $xml .= '<w:ind w:left="' . $indent . '"/>';
        }

        $xml .= '</w:pPr>';

        $lines = $code->getLines();

        if ($lines === []) {
            $xml .= '<w:r><w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/></w:rPr><w:t xml:space="preserve"></w:t></w:r>';
            $xml .= '</w:p>';
            return $xml;
        }

        $xml .= '<w:r><w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/></w:rPr>';

        $xml .= $this->renderRunText(implode("\n", $lines), true);
        $xml .= '</w:r></w:p>';

        return $xml;
    }

    private function renderBookmark(Bookmark $bookmark): string
    {
        [$open, $close] = $this->wrapBookmark($bookmark->getId());

        return '<w:p>' . $open . $close . '</w:p>';
    }

    /** @return array{0: string, 1: string} */
    private function wrapBookmark(string $id): array
    {
        $bookmarkId = $this->bookmarkSeq++;
        $name = $this->bookmarkName($id);

        return [
            '<w:bookmarkStart w:id="' . $bookmarkId . '" w:name="' . $this->escapeXml($name) . '"/>',
            '<w:bookmarkEnd w:id="' . $bookmarkId . '"/>',
        ];
    }

    /**
     * The Word bookmark name standing for an id, the same for the bookmark
     * and for every link that points to it (a link may be rendered before
     * its target). Two ids can reduce to the same 40 characters, and Word
     * compares names without regard to case: the second one to come gets
     * a numbered name.
     */
    private function bookmarkName(string $id): string
    {
        if (isset($this->bookmarkNames[$id])) {
            return $this->bookmarkNames[$id];
        }

        $base = $this->sanitiseBookmarkName($id);
        $name = $base;

        // The number takes the place of the last characters of a long name.
        // Names that only differ there share one counter: with a counter
        // each, they would all try the same numbers again from the start.
        $prefix = mb_strtolower(mb_substr($base, 0, 30));

        while (isset($this->bookmarkNamesTaken[mb_strtolower($name)])) {
            $n = ($this->bookmarkNumbers[$prefix] ?? 1) + 1;
            $this->bookmarkNumbers[$prefix] = $n;

            $suffix = '_' . $n;
            $name = mb_substr($base, 0, 40 - strlen($suffix)) . $suffix;
        }

        $this->bookmarkNamesTaken[mb_strtolower($name)] = true;

        return $this->bookmarkNames[$id] = $name;
    }

    private function sanitiseBookmarkName(string $id): string
    {
        // Letters and digits of any script are allowed in a bookmark name.
        // The Unicode pattern gives null for an id that is not UTF-8.
        $clean = preg_replace('/[^\p{L}\p{M}\p{Nd}_]/u', '_', $id)
            ?? preg_replace('/[^A-Za-z0-9_]/', '_', $id)
            ?? $id;

        if ($clean === '' || preg_match('/^[\p{L}_]/u', $clean) !== 1) {
            $clean = '_' . $clean;
        }

        return mb_substr($clean, 0, 40);
    }

    private function renderImageBlock(Image $image): string
    {
        $data = $image->getData();
        $mime = $image->getMimeType();

        if ($data === null || $mime === null) {
            // The source may come from a parsed document: only a local
            // file that is an image by content is copied into the package.
            $data = ImageSource::read($image->getSrc());

            if ($data === null) {
                return '';
            }
        }

        // What the bytes are, not what the file name or the caller says;
        // the declared type only stands for formats that cannot be
        // recognised (EMF, WMF).
        $mime = ImageSource::mimeType($data) ?? $mime ?? 'image/png';

        $ext = $this->extensionForMime($mime);
        $imgId = count($this->images) + 1;
        $key = 'image' . $imgId;
        $this->images[$key] = [
            'id' => $imgId,
            'mimeType' => $mime,
            'data' => $data,
            'extension' => $ext,
        ];

        $relId = $this->registerRelationship(
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image',
            'media/image' . $imgId . '.' . $ext,
        );

        [$widthPx, $heightPx] = $this->resolveImageDimensions($image, $data);
        $cx = $widthPx * self::EMU_PER_PIXEL;
        $cy = $heightPx * self::EMU_PER_PIXEL;

        // Cap to content area to prevent overflow / text reflow issues
        // in Word and LibreOffice.
        $maxCx = $this->contentWidthTwips() * self::EMU_PER_TWIP;
        if ($cx > $maxCx) {
            $scale = $maxCx / $cx;
            $cx = (int) round($cx * $scale);
            $cy = (int) round($cy * $scale);
        }

        $alt = $this->escapeXml($image->getAlt());
        $docPrId = $imgId;

        $xml = '<w:p><w:r><w:drawing>';
        $xml .= '<wp:inline distT="0" distB="0" distL="0" distR="0">';
        $xml .= '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>';
        $xml .= '<wp:effectExtent l="0" t="0" r="0" b="0"/>';
        $xml .= '<wp:docPr id="' . $docPrId . '" name="Picture ' . $docPrId . '" descr="' . $alt . '"/>';
        $xml .= '<wp:cNvGraphicFramePr><a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/></wp:cNvGraphicFramePr>';
        $xml .= '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">';
        $xml .= '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">';
        $xml .= '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">';
        $xml .= '<pic:nvPicPr>';
        $xml .= '<pic:cNvPr id="' . $docPrId . '" name="picture' . $imgId . '.' . $ext . '"/>';
        $xml .= '<pic:cNvPicPr/>';
        $xml .= '</pic:nvPicPr>';
        $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $xml .= '<pic:blipFill><a:blip xmlns:r="' . $rNs . '" r:embed="' . $relId . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>';
        $xml .= '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>';
        $xml .= '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>';
        $xml .= '</pic:pic>';
        $xml .= '</a:graphicData></a:graphic>';
        $xml .= '</wp:inline>';
        $xml .= '</w:drawing></w:r></w:p>';

        return $xml;
    }

    /**
     * Resolve final pixel dimensions for an image. Honours explicit
     * width/height, otherwise inspects the actual binary via
     * getimagesize() so the aspect ratio is preserved. Falls back to a
     * sane 400×300 default only when both inputs and detection fail.
     *
     * @return array{0: int, 1: int}
     */
    private function resolveImageDimensions(Image $image, string $data): array
    {
        $w = $image->getWidth();
        $h = $image->getHeight();

        if ($w > 0 && $h > 0) {
            return [$w, $h];
        }

        $info = @getimagesizefromstring($data);
        $realW = $info ? (int) $info[0] : 0;
        $realH = $info ? (int) $info[1] : 0;

        if ($realW > 0 && $realH > 0) {
            if ($w > 0) {
                return [$w, (int) round($realH * ($w / $realW))];
            }
            if ($h > 0) {
                return [(int) round($realW * ($h / $realH)), $h];
            }
            return [$realW, $realH];
        }

        return [$w > 0 ? $w : 400, $h > 0 ? $h : 300];
    }

    /* =============================================================
     | Runs / Hyperlinks
     |============================================================= */

    private function renderRun(TextRun $run): string
    {
        $link = $run->getLink();

        if ($link !== null) {
            return $this->renderHyperlinkRun($run, $link);
        }

        return $this->renderPlainRun($run);
    }

    private function renderPlainRun(TextRun $run): string
    {
        $text = $run->getText();
        $footnoteXml = '';

        if ($run->getFootnote() !== null) {
            $this->documentFootnotes[] = $run->getFootnote()->getText();
            $number = count($this->documentFootnotes);
            $footnoteXml = '<w:r><w:rPr><w:sz w:val="16"/><w:vertAlign w:val="superscript"/></w:rPr>'
                . '<w:t>' . $this->escapeXml('[' . $number . ']') . '</w:t></w:r>';
        }

        if ($text === '') {
            return $footnoteXml;
        }

        $xml = '<w:r>';
        $rPr = $this->renderRunProperties($run->getStyle(), TextDirection::isRtl($text));
        if ($rPr !== '') {
            $xml .= $rPr;
        }

        $xml .= $this->renderRunText($text);
        $xml .= '</w:r>';

        return $xml . $footnoteXml;
    }

    /**
     * Text inside a <w:r>, its line breaks and tabs written as the elements
     * WordprocessingML has for them: a tab left as a character is mere
     * white space, shown as one space.
     *
     * Vertical tab is the soft return of text copied out of Word or Excel,
     * form feed the page separator of extracted PDF text: XML cannot carry
     * either, and dropping them would glue two words. Both break the line.
     */
    private function renderRunText(string $text, bool $preserveSpaces = false): string
    {
        $xml = '';
        $chunks = preg_split('/(\r\n|[\r\n\x0B\x0C\t])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        foreach ($chunks === false ? [$text] : $chunks as $chunk) {
            if ($chunk === "\t") {
                $xml .= '<w:tab/>';
                continue;
            }

            if (trim($chunk, "\r\n\x0B\x0C") === '') {
                $xml .= '<w:br/>';
                continue;
            }

            $escaped = $this->escapeXml($chunk);
            $space = $preserveSpaces || $escaped !== trim($escaped, ' ') ? ' xml:space="preserve"' : '';
            $xml .= '<w:t' . $space . '>' . $escaped . '</w:t>';
        }

        return $xml;
    }

    private function renderHyperlinkRun(TextRun $run, TextLink $link): string
    {
        $style = $this->hyperlinkStyle($run->getStyle());
        $innerRun = new TextRun($run->getText(), $style, null, $run->getFootnote());
        $inner = $this->renderPlainRun($innerRun);

        if ($inner === '') {
            return '';
        }

        $attrs = '';

        if ($link->getUrl() !== '') {
            $relId = $this->registerRelationship(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink',
                $link->getUrl(),
                'External',
            );
            $attrs .= ' r:id="' . $relId . '"';

            // The fragment names a place in the target, not one of the
            // bookmarks written here: it is kept as it is.
            $fragment = ltrim($link->getAnchor(), '#');

            if ($fragment !== '') {
                $attrs .= ' w:anchor="' . $this->escapeXml($fragment) . '"';
            }
        } elseif ($link->getAnchor() !== '') {
            $attrs .= ' w:anchor="' . $this->escapeXml($this->bookmarkName($link->getAnchor())) . '"';
        }

        if ($link->getTitle() !== '') {
            $attrs .= ' w:tooltip="' . $this->escapeXml($link->getTitle()) . '"';
        }

        return '<w:hyperlink' . $attrs . ' w:history="1">' . $inner . '</w:hyperlink>';
    }

    private function hyperlinkStyle(?TextStyle $original): TextStyle
    {
        $style = $original !== null
            ? TextStyle::make()
                ->setFontFamily($original->getFontFamily())
                ->setFontSize($original->getFontSize())
                ->setBold($original->isBold())
                ->setItalic($original->isItalic())
                ->setColor((Color::toHex($original->getColor()) ?? '000000') === '000000' ? '#0563C1' : $original->getColor())
                ->setUnderline(true)
            : TextStyle::make()->setColor('#0563C1')->setUnderline(true);

        return $style;
    }

    private function renderRunProperties(?TextStyle $style, bool $rtl = false): string
    {
        // <w:rtl/> indique à Word que le contenu est de droite à gauche :
        // sans lui l'arabe et l'hébreu sont posés comme du texte gauche-droite
        // et la ponctuation atterrit du mauvais côté.
        $rtlXml = $rtl ? '<w:rtl/>' : '';

        if ($style === null) {
            return $rtlXml === '' ? '' : '<w:rPr>' . $rtlXml . '</w:rPr>';
        }

        // Children in the order Word writes them (ECMA-376 Part 1,
        // §17.3.2.28): rFonts, b, i, strike, color, sz, u, shd, rtl.
        $parts = '';

        $font = $style->getFontFamily();
        if ($font !== '' && $font !== 'Helvetica') {
            $escaped = $this->escapeXml($font);
            $parts .= '<w:rFonts w:ascii="' . $escaped . '" w:hAnsi="' . $escaped . '" w:cs="' . $escaped . '"/>';
        }

        if ($style->isBold()) {
            $parts .= '<w:b/><w:bCs/>';
        }

        if ($style->isItalic()) {
            $parts .= '<w:i/><w:iCs/>';
        }

        if ($style->isStrikethrough()) {
            $parts .= '<w:strike/>';
        }

        // ST_HexColor only takes six hexadecimal digits: a value that is
        // not a colour is left out rather than written as it is.
        $color = Color::toHex($style->getColor());
        if ($color !== null && $color !== '000000') {
            $parts .= '<w:color w:val="' . $color . '"/>';
        }

        $size = $style->getFontSize();
        if ($size > 0 && abs($size - 12.0) > 0.001) {
            $halfPoints = (int) round($size * 2);
            $parts .= '<w:sz w:val="' . $halfPoints . '"/><w:szCs w:val="' . $halfPoints . '"/>';
        }

        if ($style->isUnderline()) {
            $parts .= '<w:u w:val="single"/>';
        }

        $highlight = $style->getHighlight() === null ? null : Color::toHex($style->getHighlight());
        if ($highlight !== null) {
            $parts .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $highlight . '"/>';
        }

        $parts .= $rtlXml;

        return $parts === '' ? '' : '<w:rPr>' . $parts . '</w:rPr>';
    }

    /* =============================================================
     | Tables
     |============================================================= */

    private function renderTable(Table $table): string
    {
        $colCount = $this->gridColumnCount($table);
        $colTwips = $this->computeTableColumnTwips($table, $colCount);

        $xml = '<w:tbl>';
        $xml .= '<w:tblPr>';
        $xml .= '<w:tblW w:w="5000" w:type="pct"/>';
        $xml .= '<w:tblBorders>';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
            $xml .= '<w:' . $side . ' w:val="single" w:sz="4" w:space="0" w:color="auto"/>';
        }
        $xml .= '</w:tblBorders>';
        $xml .= '</w:tblPr>';

        // Required by ECMA-376 — without it Word warns and LibreOffice
        // sometimes lays out cells incorrectly.
        if ($colCount > 0) {
            $xml .= '<w:tblGrid>';
            foreach ($colTwips as $w) {
                $xml .= '<w:gridCol w:w="' . $w . '"/>';
            }
            $xml .= '</w:tblGrid>';
        }

        foreach ($table->getRows() as $row) {
            $xml .= $this->renderTableRow($row, $colTwips, $this->rowSpans($row, $colCount));
        }

        $xml .= '</w:tbl>';

        return $xml;
    }

    /**
     * Number of columns of the table grid. A cell with a colspan covers
     * several of them, so this is not the number of cells of the longest
     * row, which is what {@see Table::getColumnCount()} gives.
     *
     * The grid is that of the widest row, except when a row owes its width
     * to a last cell that spans, on its own, more columns than all the
     * other rows use: `colspan="100%"` (read as 100) or `colspan="10"` over
     * five columns are usual ways to write "the whole row". Such a cell
     * stops at the edge of the table instead of adding empty columns to it.
     *
     * Rowspans play no part: a row is written with its own cells only, from
     * the first column on.
     */
    private function gridColumnCount(Table $table): int
    {
        $longestRow = $table->getColumnCount();

        // As wide as Word accepts, or wider: nothing to add for the spans.
        if ($longestRow >= self::MAX_TABLE_COLUMNS) {
            return $longestRow;
        }

        // Columns it takes for every cell to have one to start in.
        $needed = 0;
        $rows = [];

        foreach ($table->getRows() as $row) {
            $end = 0;
            $lastSpan = 0;

            foreach ($row->getCells() as $cell) {
                $needed = max($needed, $end + 1);
                $lastSpan = max(1, $cell->getColspan());
                // More columns than a table can have is not a width: the
                // next cell may start right after this one.
                $end += $lastSpan > self::MAX_TABLE_COLUMNS ? 1 : $lastSpan;
            }

            if ($lastSpan > 0 && $lastSpan <= self::MAX_TABLE_COLUMNS) {
                $rows[] = [min(self::MAX_TABLE_COLUMNS, $end), $lastSpan];
            }
        }

        $needed = min(self::MAX_TABLE_COLUMNS, $needed);
        $columns = 0;
        sort($rows);

        foreach ($rows as [$end, $lastSpan]) {
            if ($end >= $needed && ($columns === 0 || $lastSpan <= $columns)) {
                $columns = $end;
            }
        }

        return max($needed, $columns);
    }

    /**
     * Grid columns each cell of a row covers: those its colspan asks for,
     * as long as they leave one to every cell that follows in the row.
     *
     * @return list<int<1, max>>
     */
    private function rowSpans(TableRow $row, int $colCount): array
    {
        $cells = $row->getCells();
        $free = $colCount - count($cells);
        $spans = [];

        foreach ($cells as $cell) {
            $extra = max(0, min($free, $cell->getColspan() - 1));
            $free -= $extra;
            $spans[] = 1 + $extra;
        }

        return $spans;
    }

    /**
     * @return array<int, int> per-column width in twips (sum = content width).
     */
    private function computeTableColumnTwips(Table $table, int $colCount): array
    {
        if ($colCount <= 0) {
            return [];
        }

        $contentTwips = $this->contentWidthTwips();
        $widths = $table->getColumnWidths();

        // Widths that do not cover the grid (given per cell of a row that
        // uses colspan, for instance) would leave zero-width columns.
        if (count($widths) < $colCount || array_sum($widths) <= 0) {
            $share = (int) floor($contentTwips / $colCount);
            /** @var array<int, int> $cols */
            $cols = array_fill(0, $colCount, $share);
        } else {
            $widths = array_slice($widths + array_fill(0, $colCount, 0.0), 0, $colCount);
            $total = array_sum($widths);
            /** @var array<int, int> $cols */
            $cols = [];
            foreach ($widths as $w) {
                $cols[] = (int) floor(($w / $total) * $contentTwips);
            }
        }

        // Distribute rounding remainder onto the last column so the row
        // exactly fills the content area.
        $diff = $contentTwips - array_sum($cols);
        if ($diff !== 0) {
            $cols[$colCount - 1] += $diff;
        }

        return $cols;
    }

    /**
     * @param array<int, int> $colTwips
     * @param list<int<1, max>> $spans grid columns covered by each cell
     */
    private function renderTableRow(TableRow $row, array $colTwips, array $spans): string
    {
        $xml = '<w:tr>';

        if ($row->isHeader()) {
            $xml .= '<w:trPr><w:tblHeader/></w:trPr>';
        }

        $colIndex = 0;
        foreach (array_values($row->getCells()) as $i => $cell) {
            $columns = array_slice($colTwips, $colIndex, $spans[$i] ?? 1);
            $colIndex += count($columns);

            $xml .= $this->renderTableCell($cell, $row->isHeader(), array_sum($columns), count($columns));
        }

        $xml .= '</w:tr>';

        return $xml;
    }

    private function renderTableCell(TableCell $cell, bool $headerRow, int $cellWidthTwips, int $span): string
    {
        $xml = '<w:tc><w:tcPr>';

        if ($cellWidthTwips > 0) {
            $xml .= '<w:tcW w:w="' . $cellWidthTwips . '" w:type="dxa"/>';
        }

        if ($span > 1) {
            $xml .= '<w:gridSpan w:val="' . $span . '"/>';
        }

        $xml .= '</w:tcPr>';

        foreach ($cell->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $xml .= $this->renderParagraph($headerRow ? $this->boldParagraph($element) : $element);
                continue;
            }

            // Any other block element (Heading, Image, ListBlock, Blockquote,
            // CodeBlock, Bookmark, nested Table, PageBreak) is delegated to
            // the regular block dispatcher — every renderer in this class
            // emits OOXML that is valid inside a <w:tc>.
            $xml .= $this->renderBlock($element);
        }

        // The last block of a <w:tc> must be a <w:p>: Word reports the file
        // as corrupt for an empty cell and for one that ends with a nested
        // table.
        if (! str_ends_with($xml, '</w:p>') && ! str_ends_with($xml, '<w:p/>')) {
            $xml .= '<w:p/>';
        }

        $xml .= '</w:tc>';

        return $xml;
    }

    /**
     * The paragraph as a header row shows it: the same runs, in bold. A
     * copy, because the document being rendered is not ours to restyle.
     */
    private function boldParagraph(Paragraph $paragraph): Paragraph
    {
        $bold = new Paragraph($paragraph->getStyle());

        foreach ($paragraph->getRuns() as $run) {
            $style = $run->getStyle();

            $bold->addRun(new TextRun(
                $run->getText(),
                ($style === null ? TextStyle::make() : clone $style)->setBold(),
                $run->getLink(),
                $run->getFootnote(),
            ));
        }

        return $bold;
    }

    /* =============================================================
     | Section Properties, Styles, Numbering, Relationships
     |============================================================= */

    private function buildSectPr(): string
    {
        $refs = '';
        if ($this->headerRelId !== null) {
            $refs .= '<w:headerReference w:type="default" r:id="' . $this->headerRelId . '"/>';
        }
        if ($this->footerRelId !== null) {
            $refs .= '<w:footerReference w:type="default" r:id="' . $this->footerRelId . '"/>';
        }

        $cols = '';
        if ($this->columnCount > 1) {
            // Word expects column spacing in twips (1 pt = 20 twips).
            $space = (int) round($this->columnGapPt * 20);
            $cols = '<w:cols w:num="' . $this->columnCount . '" w:space="' . $space . '"/>';
        }

        $orient = $this->pageWidthTwips > $this->pageHeightTwips ? ' w:orient="landscape"' : '';
        $marginX = $this->marginTwips($this->pageWidthTwips);
        $marginY = $this->marginTwips($this->pageHeightTwips);
        $running = intdiv($marginY, 2);

        return '<w:sectPr>'
            . $refs
            . '<w:pgSz w:w="' . $this->pageWidthTwips . '" w:h="' . $this->pageHeightTwips . '"' . $orient . '/>'
            . '<w:pgMar w:top="' . $marginY . '" w:right="' . $marginX . '" w:bottom="' . $marginY . '" w:left="' . $marginX . '"'
            . ' w:header="' . $running . '" w:footer="' . $running . '" w:gutter="0"/>'
            . $cols
            . '</w:sectPr>';
    }

    /* =============================================================
     | Running header / footer (document-level, v1.0.0)
     |============================================================= */

    private function prepareRunningElements(DocumentInterface $document): void
    {
        if (! $document instanceof \Paperdoc\Document\Document) {
            return;
        }

        $header = $document->getHeader();
        $footer = $document->getFooter();

        if ($header !== null) {
            $this->headerXml = $this->buildRunningPartXml($header, 'hdr', $document->getTitle());
            $this->headerRelId = $this->registerRelationship(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships/header',
                'header1.xml',
            );
        }

        if ($footer !== null) {
            $this->footerXml = $this->buildRunningPartXml($footer, 'ftr', $document->getTitle());
            $this->footerRelId = $this->registerRelationship(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer',
                'footer1.xml',
            );
        }
    }

    /**
     * `{page}` / `{pages}` become native PAGE / NUMPAGES fields so
     * Word keeps them correct; the other placeholders are resolved at
     * generation time.
     */
    private function buildRunningPartXml(
        \Paperdoc\Document\Style\RunningElement $element,
        string $rootTag,
        string $title,
    ): string {
        $resolved = strtr($element->getTemplate(), [
            '{title}'    => $title,
            '{date}'     => date('Y-m-d'),
            '{datetime}' => date('Y-m-d H:i'),
        ]);

        $rPr = $this->renderRunProperties($element->getStyle());

        $runs = '';
        $tokens = preg_split('/(\{page\}|\{pages\})/', $resolved, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($tokens as $token) {
            if ($token === '{page}' || $token === '{pages}') {
                $instr = $token === '{page}' ? 'PAGE' : 'NUMPAGES';
                $runs .= '<w:r>' . $rPr . '<w:fldChar w:fldCharType="begin"/></w:r>'
                    . '<w:r>' . $rPr . '<w:instrText xml:space="preserve"> ' . $instr . ' </w:instrText></w:r>'
                    . '<w:r>' . $rPr . '<w:fldChar w:fldCharType="separate"/></w:r>'
                    . '<w:r>' . $rPr . '<w:t>1</w:t></w:r>'
                    . '<w:r>' . $rPr . '<w:fldChar w:fldCharType="end"/></w:r>';
            } else {
                $runs .= '<w:r>' . $rPr . $this->renderRunText($token, true) . '</w:r>';
            }
        }

        $jc = match ($element->getAlignment()->value) {
            'center'  => 'center',
            'right'   => 'right',
            'justify' => 'both',
            default   => 'left',
        };

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:' . $rootTag . ' xmlns:w="' . self::NS_W . '" xmlns:r="' . self::NS_R . '">'
            . '<w:p><w:pPr><w:jc w:val="' . $jc . '"/></w:pPr>' . $runs . '</w:p>'
            . '</w:' . $rootTag . '>';
    }

    private function buildStyles(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<w:styles xmlns:w="' . self::NS_W . '">';
        $xml .= '<w:docDefaults>'
              . '<w:rPrDefault><w:rPr>'
              . '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'
              . '<w:sz w:val="22"/><w:szCs w:val="22"/>'
              . '</w:rPr></w:rPrDefault>'
              . '<w:pPrDefault><w:pPr><w:spacing w:after="160" w:line="259" w:lineRule="auto"/></w:pPr></w:pPrDefault>'
              . '</w:docDefaults>';

        $xml .= '<w:style w:type="paragraph" w:default="1" w:styleId="Normal">'
              . '<w:name w:val="Normal"/><w:qFormat/>'
              . '</w:style>';

        $headings = [
            1 => ['size' => 32, 'color' => '2F5496'],
            2 => ['size' => 26, 'color' => '2F5496'],
            3 => ['size' => 24, 'color' => '1F3763'],
            4 => ['size' => 22, 'color' => '2F5496'],
            5 => ['size' => 22, 'color' => '2F5496'],
            6 => ['size' => 22, 'color' => '1F3763'],
        ];

        foreach ($headings as $level => $props) {
            $xml .= '<w:style w:type="paragraph" w:styleId="Heading' . $level . '">'
                  . '<w:name w:val="heading ' . $level . '"/>'
                  . '<w:basedOn w:val="Normal"/>'
                  . '<w:next w:val="Normal"/>'
                  . '<w:qFormat/>'
                  . '<w:pPr>'
                  . '<w:keepNext/><w:keepLines/>'
                  . '<w:spacing w:before="240" w:after="220"/>'
                  . '<w:outlineLvl w:val="' . ($level - 1) . '"/>'
                  . '</w:pPr>'
                  . '<w:rPr>'
                  . '<w:b/><w:bCs/>'
                  . '<w:color w:val="' . $props['color'] . '"/>'
                  . '<w:sz w:val="' . $props['size'] . '"/><w:szCs w:val="' . $props['size'] . '"/>'
                  . '</w:rPr>'
                  . '</w:style>';
        }

        $xml .= '<w:style w:type="paragraph" w:styleId="ListParagraph">'
              . '<w:name w:val="List Paragraph"/><w:basedOn w:val="Normal"/><w:qFormat/>'
              . '<w:pPr><w:ind w:left="720"/><w:contextualSpacing/></w:pPr>'
              . '</w:style>';

        $xml .= '<w:style w:type="paragraph" w:styleId="Quote">'
              . '<w:name w:val="Quote"/><w:basedOn w:val="Normal"/><w:qFormat/>'
              . '<w:pPr><w:spacing w:before="120" w:after="120"/><w:ind w:left="720"/></w:pPr>'
              . '<w:rPr><w:i/><w:iCs/><w:color w:val="404040"/></w:rPr>'
              . '</w:style>';

        $xml .= '<w:style w:type="paragraph" w:styleId="Code">'
              . '<w:name w:val="Code"/><w:basedOn w:val="Normal"/><w:qFormat/>'
              . '<w:pPr><w:shd w:val="clear" w:color="auto" w:fill="F3F4F6"/><w:spacing w:before="0" w:after="0"/></w:pPr>'
              . '<w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/><w:sz w:val="20"/></w:rPr>'
              . '</w:style>';

        $xml .= '<w:style w:type="character" w:styleId="Hyperlink">'
              . '<w:name w:val="Hyperlink"/>'
              . '<w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr>'
              . '</w:style>';

        $xml .= '</w:styles>';

        return $xml;
    }

    private function buildNumbering(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<w:numbering xmlns:w="' . self::NS_W . '">';

        // All the definitions come before the first <w:num>.
        $xml .= $this->buildAbstractNum(self::BULLET_ABSTRACT_ID, 'bullet');

        $lastAbstractId = max([self::FIRST_ORDERED_ABSTRACT_ID, ...array_column($this->lists, 'abstractId')]);

        for ($id = self::FIRST_ORDERED_ABSTRACT_ID; $id <= $lastAbstractId; $id++) {
            $xml .= $this->buildAbstractNum($id, 'decimal');
        }

        foreach ($this->lists as $i => $list) {
            $numId = $i + 1;
            $xml .= '<w:num w:numId="' . $numId . '">';
            $xml .= '<w:abstractNumId w:val="' . $list['abstractId'] . '"/>';

            // Always written, on the level the items sit at: numbering
            // instances that share an abstract definition and carry no
            // start override continue one another (the second list of a
            // document would begin at 4).
            if ($list['start'] !== null) {
                $xml .= '<w:lvlOverride w:ilvl="' . $list['level'] . '"><w:startOverride w:val="' . $list['start'] . '"/></w:lvlOverride>';
            }

            $xml .= '</w:num>';
        }

        $xml .= '</w:numbering>';

        return $xml;
    }

    private function buildAbstractNum(int $id, string $style): string
    {
        $xml = '<w:abstractNum w:abstractNumId="' . $id . '">';

        for ($level = 0; $level < 9; $level++) {
            $xml .= '<w:lvl w:ilvl="' . $level . '">';
            $xml .= '<w:start w:val="1"/>';

            if ($style === 'bullet') {
                $symbol = match ($level % 3) {
                    0 => '&#8226;',
                    1 => 'o',
                    default => '&#9642;',
                };
                $xml .= '<w:numFmt w:val="bullet"/>';
                $xml .= '<w:lvlText w:val="' . $symbol . '"/>';
            } else {
                $xml .= '<w:numFmt w:val="decimal"/>';
                $xml .= '<w:lvlText w:val="%' . ($level + 1) . '."/>';
            }

            $xml .= '<w:lvlJc w:val="left"/>';
            $xml .= '<w:pPr><w:ind w:left="' . (720 + $level * 360) . '" w:hanging="360"/></w:pPr>';
            $xml .= '</w:lvl>';
        }

        $xml .= '</w:abstractNum>';

        return $xml;
    }

    private function registerRelationship(string $type, string $target, ?string $targetMode = null): string
    {
        $relId = 'rId' . (++$this->relSeq);
        $entry = ['type' => $type, 'target' => $target];

        if ($targetMode !== null) {
            $entry['targetMode'] = $targetMode;
        }

        $this->relationships[$relId] = $entry;

        return $relId;
    }

    private function buildDocumentRels(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $xml .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $xml .= '<Relationship Id="rIdNumbering" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>';

        foreach ($this->relationships as $id => $rel) {
            $mode = isset($rel['targetMode'])
                ? ' TargetMode="' . $rel['targetMode'] . '"'
                : '';
            $xml .= '<Relationship Id="' . $id . '"'
                . ' Type="' . $rel['type'] . '"'
                . ' Target="' . $this->escapeXml($rel['target']) . '"'
                . $mode
                . '/>';
        }

        $xml .= '</Relationships>';

        return $xml;
    }

    /* =============================================================
     | Package metadata (Content Types, root rels, core / app props)
     |============================================================= */

    private function buildContentTypes(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $xml .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $xml .= '<Default Extension="xml" ContentType="application/xml"/>';

        $defaults = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'bmp'  => 'image/bmp',
            'ico'  => 'image/x-icon',
        ];
        $seen = [];

        foreach ($this->images as $image) {
            $ext = strtolower($image['extension']);
            if (isset($seen[$ext])) {
                continue;
            }
            $seen[$ext] = true;
            $mime = $defaults[$ext] ?? strtolower($image['mimeType']);
            $xml .= '<Default Extension="' . $ext . '" ContentType="' . $this->escapeXml($mime) . '"/>';
        }

        $xml .= '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>';
        $xml .= '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>';
        $xml .= '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>';

        if ($this->headerXml !== null) {
            $xml .= '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>';
        }
        if ($this->footerXml !== null) {
            $xml .= '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>';
        }
        $xml .= '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>';
        $xml .= '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        $xml .= '</Types>';

        return $xml;
    }

    private function buildRootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function buildCoreProps(DocumentInterface $document): string
    {
        $properties = $document instanceof Document ? $document->getProperties() : null;

        $title       = $this->escapeXml($document->getTitle());
        $author      = $this->escapeXml($properties instanceof Metadata && $properties->getAuthor() !== ''
            ? $properties->getAuthor()
            : Cast::asString($document->getMetadata()['author'] ?? null, 'Paperdoc'));
        $subject     = $this->escapeXml($properties?->getSubject() ?? '');
        $description = $this->escapeXml($properties?->getDescription() ?? '');
        $keywords    = $this->escapeXml($properties?->getKeywords() ?? '');
        $language    = $this->escapeXml($properties?->getLanguage() ?? '');

        $created  = ($properties?->getCreatedAt() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s\Z');
        $modified = ($properties?->getModifiedAt() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s\Z');

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . $title . '</dc:title>'
            . '<dc:creator>' . $author . '</dc:creator>'
            . '<cp:lastModifiedBy>' . $author . '</cp:lastModifiedBy>';

        if ($subject !== '') {
            $xml .= '<dc:subject>' . $subject . '</dc:subject>';
        }
        if ($description !== '') {
            $xml .= '<dc:description>' . $description . '</dc:description>';
        }
        if ($keywords !== '') {
            $xml .= '<cp:keywords>' . $keywords . '</cp:keywords>';
        }
        if ($language !== '') {
            $xml .= '<dc:language>' . $language . '</dc:language>';
        }

        $xml .= '<dcterms:created xsi:type="dcterms:W3CDTF">' . $created . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $modified . '</dcterms:modified>'
            . '</cp:coreProperties>';

        return $xml;
    }

    private function buildAppProps(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"'
            . ' xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>Paperdoc</Application>'
            . '</Properties>';
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    private function extensionForMime(string $mime): string
    {
        return match (strtolower($mime)) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
            'image/bmp', 'image/x-ms-bmp' => 'bmp',
            'image/tiff' => 'tiff',
            'image/svg+xml' => 'svg',
            'image/avif' => 'avif',
            'image/vnd.microsoft.icon', 'image/x-icon' => 'ico',
            default      => 'png',
        };
    }

    private function escapeXml(string $text): string
    {
        return Xml::escape($text);
    }
}
