<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\{DocumentElementInterface, DocumentInterface};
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
use Paperdoc\Document\Style\{PageSetup, RunningElement, TextStyle, Watermark};
use Paperdoc\Document\TableOfContents;
use Paperdoc\Enum\{Alignment, VerticalAlignment};
use Paperdoc\Support\{Cast, Color, ImageSource};
use Paperdoc\Support\Pdf\PdfEngine;
use Paperdoc\Support\Text\Bidi;
use Paperdoc\Support\TocResolver;

/**
 * Renderer PDF natif sans aucune dépendance tierce.
 *
 * Utilise le PdfEngine interne pour générer des fichiers PDF 1.4 valides
 * incluant les éléments du modèle core v0.4.0 : titres typés, listes
 * ordonnées/à puces (nested), blockquotes, code blocks, tables et images.
 * Les hyperliens sont rendus avec un style visuel (souligné bleu) et
 * une annotation cliquable.
 *
 * Inline text goes through two paths. A paragraph made of one plain run is
 * handed to PdfEngine::writeWrappedText(). Anything richer (several runs,
 * line breaks, footnotes) is composed here: runs are cut into pieces (words
 * and spaces, each with its style), pieces fill lines, and every line is
 * drawn on a single baseline ({@see composeLines()}, {@see drawLine()}).
 *
 * @phpstan-type InlineStyle array{font: string, size: float, rgb: array{float, float, float}, underline: bool, strikethrough: bool, highlight: ?string, spacing: float, link: ?TextLink}
 * @phpstan-type InlineNote array{num: int, text: string}
 * @phpstan-type InlinePiece array{text: string, width: float, style: InlineStyle, note: ?InlineNote}
 * @phpstan-type InlineLine array{pieces: list<InlinePiece>, width: float, size: float, ascent: float, descent: float, last: bool, rtl: ?bool}
 * @phpstan-type InlineSegment array{text: string, width: float, style: InlineStyle, gap: float, rtl: ?bool}
 * @phpstan-type CellImage array{bytes: string, alt: string, width: float, height: float}
 * @phpstan-type CellLine array{segments: list<InlineSegment>, size: float, notes: list<InlineNote>}
 * @phpstan-type CellContent array{lines: list<CellLine>, images: list<CellImage>}
 * @phpstan-type TableSlot array{cell: ?TableCell, from: int, to: int, rows: int}
 * @phpstan-type TableSpan array{from: int, to: int, until: int}
 * @phpstan-type TableGrid array{columns: list<int>, reach: int, widest: int, isIndexed: bool}
 * @phpstan-type TableBox array{x: float, width: float, rows: int, content: CellContent}
 * @phpstan-type TableLine array{boxes: list<TableBox>, header: bool}
 * @phpstan-type TableLook array{padding: float, borderWidth: float, borderColor: ?string, headerBg: ?string, minHeight: float}
 */
class PdfRenderer extends AbstractRenderer
{
    private PdfEngine $engine;

    /** @var array<string, array{string, int}> alias => [chemin, index dans la collection] */
    private array $embeddedFonts = [];

    /**
     * Footnotes of the page being written. They are printed at the bottom
     * of the column that refers to them: the other columns of the page may
     * already be full. Keyed by the x position of the column.
     *
     * @var array<string, array{x: float, width: float, height: float, notes: list<InlineNote>}>
     */
    private array $footnoteBands = [];

    /**
     * Footnotes of text zones the body left no room for. A zone is placed
     * regardless of the text already written: its notes go on the next page.
     *
     * @var list<InlineNote>
     */
    private array $postponedNotes = [];

    private int $footnoteCounter = 0;

    /**
     * Document-level header/footer fallback. The header/footer
     * actually rendered on each page is the section's
     * resolveHeader/Footer() applied to these (so a section's
     * setHeader/setFooter/hideHeader/hideFooter overrides take
     * precedence — see Section v0.8.0).
     */
    private ?RunningElement $documentHeader = null;
    private ?RunningElement $documentFooter = null;
    private string $documentTitle = '';
    private int $totalPages = 1;
    private ?Section $currentSection = null;

    /**
     * Effective line height (in points) of the last drawn line on the
     * current page — used to compute how much extra vertical space to
     * reserve when a new paragraph uses a noticeably bigger font, so
     * the top of the new glyphs doesn't collide with the previous
     * baseline. Zero means "first block on the page, no reservation
     * needed". Reset on every newPage().
     */
    private float $lastBlockLineHeight = 0.0;

    /**
     * How far the glyphs of the last line written by {@see writeInline()}
     * reach below its baseline.
     */
    private float $lastLineDescent = 0.0;

    private ?TocResolver $tocResolver = null;
    private ?Watermark $watermark = null;

    public function getFormat(): string { return 'pdf'; }

    public function render(DocumentInterface $document): string
    {
        $this->totalPages = $this->countDeclaredPages($document);

        $this->layout($document);

        // The total is printed from the first page on, but it is only known
        // once the last one is laid out. Running elements sit in the page
        // margins and never move the body, so a second pass has the same
        // number of pages as the first.
        $pageCount = $this->countLaidOutPages();

        if ($pageCount !== $this->totalPages && $this->printsTotalPages($document)) {
            $this->totalPages = $pageCount;
            $this->layout($document);
        }

        $pdf = $this->engine->output();

        $this->engine->setOnNewPage(null);
        $this->engine->setBeforeFlushPage(null);

        return $pdf;
    }

    /**
     * Rend une police disponible sous $alias, à employer comme famille de
     * police dans un TextStyle. Sans cela le rendu PDF est borné aux 14
     * polices standard, donc au latin-1 : cyrillique, grec, arabe, hébreu
     * et CJK y deviennent « ? ».
     *
     * Accepte .ttf, .otf (contours CFF) et .ttc — pour une collection,
     * $fontIndex désigne la police voulue.
     *
     * La bibliothèque ne livre aucune donnée de police ; l'appelant
     * fournit le fichier et répond de sa licence d'incorporation.
     */
    public function registerTrueTypeFont(string $alias, string $filename, int $fontIndex = 0): void
    {
        $this->embeddedFonts[$alias] = [$filename, $fontIndex];
    }

    /**
     * getPdfFontName() ramène toute famille inconnue à Helvetica, ce qui
     * effacerait l'alias d'une police embarquée. On garde donc la famille
     * telle quelle quand elle en désigne une.
     */
    private function resolveFontName(?TextStyle $style): string
    {
        if ($style === null) {
            return 'Helvetica';
        }

        $family = $style->getFontFamily();

        if ($family !== '' && isset($this->embeddedFonts[$family])) {
            return $family;
        }

        return $style->getPdfFontName();
    }

    /**
     * Lays the whole document out on a new engine.
     */
    private function layout(DocumentInterface $document): void
    {
        $this->engine = new PdfEngine();

        foreach ($this->embeddedFonts as $alias => [$fontPath, $fontIndex]) {
            $this->engine->registerTrueTypeFont($alias, $fontPath, $fontIndex);
        }

        $this->engine->setTitle($document->getTitle());
        $this->documentTitle = $document->getTitle();
        $this->lastBlockLineHeight = 0.0;
        $this->tocResolver = new TocResolver($document);
        $this->footnoteBands = [];
        $this->postponedNotes = [];
        $this->footnoteCounter = 0;

        $author = null;
        $this->documentHeader = null;
        $this->documentFooter = null;

        $this->watermark = null;

        if ($document instanceof Document) {
            $properties = $document->getProperties();
            $author = $properties?->getAuthor();
            $this->documentHeader = $document->getHeader();
            $this->documentFooter = $document->getFooter();
            $this->watermark = $document->getWatermark();
            $this->engine->setProtection($document->getProtection());

            // Full typed metadata → PDF /Info dictionary (v1.0.0).
            if ($properties !== null) {
                $this->engine->setAuthor($properties->getAuthor());
                $this->engine->setSubject($properties->getSubject());
                $this->engine->setKeywords($properties->getKeywords());
                $this->engine->setCreationDate($properties->getCreatedAt());
                $this->engine->setModificationDate($properties->getModifiedAt());
            }
        }

        $this->engine->setCreator($author !== null && $author !== ''
            ? $author
            : Cast::asString($document->getMetadata()['creator'] ?? null, 'Paperdoc'));

        // Single source of truth for "what every brand-new physical page
        // must receive before any body content lands on it". Branched on
        // the engine so a mid-paragraph overflow page (writeWrappedText
        // → newPage), or any auto-pagination from tables / images /
        // rules, repaints background + header + footer just like the
        // explicit section break paths do. Without this hook those
        // continuation pages came out blank-chromed (bug fixed in
        // v0.8.3).
        $this->engine->setOnNewPage(function (): void {
            $this->paintPageChrome();
        });
        $this->engine->setBeforeFlushPage(function (): void {
            $this->paintPageFootnotes();
        });

        $isFirst = true;

        foreach ($document->getSections() as $section) {
            $this->currentSection = $section;

            if (! $isFirst) {
                // The hook will paint chrome for the new section's page.
                $this->engine->newPage();
            } else {
                // The very first page was created by the engine
                // constructor BEFORE we registered the hook, so paint
                // its chrome explicitly here.
                $this->paintPageChrome();
            }

            $firstPage = $this->engine->getCurrentPageNumber();
            $this->writeSection($section, $document);
            $isFirst = false;

            // A section that drew nothing still owns the page it was given.
            if ($this->engine->getCurrentPageNumber() === $firstPage) {
                $this->keepBlankPage();
            }
        }

        // The notes still waiting for a next page.
        while ($this->postponedNotes !== []) {
            $this->engine->newPage();
        }

        // A PDF without any page is rejected by viewers.
        if ($isFirst) {
            $this->keepBlankPage();
        }

        $this->currentSection = null;
    }

    /**
     * The engine only emits a page something was drawn on. Leaves an empty
     * graphics state on a blank one that must be part of the document.
     */
    private function keepBlankPage(): void
    {
        if ($this->engine->getPageContentLength() === 0) {
            $this->engine->wrapPageContentSince(0);
        }
    }

    /**
     * Compte les pages "déclarées" : sections + PageBreaks explicites.
     * Première estimation de {pages}, exacte tant que rien ne déborde ;
     * {@see render()} la compare au nombre de pages réellement produites.
     */
    private function countDeclaredPages(DocumentInterface $document): int
    {
        $total = 0;

        foreach ($document->getSections() as $section) {
            $total++;
            foreach ($section->getElements() as $element) {
                if ($element instanceof PageBreak) {
                    $total++;
                }
            }
        }

        return max(1, $total);
    }

    /**
     * Number of pages output() will emit. A page left blank by a trailing
     * PageBreak is not one of them.
     */
    private function countLaidOutPages(): int
    {
        $current = $this->engine->getCurrentPageNumber();

        return $this->engine->getPageContentLength() > 0 ? $current : max(1, $current - 1);
    }

    private function printsTotalPages(DocumentInterface $document): bool
    {
        foreach ($document->getSections() as $section) {
            $running = [
                $section->resolveHeader($this->documentHeader),
                $section->resolveFooter($this->documentFooter),
            ];

            foreach ($running as $element) {
                if ($element !== null && str_contains($element->getTemplate(), '{pages}')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Re-paints every "per-page" element on the page the engine just
     * opened: geometry + background + header/footer. Called exactly
     * once per physical page — either explicitly for the very first
     * page of the document, or implicitly via the {@see PdfEngine}
     * onNewPage hook for every subsequent page (whether the break was
     * caused by an explicit `PageBreak`, a new section, or an
     * automatic overflow from a long paragraph / table / image).
     *
     * Order matters: geometry first (so width/height/margins are
     * already correct), then the background fill (so it lands at the
     * head of the content stream and is overdrawn by everything that
     * follows), then header/footer (so they sit on top of the
     * background but below the body).
     *
     * Also resets the trailing-line metric so the first paragraph of
     * the new page can compute its ascent reservation against an empty
     * baseline.
     */
    private function paintPageChrome(): void
    {
        $this->applyPageSetup($this->currentSection?->getPageSetup());

        if ($this->watermark !== null) {
            $this->engine->drawWatermarkText(
                $this->watermark->getText(),
                TextStyle::make()->setFontFamily($this->watermark->getFontFamily())->setBold()->getPdfFontName(),
                $this->watermark->getFontSize(),
                $this->watermark->getColor(),
                $this->watermark->getOpacity(),
                $this->watermark->getAngle(),
            );
        }

        $this->drawHeaderFooter();
        $this->lastBlockLineHeight = 0.0;

        while ($this->postponedNotes !== [] && is_finite($this->footnoteReservation([$this->postponedNotes[0]]))) {
            $this->addFootnotes([array_shift($this->postponedNotes)]);
            // Even if nothing else is written on the page.
            $this->keepBlankPage();
        }
    }

    /**
     * Applique la configuration de page (taille, marges, fonds) à la
     * page courante du PdfEngine.
     *
     * Convention `null` (héritée — section sans `PageSetup`) : on ne
     * réinitialise NI la géométrie NI le fond. La page conserve donc
     * la géométrie courante du moteur et reste sur son fond par défaut
     * (transparent / blanc). Le header/footer, lui, est traité
     * séparément dans {@see paintPageChrome()} et reste appliqué même
     * sans `PageSetup`.
     *
     * Cette méthode est volontairement bas-niveau ; les appelants
     * devraient passer par {@see paintPageChrome()} pour bénéficier de
     * l'ordre correct (geometry → background → header/footer → body).
     */
    private function applyPageSetup(?PageSetup $setup): void
    {
        if ($setup === null) {
            return;
        }

        $this->engine->setPageGeometry(
            width:        $setup->getWidth(),
            height:       $setup->getHeight(),
            marginTop:    $setup->getPaddingTop(),
            marginRight:  $setup->getPaddingRight(),
            marginBottom: $setup->getPaddingBottom(),
            marginLeft:   $setup->getPaddingLeft(),
        );
        $this->engine->setColumns($setup->getColumnCount(), $setup->getColumnGap());

        $bgColor = $this->fillColor($setup->getBackgroundColor());
        if ($bgColor !== null) {
            $this->engine->drawPageBackgroundColor($bgColor);
        }

        $bgImage = $setup->getBackgroundImage();
        if ($bgImage !== null) {
            // Painted on every page: the engine reads a file once, and
            // recognises it by its path from then on.
            $data = $bgImage->getData() ?? '';
            $data !== ''
                ? $this->engine->drawPageBackgroundImageData($data, $setup->getBackgroundSize())
                : $this->engine->drawPageBackgroundImage($bgImage->getSrc(), $setup->getBackgroundSize());
        }
    }

    private function writeSection(Section $section, DocumentInterface $document): void
    {
        $verticalAlignment = $section->getVerticalAlignment();

        // Top-aligned (default) — render straight to the page, no
        // measurement pass needed.
        if ($verticalAlignment === VerticalAlignment::TOP) {
            foreach ($section->getElements() as $element) {
                $this->writeBlock($element, $document, 0);
            }
            // Footnotes are painted per-page via beforeFlushPage.
            return;
        }

        // CENTER / BOTTOM — capture a "before" anchor, render the
        // section, then post-wrap that slice in a `q ... cm ... Q`
        // graphics state to vertically translate it. We only honour the
        // requested alignment when the section fits in the current page
        // (no auto-paginated overflow) — otherwise the cm transform
        // would silently shift content meant for a SECOND page.
        $beforeOffset = $this->engine->getPageContentLength();
        $beforePage   = $this->engine->getCurrentPageNumber();
        $startCursorY = $this->engine->getCursorY();
        $marks        = $this->engine->getMarkState();

        foreach ($section->getElements() as $element) {
            $this->writeBlock($element, $document, 0);
        }

        $afterPage  = $this->engine->getCurrentPageNumber();
        if ($afterPage !== $beforePage) {
            // Section overflowed onto another page during rendering. We
            // can't safely apply CTM translation across pages, so leave
            // the content top-aligned and bail out silently.
            return;
        }

        $endCursorY    = $this->engine->getCursorY();
        $contentHeight = max(0.0, $startCursorY - $endCursorY);

        $setup            = $section->getPageSetup();
        $contentAreaTopY  = $startCursorY;
        // When the section has no PageSetup, fall back to the
        // engine's actual bottom margin (since v0.8.2). The previous
        // 40.0 fallback was incorrect for any non-default gutter.
        $contentAreaBottomY = $setup !== null
            ? $setup->getPaddingBottom()
            : $this->engine->getBottomMargin();
        $contentAreaBottomY += $this->engine->getReservedBottom();
        $available = max(0.0, $contentAreaTopY - $contentAreaBottomY);
        $slack     = $available - $contentHeight;

        if ($slack <= 0.5) {
            return; // Content already fills the area; nothing to centre.
        }

        $dy = $verticalAlignment === VerticalAlignment::CENTER
            ? -($slack / 2.0)
            : -$slack;

        if (abs($dy) < 0.5) {
            return;
        }

        $this->engine->wrapPageContentSince(
            offset: $beforeOffset,
            prefix: sprintf('1 0 0 1 0 %.2F cm', $dy),
        );
        $this->engine->translateSince($marks, $dy);
    }

    /* =============================================================
     | Header / Footer
     |============================================================= */

    /**
     * Resolves and draws the running elements for the current page,
     * taking into account any per-section override / hide flag set
     * via {@see Section::setHeader()}/{@see Section::hideFooter()} etc.
     */
    private function drawHeaderFooter(): void
    {
        $header = $this->currentSection !== null
            ? $this->currentSection->resolveHeader($this->documentHeader)
            : $this->documentHeader;

        $footer = $this->currentSection !== null
            ? $this->currentSection->resolveFooter($this->documentFooter)
            : $this->documentFooter;

        if ($header !== null) {
            $this->drawRunningElement($header, true);
        }

        if ($footer !== null) {
            $this->drawRunningElement($footer, false);
        }
    }

    private function drawRunningElement(RunningElement $element, bool $isHeader): void
    {
        $text = $element->resolve(
            $this->engine->getCurrentPageNumber(),
            $this->totalPages,
            $this->documentTitle,
        );

        if ($text === '') {
            return;
        }

        $style    = $element->getStyle();
        $fontName = $this->resolveFontName($style);
        $fontSize = $style->getFontSize();
        [$r, $g, $b] = $style->getColorRgb();

        // Drawn within the page padding area, with a small inner margin
        // so it doesn't kiss the page edge.
        $sideMargin   = 24.0;
        $verticalGap  = 12.0;
        $pageWidth    = $this->engine->getPageWidth();
        $pageHeight   = $this->engine->getPageHeight();
        $textWidth    = $this->engine->measureTextWidth($text, $fontName, $fontSize);
        $available    = max(1.0, $pageWidth - 2 * $sideMargin);

        $x = match ($element->getAlignment()) {
            Alignment::CENTER => ($pageWidth - $textWidth) / 2,
            Alignment::RIGHT  => $pageWidth - $sideMargin - $textWidth,
            default           => $sideMargin,
        };

        // Ensure x stays within page bounds (handles oversized text gracefully).
        $x = max($sideMargin, min($x, $pageWidth - $sideMargin - 1));

        // Top-left coordinate (we use the engine's top-left helper to convert).
        $yTopLeft = $isHeader
            ? $verticalGap
            : $pageHeight - $verticalGap - $element->getHeight();

        $this->engine->writeWrappedTextAt(
            text:     $text,
            fontName: $fontName,
            fontSize: $fontSize,
            x:        $x,
            yTopLeft: $yTopLeft,
            maxWidth: $available,
            r:        $r,
            g:        $g,
            b:        $b,
            lineSpacing: 1.15,
            maxHeight: $element->getHeight(),
            ellipsis: true,
        );
    }

    private function writeBlock(DocumentElementInterface $element, DocumentInterface $document, float $indent): void
    {
        match (true) {
            $element instanceof Heading        => $this->writeHeading($element, $document, $indent),
            $element instanceof Paragraph      => $this->writeParagraph($element, $document, $indent),
            $element instanceof ListBlock      => $this->writeList($element, $document, 0, $indent),
            $element instanceof Blockquote     => $this->writeBlockquote($element, $document, $indent),
            $element instanceof CodeBlock      => $this->writeCodeBlock($element, $document, $indent),
            $element instanceof Bookmark       => $this->engine->registerAnchor($element->getId()),
            $element instanceof Table          => $this->writeTable($element, $document),
            $element instanceof Image          => $this->writeImage($element, $document),
            $element instanceof TextZone       => $this->writeTextZone($element, $document),
            $element instanceof HorizontalRule => $this->writeHorizontalRule($element, $document),
            $element instanceof TableOfContents => $this->writeTableOfContents($element, $document),
            $element instanceof PageBreak      => $this->handlePageBreak(),
            default                            => null,
        };

        // Non-paragraph blocks (heading, image, table, list, …) reset
        // the trailing line metric — paragraphs handle the bookkeeping
        // themselves inside writeParagraph(), and the next text block
        // doesn't need ascent reservation against a non-text or
        // already-spaced block (writeHeading bakes its own clearance).
        //
        // HorizontalRule is exempt (v0.8.1): writeHorizontalRule sets
        // lastBlockLineHeight = marginBottom so a following paragraph
        // with a much larger ascender (e.g. a 28pt title after a 6pt
        // marginBottom rule) gets the right ascent reservation rather
        // than punching through the rule.
        if (! ($element instanceof Paragraph) && ! ($element instanceof HorizontalRule)) {
            $this->lastBlockLineHeight = 0.0;
        }
    }

    private function handlePageBreak(): void
    {
        // The engine's onNewPage hook (set in layout()) calls
        // paintPageChrome(), which already replays geometry +
        // background + header/footer AND resets lastBlockLineHeight.
        // So an explicit PageBreak now reduces to a single newPage() —
        // once the page it closes is certain to be kept, even blank.
        $this->keepBlankPage();
        $this->engine->newPage();
    }

    /**
     * Reserves enough vertical space before drawing a new block so the
     * top of its first glyphs (ascender) doesn't collide with the
     * previous baseline. Returns the actual amount of `spaceBefore` to
     * apply (= max of the user-requested spaceBefore and the geometric
     * minimum). When this is the first block on a page, the engine's
     * cursor already sits at the ideal first-baseline position so we
     * just honour the user's spaceBefore as-is.
     *
     * Computation:
     *  - top of new glyphs (in PDF coords) = cursorY + ascender_pt
     *  - previous baseline                 = cursorY + lastBlockLineHeight
     *  - overlap if `ascender_pt > lastBlockLineHeight`
     *  - reservation = max(0, ascender_pt - lastBlockLineHeight)
     */
    private function reserveAscentFor(float $ascentPt, float $userSpaceBefore): float
    {
        if ($this->lastBlockLineHeight <= 0.0) {
            return $userSpaceBefore;
        }

        return max($userSpaceBefore, $ascentPt - $this->lastBlockLineHeight);
    }

    /* =============================================================
     | Headings
     |============================================================= */

    private function writeHeading(Heading $heading, DocumentInterface $document, float $indent): void
    {
        $level = max(1, min(6, $heading->getLevel()));
        $size = match ($level) {
            1 => 24.0,
            2 => 20.0,
            3 => 16.0,
            4 => 14.0,
            5 => 13.0,
            default => 12.0,
        };

        // Visible top-of-glyph sits ~80% of font size ABOVE the baseline (cursor).
        // We compensate so the requested gap is what actually appears on the page,
        // otherwise the heading visually overlaps the previous block (table, image…).
        $ascent      = $size * 0.8;
        $spaceBefore = match ($level) {
            1 => 18.0,
            2 => 14.0,
            3 => 12.0,
            default => 10.0,
        };
        $spaceAfter  = match ($level) {
            1 => 10.0,
            2 => 8.0,
            default => 6.0,
        };

        $runs = [];

        foreach ($heading->getRuns() as $run) {
            $style = $run->getStyle() ?? $document->getDefaultTextStyle();
            $runs[] = $this->restyle($run, (clone $style)
                ->setFontSize($size)
                ->setColor($style->getColor() === '#000000' ? '#1F3763' : $style->getColor())
                ->setBold());
        }

        $gap = $this->fitHeadingGap($spaceBefore + $ascent, $size * 1.15, $runs, $document, $indent);

        $this->openHeading(
            $level,
            $heading->getPlainText(),
            $this->tocResolver?->anchorFor($heading) ?? ($heading->hasId() ? $heading->getId() : ''),
            $gap + $size * 1.15,
            $runs,
        );

        $this->engine->moveCursorY(-$gap);
        $this->writeInline($runs, $document, 1.15, $indent);
        $this->engine->moveCursorY(-$spaceAfter);
    }

    /**
     * Same as {@see openHeading()} for a paragraph with a heading level. The
     * resolver decides which ones are headings: not a blank one.
     *
     * @param list<TextRun> $runs
     */
    private function openHeadingParagraph(Paragraph $paragraph, float $height, array $runs): void
    {
        $level  = $paragraph->getStyle()?->getHeadingLevel();
        $anchor = $this->tocResolver?->anchorFor($paragraph) ?? '';

        if ($level !== null && $anchor !== '') {
            $this->openHeading($level, $paragraph->getPlainText(), $anchor, $height, $runs);
        }
    }

    /**
     * Records the outline entry and the named destination of a heading
     * about to be written — BEFORE the cursor moves, so the viewport target
     * includes its breathing space, but once it is certain that the page
     * the heading is printed on is the current one.
     *
     * @param float         $height from the cursor to the bottom of the first line
     * @param list<TextRun> $runs
     */
    private function openHeading(int $level, string $text, string $anchor, float $height, array $runs): void
    {
        $this->makeRoom($height, $this->notesOfRuns($runs));

        $anchorY = min($this->engine->getPageHeight(), $this->engine->getCursorY() + 4.0);
        $this->engine->addOutlineEntry($level, $text, $anchorY);

        if ($anchor !== '') {
            $this->engine->registerAnchor($anchor, $anchorY);
        }
    }

    /**
     * The gap above a heading, reduced on a page too small for both: the
     * whole of it would push the heading of a label to a next page that has
     * no more room.
     *
     * @param list<TextRun> $runs
     */
    private function fitHeadingGap(float $gap, float $lineHeight, array $runs, DocumentInterface $document, float $indent): float
    {
        $room = $this->bodyHeight();

        if ($gap * 4.0 <= $room || $runs === []) {
            return $gap;
        }

        $notes = $this->notesOfRuns($runs);
        $room -= $notes !== [] ? min($this->footnotesHeight($notes, $this->engine->getColumnWidth()), $this->footnoteLimit()) : 0.0;

        $firstNote = $this->footnoteCounter;
        $width     = max(1.0, $this->engine->getColumnWidth() - $this->capIndent($indent));
        $lines     = $this->composeLines($runs, $document, $width);
        $ascent    = $lines->current()['ascent'];
        $height    = iterator_count($lines) * $lineHeight;
        $this->footnoteCounter = $firstNote;

        if ($gap + $height <= $room) {
            return $gap;
        }

        // Rounding must not push the last line to the next page.
        $gap = min($gap, $room - ($height < $room ? $height : $lineHeight) - 0.01);

        // Nothing to be separated from at the top of a page: the glyphs
        // only have to be on it, and what follows may fit too.
        if ($this->isAtPageTop()) {
            $gap = min($gap, $ascent - $this->engine->getTopMargin());
        }

        return max(0.0, $gap);
    }

    /**
     * Notes of runs that are not numbered yet, to measure them.
     *
     * @param  list<TextRun> $runs
     * @return list<InlineNote>
     */
    private function notesOfRuns(array $runs): array
    {
        $notes = [];

        foreach ($runs as $run) {
            if ($run->getFootnote() !== null) {
                $notes[] = ['num' => 0, 'text' => $run->getFootnote()->getText()];
            }
        }

        return $notes;
    }

    /* =============================================================
     | Paragraph
     |============================================================= */

    private function writeParagraph(Paragraph $paragraph, DocumentInterface $document, float $indent): void
    {
        $paraStyle = $paragraph->getStyle();
        $headingLevel = $paraStyle?->getHeadingLevel();
        $lineSpacing = $paraStyle?->getLineSpacing() ?? 1.15;
        $spaceBefore = $paraStyle?->getSpaceBefore() ?? 0;
        $spaceAfter  = $paraStyle?->getSpaceAfter() ?? 6;
        // ParagraphStyle::alignment is propagated all the way to the
        // PDF engine so left/center/right/justify work for top-level
        // paragraphs (not only inside a TextZone).
        $align       = $paraStyle?->getAlignment()->value ?? 'left';
        // First-line indent (since v0.8.0). Only applied to the very
        // first run of the paragraph so a multi-run paragraph keeps a
        // single visual indent (typical use: italic first word, then
        // body text — they should share one indent, not two).
        $firstLineIndent = $paraStyle?->getFirstLineIndent() ?? 0.0;

        $headingFont = null;

        if ($headingLevel !== null) {
            $headingFont = match ($headingLevel) {
                1 => 24.0,
                2 => 20.0,
                3 => 16.0,
                default => 14.0,
            };
            // Match writeHeading() so legacy "Paragraph + headingLevel" paragraphs
            // get the same visual top-of-glyph clearance as native Heading elements.
            $spaceBefore = max($spaceBefore, 12.0) + $headingFont * 0.8;
            $spaceAfter  = max($spaceAfter, 8.0);
        }

        $runs = [];

        foreach ($paragraph->getRuns() as $run) {
            $runs[] = $headingFont !== null && $run->getStyle() === null
                ? $this->restyle($run, TextStyle::make()->setFontSize($headingFont)->setBold())
                : $run;
        }

        if ($headingLevel !== null) {
            $spaceBefore = $this->fitHeadingGap($spaceBefore, $headingFont * $lineSpacing, $runs, $document, $indent);
            $this->openHeadingParagraph($paragraph, $spaceBefore + $headingFont * $lineSpacing, $runs);
        }

        // Reserve enough vertical space so the new paragraph's ascender
        // doesn't overlap the previous paragraph's baseline (otherwise a
        // small "eyebrow" line followed by a 28pt title would visibly
        // collide on the eyebrow's baseline). See reserveAscentFor().
        $lastLineHeight = $this->writeInline($runs, $document, $lineSpacing, $indent, $align, $firstLineIndent, $spaceBefore);

        // Track the trailing line height so the next block can compute
        // its own ascent reservation (only meaningful if the paragraph
        // actually rendered something — empty paragraphs leave the
        // previous trailing metric unchanged).
        if ($runs !== []) {
            $this->lastBlockLineHeight = $lastLineHeight;
        }

        if ($spaceAfter > 0) {
            $this->engine->moveCursorY(-$spaceAfter);
        }
    }

    /* =============================================================
     | Inline text
     |============================================================= */

    /**
     * Writes the runs of one paragraph from the cursor down, moving on to
     * the next column or page as needed.
     *
     * @param list<TextRun> $runs
     * @param float         $firstLineIndent shift of the first line; negative for a hanging indent
     * @param float|null    $spaceBefore     gap above the first line, widened when its glyphs would
     *                                       reach the previous baseline; null when the caller has
     *                                       already placed the cursor
     * @return float height of the last line
     */
    private function writeInline(
        array $runs,
        DocumentInterface $document,
        float $lineSpacing,
        float $indent = 0.0,
        string $align = 'left',
        float $firstLineIndent = 0.0,
        ?float $spaceBefore = null,
    ): float {
        $this->restoreFootnoteBand();

        $indent = $this->capIndent($indent);

        // The engine knows one reservation for the whole page: with notes in a
        // multi-column flow, each line has to be placed from here. So it has
        // when notes wait for the next page.
        $enginePaginates = $this->postponedNotes === []
            && ($this->footnoteBands === [] || $this->engine->getColumnCount() === 1);

        if ($enginePaginates && count($runs) === 1 && $this->isPlainRun($runs[0], $document)
            // It would look for a page with room for the line, and leave a
            // blank one behind where there is none.
            && ($runs[0]->getStyle() ?? $document->getDefaultTextStyle())->getFontSize() * $lineSpacing <= $this->bodyHeight()) {
            return $this->writePlainRun($runs[0], $document, $lineSpacing, $indent, $align, $firstLineIndent, $spaceBefore);
        }

        $width = max(1.0, $this->engine->getColumnWidth() - $indent);
        $lines = $this->composeLines($runs, $document, $width, $firstLineIndent);

        if ($spaceBefore !== null) {
            $gap = $this->reserveAscentFor($lines->valid() ? $lines->current()['ascent'] : 0.0, $spaceBefore);
            $this->engine->moveCursorY(-max(0.0, $gap));
        }

        $previous = null;
        $height   = 0.0;

        // Not a foreach: a paragraph without runs has no line, and an
        // exhausted generator cannot be traversed.
        for (; $lines->valid(); $lines->next()) {
            $line = $lines->current();

            // A line set in a bigger font than the one above needs more
            // room than the height of that one leaves.
            if ($previous !== null && $line['size'] > $previous['size']) {
                $this->engine->moveCursorY(-max(0.0, $line['ascent'] + $previous['descent'] - $height));
            }

            $height = $line['size'] * $lineSpacing;
            $notes  = $this->notesOf($line);
            $this->makeRoom($height, $notes);
            $this->addFootnotes($notes);

            $shift = $previous === null ? $firstLineIndent : 0.0;
            $this->drawLine(
                $line,
                $this->engine->getColumnOriginX() + $indent + $shift,
                $this->engine->getCursorY(),
                $width - $shift,
                $align,
            );
            $this->engine->moveCursorY(-$height);
            $previous = $line;
            $this->lastLineDescent = $line['descent'];
        }

        return $height;
    }

    /**
     * An indentation leaves a third of the column to the text, however deep
     * the lists are nested: past the column, there would be nothing to wrap
     * in and the text would be drawn off the page.
     */
    private function capIndent(float $indent): float
    {
        return max(0.0, min($indent, $this->engine->getColumnWidth() * 2.0 / 3.0));
    }

    /**
     * Whether the engine can wrap and write the run on its own.
     */
    private function isPlainRun(TextRun $run, DocumentInterface $document): bool
    {
        if ($run->getFootnote() !== null) {
            return false;
        }

        // The engine drops the spaces a text starts with, which may be an
        // indentation: see tokenizeRuns().
        $text = $run->getText();

        return ! str_starts_with($text, '  ') && ! str_starts_with($text, "\t")
            && ! (str_starts_with($text, ' ') && $this->isMonospaced($this->resolveFontName($run->getStyle() ?? $document->getDefaultTextStyle())));
    }

    private function writePlainRun(
        TextRun $run,
        DocumentInterface $document,
        float $lineSpacing,
        float $indent,
        string $align,
        float $firstLineIndent,
        ?float $spaceBefore,
    ): float {
        $style   = $this->inlineStyle($run->getStyle() ?? $document->getDefaultTextStyle(), $run->getLink());
        $metrics = $this->engine->getFontMetrics($style['font']);

        $this->lastLineDescent = -$metrics['descender'] * $style['size'] / 1000.0;

        if ($spaceBefore !== null) {
            $ascent = $metrics['ascender'] * $style['size'] / 1000.0;
            $this->engine->moveCursorY(-max(0.0, $this->reserveAscentFor($ascent, $spaceBefore)));
        }

        // The engine moves on by one column only, which may start as low as
        // this one.
        $this->makeRoom($style['size'] * $lineSpacing);
        $this->beginInlineStyle($style);

        try {
            $this->engine->writeWrappedText(
                text:            $run->getText(),
                fontName:        $style['font'],
                fontSize:        $style['size'],
                r:               $style['rgb'][0],
                g:               $style['rgb'][1],
                b:               $style['rgb'][2],
                maxWidth:        max(1.0, $this->engine->getColumnWidth() - $indent),
                lineSpacing:     $lineSpacing,
                x:               $this->engine->getColumnOriginX() + $indent,
                align:           $align,
                letterSpacing:   $style['spacing'],
                firstLineIndent: $firstLineIndent,
            );
        } finally {
            $this->endInlineStyle();
        }

        return $style['size'] * $lineSpacing;
    }

    /**
     * The same run with another style: its link and its footnote stay.
     */
    private function restyle(TextRun $run, TextStyle $style): TextRun
    {
        return new TextRun($run->getText(), $style, $run->getLink(), $run->getFootnote());
    }

    /**
     * @param  bool $marksLinks give links the look of one (underlined, blue
     *                          unless coloured); a text zone is designed as
     *                          a whole and keeps the style of its runs
     * @return InlineStyle
     */
    private function inlineStyle(TextStyle $style, ?TextLink $link, bool $marksLinks = true): array
    {
        if ($link !== null && $marksLinks) {
            $style = (clone $style)
                ->setUnderline(true)
                ->setColor($style->getColor() === '#000000' ? '#0563C1' : $style->getColor());
        }

        return [
            'font'          => $this->resolveFontName($style),
            'size'          => $style->getFontSize(),
            'rgb'           => $style->getColorRgb(),
            'underline'     => $style->isUnderline(),
            'strikethrough' => $style->isStrikethrough(),
            'highlight'     => $this->fillColor($style->getHighlight()),
            'spacing'       => $style->getLetterSpacing(),
            'link'          => $link,
        ];
    }

    /**
     * Opens a link scope so every line the engine emits records a clickable
     * rectangle (multi-line and page-spanning links included). External URLs
     * become URI actions; anchor-only links resolve to the named destination
     * registered by the matching Bookmark / Heading id.
     *
     * @param InlineStyle $style
     */
    private function beginInlineStyle(array $style): void
    {
        if ($style['link'] !== null) {
            $style['link']->getUrl() !== ''
                ? $this->engine->beginLink($style['link']->getHref())
                : $this->engine->beginLink(null, $style['link']->getAnchor());
        }

        $this->engine->setTextDecorations($style['underline'], $style['strikethrough'], $style['highlight']);
    }

    private function endInlineStyle(): void
    {
        $this->engine->clearTextDecorations();
        $this->engine->endLink();
    }

    private function isMonospaced(string $fontName): bool
    {
        return str_starts_with($fontName, 'Courier');
    }

    /**
     * Cuts runs into the units lines are made of: a word (several pieces
     * when it changes style half-way), a sequence of spaces, or a line break
     * (an empty unit). The marker of a footnote belongs to the word before
     * it, so both are always on the same line — and on the same page.
     *
     * One unit at a time: a piece takes far more memory than its text, and
     * a paragraph has no maximum length.
     *
     * @param  list<TextRun> $runs
     * @return \Generator<int, list<InlinePiece>>
     */
    private function tokenizeRuns(array $runs, DocumentInterface $document, bool $marksLinks): \Generator
    {
        $word      = [];
        $isAtStart = true;

        foreach ($runs as $run) {
            $style  = $this->inlineStyle($run->getStyle() ?? $document->getDefaultTextStyle(), $run->getLink(), $marksLinks);
            $text   = preg_replace('/\R/u', "\n", $run->getText()) ?? str_replace(["\r\n", "\r"], "\n", $run->getText());
            $text   = str_replace("\t", '    ', $text);
            $length = strlen($text);
            $offset = 0;

            while ($offset < $length) {
                $isBreak = $text[$offset] === "\n";
                $spaces  = strspn($text, ' ', $offset);
                $part    = substr($text, $offset, $isBreak ? 1 : ($spaces > 0 ? $spaces : strcspn($text, " \n", $offset)));
                $offset += strlen($part);

                if (! $isBreak && $spaces === 0) {
                    $word[] = $this->piece($part, $style);

                    continue;
                }

                if ($word !== []) {
                    yield $word;
                    $word      = [];
                    $isAtStart = false;
                }

                if ($isBreak) {
                    yield [];
                    $isAtStart = true;

                    continue;
                }

                // One space at the start of a line is a leftover of inline
                // markup; more, or any in a code font, are indentation.
                if (! $isAtStart || $spaces > 1 || $this->isMonospaced($style['font'])) {
                    yield [$this->piece($part, $style)];
                    $isAtStart = false;
                }
            }

            if ($run->getFootnote() !== null) {
                $base = $document->getDefaultTextStyle();
                $note = ['num' => ++$this->footnoteCounter, 'text' => $run->getFootnote()->getText()];
                $markerStyle = $this->inlineStyle(
                    TextStyle::make()
                        ->setFontFamily($base->getFontFamily())
                        ->setFontSize(max(7.0, $base->getFontSize() - 3.0))
                        ->setColor($base->getColor()),
                    null,
                );

                $word[] = $this->piece(sprintf('[%d]', $note['num']), $markerStyle, $note);
            }
        }

        if ($word !== []) {
            yield $word;
        }
    }

    /**
     * @param  InlineStyle     $style
     * @param  InlineNote|null $note
     * @return InlinePiece
     */
    private function piece(string $text, array $style, ?array $note = null): array
    {
        return [
            'text'  => $text,
            // Letter spacing also separates the last glyph of a piece from
            // the first one of the next.
            'width' => $this->engine->measureTextWidth($text, $style['font'], $style['size'], $style['spacing']) + $style['spacing'],
            'style' => $style,
            'note'  => $note,
        ];
    }

    /**
     * Fills lines with the runs of one paragraph, one line at a time (see
     * {@see tokenizeRuns()}): at least one, unless there are no runs.
     *
     * @param  list<TextRun> $runs
     * @return \Generator<int, InlineLine>
     */
    private function composeLines(
        array $runs,
        DocumentInterface $document,
        float $width,
        float $firstLineIndent = 0.0,
        bool $marksLinks = true,
    ): \Generator {
        if ($runs === []) {
            return;
        }

        $rtl = null;

        foreach ($runs as $run) {
            $rtl ??= Bidi::paragraphDirection($run->getText());
        }

        // What an empty line is as tall as.
        $blank = $this->inlineStyle($runs[0]->getStyle() ?? $document->getDefaultTextStyle(), null);

        $isFirst = true;
        $pieces  = [];
        $used    = 0.0;
        $hasWord = false;
        $wrapped = false;

        foreach ($this->tokenizeRuns($runs, $document, $marksLinks) as $unit) {
            if ($unit === []) {
                yield $this->makeLine($pieces, true, $rtl, $blank);
                [$pieces, $used, $hasWord, $wrapped, $isFirst] = [[], 0.0, false, false, false];

                continue;
            }

            $unitWidth = array_sum(array_column($unit, 'width'));

            if ($unit[0]['text'][0] === ' ') {
                // The spaces a line was broken at are not carried over.
                if ($pieces !== [] || ! $wrapped) {
                    $pieces[] = $unit[0];
                    $used += $unitWidth;
                }

                continue;
            }

            $budget = $width - ($isFirst ? $firstLineIndent : 0.0) + 0.001;

            if ($hasWord && $used + $unitWidth > $budget) {
                yield $this->makeLine($pieces, false, $rtl, $blank);
                [$pieces, $used, $wrapped, $isFirst] = [[], 0.0, true, false];
                $budget = $width + 0.001;
            }

            if ($used + $unitWidth > $budget) {
                // An indentation that leaves no room for the text is dropped.
                if ($pieces !== [] && ! $this->startsWithin($unit[0], $budget - $used)) {
                    [$pieces, $used] = [[], 0.0];
                }

                foreach ($this->breakWord($unit, $budget - $used, $width) as $i => $fragment) {
                    if ($i > 0) {
                        yield $this->makeLine($pieces, false, $rtl, $blank);
                        [$pieces, $used, $wrapped, $isFirst] = [[], 0.0, true, false];
                    }

                    $pieces = [...$pieces, ...$fragment];
                    $used += array_sum(array_column($fragment, 'width'));
                }
            } else {
                $pieces = [...$pieces, ...$unit];
                $used += $unitWidth;
            }

            $hasWord = true;
        }

        if ($pieces !== [] || $isFirst) {
            yield $this->makeLine($pieces, true, $rtl, $blank);
        }
    }

    /**
     * Cuts a word longer than a line — an endless URL, or a whole sentence
     * in a script that does not separate words with spaces.
     *
     * @param  list<InlinePiece> $word
     * @return non-empty-list<list<InlinePiece>> what goes on each line
     */
    private function breakWord(array $word, float $firstWidth, float $width): array
    {
        $fragments = [[]];
        $room      = $firstWidth;

        foreach ($word as $piece) {
            if ($fragments[count($fragments) - 1] !== [] && ! $this->startsWithin($piece, $room)) {
                $fragments[] = [];
                $room = $width;
            }

            if ($piece['width'] <= $room || $piece['note'] !== null) {
                $fragments[count($fragments) - 1][] = $piece;
                $room -= $piece['width'];

                continue;
            }

            $style = $piece['style'];
            $parts = $this->engine->wrapText($piece['text'], $style['font'], $style['size'], $width, $style['spacing'], max(0.0, $room));

            foreach ($parts as $i => $part) {
                if ($i > 0) {
                    $fragments[] = [];
                    $room = $width;
                }

                $piece = $this->piece($part, $style);
                $fragments[count($fragments) - 1][] = $piece;
                $room -= $piece['width'];
            }
        }

        return $fragments;
    }

    /**
     * Whether a piece, or at least its first character, fits in the room
     * left on a line. The marker of a footnote is never cut.
     *
     * @param InlinePiece $piece
     */
    private function startsWithin(array $piece, float $room): bool
    {
        if ($piece['width'] <= $room || $piece['note'] !== null) {
            return $piece['width'] <= $room;
        }

        return preg_match('/\A\X/u', $piece['text'], $first) === 1
            && $this->piece($first[0], $piece['style'])['width'] <= $room;
    }

    /**
     * @param  list<InlinePiece> $pieces
     * @param  bool              $last  the paragraph, or the text before a line break, ends here
     * @param  InlineStyle       $blank style giving its height to an empty line
     * @return InlineLine
     */
    private function makeLine(array $pieces, bool $last, ?bool $rtl, array $blank): array
    {
        while ($pieces !== [] && $pieces[count($pieces) - 1]['text'][0] === ' ') {
            array_pop($pieces);
        }

        $size    = 0.0;
        $ascent  = 0.0;
        $descent = 0.0;

        foreach ($pieces !== [] ? array_column($pieces, 'style') : [$blank] as $style) {
            $metrics = $this->engine->getFontMetrics($style['font']);
            $size    = max($size, $style['size']);
            $ascent  = max($ascent, $metrics['ascender'] * $style['size'] / 1000.0);
            $descent = max($descent, -$metrics['descender'] * $style['size'] / 1000.0);
        }

        return [
            'pieces'  => $pieces,
            'width'   => (float) array_sum(array_column($pieces, 'width')),
            'size'    => $size,
            'ascent'  => $ascent,
            'descent' => $descent,
            'last'    => $last,
            'rtl'     => $rtl,
        ];
    }

    /**
     * Draws a composed line inside [x, x + width].
     *
     * @param InlineLine $line
     */
    private function drawLine(array $line, float $x, float $baselineY, float $width, string $align): void
    {
        $slack = max(0.0, $width - $line['width']);
        $x += match ($align) {
            'right'  => $slack,
            'center' => $slack / 2.0,
            default  => 0.0,
        };

        [$stretch, $tracking] = $align === 'justify' && ! $line['last'] ? $this->justification($line, $slack) : [0.0, 0.0];

        $segments = $this->visualSegments($line, $stretch);

        if ($tracking > 0.0) {
            foreach ($segments as $i => $segment) {
                $segments[$i]['width'] += $tracking * $this->glyphCount($segment['text'], $segment['style']);
                $segments[$i]['style']['spacing'] += $tracking;
            }
        }

        $this->drawSegments($segments, $x, $baselineY);
    }

    /**
     * @param list<InlineSegment> $segments
     */
    private function drawSegments(array $segments, float $x, float $baselineY): void
    {
        foreach ($segments as $segment) {
            $this->drawSegment($segment, $x, $baselineY);
            $x += $segment['width'] + $segment['gap'];
        }
    }

    /**
     * @param InlineSegment $segment
     */
    private function drawSegment(array $segment, float $x, float $baselineY): void
    {
        ['text' => $text, 'style' => $style] = $segment;
        $trimmed = ltrim($text, ' ');

        [$r, $g, $b] = $style['rgb'];
        $isBare = $trimmed === '' || $style['link'] === null && $style['spacing'] === 0.0 && ! $style['underline']
            && ! $style['strikethrough'] && $style['highlight'] === null;

        // Wrapping ignores leading spaces: step over them instead. In a
        // right-to-left text they are on the right already.
        if (! $isBare && $trimmed !== $text && $segment['rtl'] !== true) {
            $x += $this->piece(substr($text, 0, strlen($text) - strlen($trimmed)), $style)['width'];
        }

        $this->beginInlineStyle($style);
        $this->engine->setParagraphDirection($segment['rtl']);

        try {
            if ($isBare) {
                $this->engine->writeTextAt($text, $style['font'], $style['size'], $x, $baselineY, $r, $g, $b);

                return;
            }

            $this->engine->writeWrappedTextAt(
                text:          $trimmed,
                fontName:      $style['font'],
                fontSize:      $style['size'],
                x:             $x,
                yTopLeft:      $this->engine->getPageHeight() - $baselineY - $style['size'],
                // Composed to fit: wide enough never to be wrapped again.
                maxWidth:      $segment['width'] + $style['size'],
                r:             $r,
                g:             $g,
                b:             $b,
                letterSpacing: $style['spacing'],
            );
        } finally {
            $this->engine->setParagraphDirection(null);
            $this->endInlineStyle();
        }
    }

    /**
     * A space justification may widen. Those inside an underlined, struck
     * through, highlighted or linked text keep their width, or the
     * decoration would show gaps.
     *
     * @param InlinePiece $piece
     */
    private function isStretchable(array $piece): bool
    {
        $style = $piece['style'];

        return $piece['text'][0] === ' ' && ! $style['underline'] && ! $style['strikethrough']
            && $style['highlight'] === null && $style['link'] === null;
    }

    /** Widest a space may get in a justified line, past which "rivers" show: the limit of the engine. */
    private const JUSTIFY_MAX_STRETCH = 3.0;

    /** Most the letters may be spaced to help, in em: the limit of the engine too. */
    private const JUSTIFY_MAX_TRACKING = 0.10;

    /**
     * What each stretchable space and each character of a justified line
     * gain, so that a paragraph looks the same whether it is made of one run
     * (justified by the engine) or several. The characters only get what the
     * spaces cannot take; a line that is still too short stays flush left.
     *
     * @param  InlineLine $line
     * @return array{float, float}
     */
    private function justification(array $line, float $slack): array
    {
        $spaces = 0;
        $glyphs = 0;
        $size   = $line['size'];

        foreach ($line['pieces'] as $piece) {
            $spaces += $this->isStretchable($piece) ? 1 : 0;
            $glyphs += $this->glyphCount($piece['text'], $piece['style']);
            $size    = $piece['note'] === null ? min($size, $piece['style']['size']) : $size;
        }

        $stretch = $spaces > 0 ? min(self::JUSTIFY_MAX_STRETCH, $slack / $spaces) : 0.0;
        $missing = $slack - $stretch * $spaces;

        if ($missing < 0.001 || $glyphs < 2) {
            return [$stretch, 0.0];
        }

        $tracking = min(self::JUSTIFY_MAX_TRACKING * $size, $missing / ($glyphs - 1));

        return $tracking * ($glyphs - 1) + 0.5 >= $missing ? [$stretch, $tracking] : [0.0, 0.0];
    }

    /**
     * Number of characters drawn for a text, i.e. of times the letter
     * spacing applies: not all of them are (see
     * {@see PdfEngine::measureTextWidth()}).
     *
     * @param InlineStyle $style
     */
    private function glyphCount(string $text, array $style): int
    {
        $width = fn (float $spacing): float => $this->engine->measureTextWidth($text, $style['font'], $style['size'], $spacing);

        return $text === '' ? 0 : (int) round($width(1.0) - $width(0.0)) + 1;
    }

    /**
     * What a line is drawn with, from left to right: neighbouring pieces of
     * the same style make one segment, up to a space the justification
     * widens (`gap`).
     *
     * The engine puts the characters of each text it writes in visual
     * order. The order of the texts themselves is settled here when a line
     * with right-to-left text takes several (UAX #9, rules N1, N2 and L2, a
     * word at a time).
     *
     * @param  InlineLine $line
     * @return list<InlineSegment>
     */
    private function visualSegments(array $line, float $stretch): array
    {
        $pieces     = $line['pieces'];
        $isUniform  = $stretch <= 0.0;
        $directions = [];

        foreach ($pieces as $piece) {
            $isUniform    = $isUniform && $piece['style'] === $pieces[0]['style'];
            $directions[] = Bidi::paragraphDirection($piece['text']);
        }

        $reorders = ! $isUniform && in_array(true, $directions, true);
        $levels   = $reorders ? $this->pieceLevels($line, $directions) : array_fill(0, count($pieces), 0);

        /** @var list<InlineSegment> $segments */
        $segments = [];
        $previous = null;

        foreach ($this->visualOrder($levels) as $i) {
            $piece = $pieces[$i];
            $isRtl = $levels[$i] % 2 === 1;
            $gap   = $this->isStretchable($piece) ? $stretch : 0.0;
            $last  = count($segments) - 1;

            if ($previous !== null && $segments[$last]['gap'] <= 0.0
                && $segments[$last]['style'] === $piece['style'] && $levels[$previous] === $levels[$i]) {
                $segments[$last]['text'] = $isRtl
                    ? $piece['text'] . $segments[$last]['text']
                    : $segments[$last]['text'] . $piece['text'];
                $segments[$last]['width'] += $piece['width'];
                $segments[$last]['gap'] = $gap;
            } else {
                $segments[] = [
                    'text'  => $piece['text'],
                    'width' => $piece['width'],
                    'style' => $piece['style'],
                    'gap'   => $gap,
                    'rtl'   => $reorders ? $isRtl : $line['rtl'],
                ];
            }

            $previous = $i;
        }

        return $segments;
    }

    /**
     * Embedding level of each piece of a line (UAX #9).
     *
     * @param  InlineLine       $line
     * @param  list<bool|null>  $directions of the pieces, null for spaces, numbers and punctuation
     * @return list<int>
     */
    private function pieceLevels(array $line, array $directions): array
    {
        $base   = $line['rtl'] ?? false;
        $strong = $base;

        foreach ($directions as $i => $direction) {
            // A number goes with the text before it.
            if ($direction === null && preg_match('/\d/', $line['pieces'][$i]['text']) === 1) {
                $directions[$i] = $strong;
            }

            $strong = $direction ?? $strong;
        }

        // A space between two texts of the same direction belongs to them,
        // otherwise to the paragraph.
        $after  = $base;
        $levels = [];

        for ($i = count($directions) - 1; $i >= 0; $i--) {
            $direction = $directions[$i];

            if ($direction === null) {
                $before = $base;

                for ($j = $i - 1; $j >= 0; $j--) {
                    if ($directions[$j] !== null) {
                        $before = $directions[$j];

                        break;
                    }
                }

                $direction = $before === $after ? $before : $base;
            } else {
                $after = $direction;
            }

            array_unshift($levels, $direction ? 1 : ($base ? 2 : 0));
        }

        return $levels;
    }

    /**
     * Rule L2: indexes of the pieces from left to right.
     *
     * @param  list<int> $levels
     * @return list<int>
     */
    private function visualOrder(array $levels): array
    {
        $order = array_keys($levels);

        for ($level = $levels === [] ? 0 : max($levels); $level > 0; $level--) {
            $ordered = [];
            $run     = [];

            foreach ($order as $i) {
                if ($levels[$i] >= $level) {
                    array_unshift($run, $i);

                    continue;
                }

                array_push($ordered, ...$run);
                $ordered[] = $i;
                $run = [];
            }

            array_push($ordered, ...$run);
            $order = $ordered;
        }

        return $order;
    }

    /* =============================================================
     | Page and column flow
     |============================================================= */

    /**
     * Moves on to the next column or page unless the height fits above the
     * bottom margin and the footnotes, the ones it brings included. At the
     * top of a page it stays: the next one has no more room.
     *
     * @param list<InlineNote> $notes
     */
    private function makeRoom(float $height, array $notes = []): void
    {
        for ($i = $this->engine->getColumnCount(); $i > 0; $i--) {
            $this->engine->setReservedBottom($this->footnoteReservation($notes));

            if (! $this->engine->needsNewPage($height) || $this->isAtPageTop()) {
                break;
            }

            $page = $this->engine->getCurrentPageNumber();
            $this->engine->advanceColumnOrPage();

            // The notes of text zones may have taken the room already.
            if ($page !== $this->engine->getCurrentPageNumber() && $this->footnoteBands !== []) {
                $i = $this->engine->getColumnCount() + 1;
            }
        }

        $this->restoreFootnoteBand();
    }

    /**
     * Opens a page for a block drawn across all the columns — or several,
     * when the notes of text zones waiting for a page leave no room for it.
     *
     * @param list<InlineNote> $notes footnotes the block brings
     */
    private function openPageFor(float $height, array $notes = []): void
    {
        do {
            $this->engine->newPage();
        } while ($this->footnoteBands !== [] && $height > $this->fullWidthRoom($notes));
    }

    private function isAtPageTop(): bool
    {
        return ! isset($this->footnoteBands[$this->footnoteBandKey()])
            && $this->engine->getCursorY() >= $this->engine->getPageHeight() - $this->engine->getTopMargin() - 0.01;
    }

    /**
     * Height left on the page for a block drawn across all the columns.
     *
     * @param list<InlineNote> $notes footnotes the block brings
     */
    private function fullWidthRoom(array $notes = []): float
    {
        $reserved = max([$this->footnoteReservation($notes), ...array_column($this->footnoteBands, 'height')]);

        return $this->engine->getCursorY() - $this->engine->getBottomMargin() - $reserved;
    }

    /**
     * Height between the top and bottom margins.
     */
    private function bodyHeight(): float
    {
        return $this->engine->getPageHeight() - $this->engine->getTopMargin() - $this->engine->getBottomMargin();
    }

    /* =============================================================
     | Footnotes
     |============================================================= */

    /**
     * @param  InlineLine $line
     * @return list<InlineNote>
     */
    private function notesOf(array $line): array
    {
        $notes = [];

        foreach ($line['pieces'] as $piece) {
            if ($piece['note'] !== null) {
                $notes[] = $piece['note'];
            }
        }

        return $notes;
    }

    private function footnoteBandKey(): string
    {
        return sprintf('%.2F', $this->engine->getColumnOriginX());
    }

    /**
     * The engine keeps one reservation for the whole page, whichever column
     * asked for it: put back the one of the current column.
     */
    private function restoreFootnoteBand(): void
    {
        $this->engine->setReservedBottom($this->footnoteBands[$this->footnoteBandKey()]['height'] ?? 0.0);
    }

    /**
     * Height the notes of the current column take once others are added.
     * Infinite when they would crowd the text out: the line that brings
     * them belongs on the next page.
     *
     * @param list<InlineNote> $notes
     */
    private function footnoteReservation(array $notes): float
    {
        $band = $this->footnoteBands[$this->footnoteBandKey()] ?? null;

        if ($notes === []) {
            return $band['height'] ?? 0.0;
        }

        $height = $this->footnotesHeight([...($band['notes'] ?? []), ...$notes], $this->engine->getColumnWidth());
        $limit  = $this->footnoteLimit();

        return $height > $limit && $band !== null ? INF : min($height, $limit);
    }

    /**
     * Part of the page notes may take, so that there is always room for the
     * text they belong to.
     */
    private function footnoteLimit(): float
    {
        return $this->bodyHeight() * 0.8;
    }

    /**
     * Prints notes at the bottom of the current column.
     *
     * @param list<InlineNote> $notes
     */
    private function addFootnotes(array $notes): void
    {
        if ($notes === []) {
            return;
        }

        $key   = $this->footnoteBandKey();
        $width = $this->engine->getColumnWidth();
        $notes = [...($this->footnoteBands[$key]['notes'] ?? []), ...$notes];

        $this->footnoteBands[$key] = [
            'x'      => $this->engine->getColumnOriginX(),
            'width'  => $width,
            'height' => min($this->footnotesHeight($notes, $width), $this->footnoteLimit()),
            'notes'  => $notes,
        ];
        $this->restoreFootnoteBand();
    }

    /**
     * Prints the notes of a text zone like {@see addFootnotes()}, unless the
     * text above the cursor is in their way.
     *
     * @param list<InlineNote> $notes
     */
    private function addZoneFootnotes(array $notes): void
    {
        $room = $this->engine->getCursorY() - $this->engine->getBottomMargin();

        // One by one: together, two long notes would be cut to what a page
        // may hold of them.
        foreach ($notes as $note) {
            if ($this->postponedNotes !== [] || $this->footnoteReservation([$note]) > $room + 0.01) {
                $this->postponedNotes[] = $note;
            } else {
                $this->addFootnotes([$note]);
            }
        }
    }

    private const FOOTNOTE_FONT = 'Helvetica';
    private const FOOTNOTE_SIZE = 9.0;
    private const FOOTNOTE_LINE_SPACING = 1.1;

    /**
     * Separator + gap + the lines of each note.
     *
     * @param list<InlineNote> $notes
     */
    private function footnotesHeight(array $notes, float $width): float
    {
        $height = 18.0;

        foreach ($notes as $note) {
            $lines = $this->engine->wrapText($this->footnoteText($note), self::FOOTNOTE_FONT, self::FOOTNOTE_SIZE, $width);
            $height += 12.0 + (count($lines) - 1) * self::FOOTNOTE_SIZE * self::FOOTNOTE_LINE_SPACING;
        }

        return $height;
    }

    /**
     * @param InlineNote $note
     */
    private function footnoteText(array $note): string
    {
        return sprintf('[%d] %s', $note['num'], preg_replace('/\s+/', ' ', trim($note['text'])) ?? $note['text']);
    }

    /**
     * Paint footnotes into the reserved bottom band of the current page.
     * Invoked from the engine's beforeFlushPage hook.
     */
    private function paintPageFootnotes(): void
    {
        $bottom = $this->engine->getBottomMargin();

        foreach ($this->footnoteBands as $band) {
            $separatorY = $bottom + $band['height'];
            $cursorY    = $separatorY - 10.0;

            $this->engine->drawColoredLine(
                $band['x'],
                $separatorY,
                $band['x'] + min(120.0, $band['width']),
                $separatorY,
                0.5,
                0.0,
                0.0,
                0.0,
            );

            foreach ($band['notes'] as $note) {
                $drawn = $this->engine->writeWrappedTextAt(
                    text: $this->footnoteText($note),
                    fontName: self::FOOTNOTE_FONT,
                    fontSize: self::FOOTNOTE_SIZE,
                    x: $band['x'],
                    yTopLeft: $this->engine->getPageHeight() - $cursorY,
                    maxWidth: $band['width'],
                    r: 0.2,
                    g: 0.2,
                    b: 0.2,
                    lineSpacing: self::FOOTNOTE_LINE_SPACING,
                    maxHeight: $cursorY - $bottom,
                    ellipsis: true,
                );
                $cursorY -= $drawn['consumed'];
            }
        }

        $this->footnoteBands = [];
        $this->engine->setReservedBottom(0.0);
    }

    /* =============================================================
     | Lists
     |============================================================= */

    private function writeList(ListBlock $list, DocumentInterface $document, int $depth, float $baseIndent): void
    {
        $counter = $list->getStart();
        $indent = $baseIndent + ($depth * 18);

        foreach ($list->getItems() as $item) {
            $marker = $list->isOrdered() ? ($counter . '. ') : '• ';
            $this->writeListItemLine($item, $marker, $document, $indent);

            foreach ($item->getBlocks() as $child) {
                if ($child instanceof ListBlock) {
                    $this->writeList($child, $document, $depth + 1, $baseIndent);
                } else {
                    $this->writeBlock($child, $document, $indent + 18);
                }
            }

            if ($list->isOrdered()) {
                $counter++;
            }
        }

        if ($depth === 0) {
            $this->engine->moveCursorY(-10.0);
        }
    }

    /**
     * The lines after the first are aligned with the text, not with the
     * marker. No gap separates an item from the one above, so that a bigger
     * font needs room for its ascenders as well as for the descenders there.
     */
    private function writeListItemLine(ListItem $item, string $marker, DocumentInterface $document, float $indent): void
    {
        $style = $document->getDefaultTextStyle();
        $markerWidth = $this->engine->measureTextWidth($marker, $this->resolveFontName($style), $style->getFontSize());
        $textIndent  = $this->capIndent($indent + $markerWidth);

        $lineHeight = $this->writeInline(
            [new TextRun($marker, $style), ...array_values($item->getRuns())],
            $document,
            1.15,
            $textIndent,
            'left',
            -min($markerWidth, $textIndent),
            0.0,
        );

        $this->lastBlockLineHeight = $lineHeight - $this->lastLineDescent;
    }

    /* =============================================================
     | Blockquote
     |============================================================= */

    private function writeBlockquote(Blockquote $quote, DocumentInterface $document, float $indent): void
    {
        $quoteIndent = $indent + 18;

        $this->engine->moveCursorY(-6.0);

        foreach ($quote->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $this->writeQuotedParagraph($element, $document, $quoteIndent);
                continue;
            }

            $this->writeBlock($element, $document, $quoteIndent);
        }

        $this->engine->moveCursorY(-10.0);
    }

    private function writeQuotedParagraph(Paragraph $paragraph, DocumentInterface $document, float $indent): void
    {
        $runs = [];

        foreach ($paragraph->getRuns() as $run) {
            $style = $run->getStyle() ?? $document->getDefaultTextStyle();
            $runs[] = $this->restyle($run, (clone $style)->setItalic(true)->setColor('#4B5563'));
        }

        $this->openHeadingParagraph($paragraph, $document->getDefaultTextStyle()->getFontSize() * 1.15, $runs);
        $lineHeight = $this->writeInline(
            $runs,
            $document,
            1.15,
            $indent,
            $paragraph->getStyle()?->getAlignment()->value ?? 'left',
            0.0,
            0.0,
        );

        if ($runs !== []) {
            $this->lastBlockLineHeight = $lineHeight - $this->lastLineDescent;
        }
    }

    /* =============================================================
     | CodeBlock
     |============================================================= */

    private function writeCodeBlock(CodeBlock $code, DocumentInterface $document, float $indent): void
    {
        $style = TextStyle::make()
            ->setFontFamily('Courier')
            ->setFontSize(max(9.0, $document->getDefaultTextStyle()->getFontSize() - 1))
            ->setColor('#26292E');

        $this->engine->moveCursorY(-4.0);

        $lines = $code->getLines();

        if ($lines === []) {
            return;
        }

        foreach ($lines as $line) {
            $this->writeInline([new TextRun($line, $style)], $document, 1.2, $indent);
        }

        $this->engine->moveCursorY(-4.0);
    }

    /* =============================================================
     | Tables
     |============================================================= */

    private const TABLE_GAP = 8.0;
    private const CELL_LINE_SPACING = 1.15;
    private const CELL_IMAGE_GAP = 4.0;
    private const CELL_IMAGE_MAX_HEIGHT = 80.0;

    /** Same limit as browsers. */
    private const MAX_COLSPAN = 1000;

    private function writeTable(Table $table, DocumentInterface $document): void
    {
        $rows = array_values($table->getRows());
        $grid = $this->tableGrid($rows);

        if ($grid['columns'] === []) {
            return;
        }

        $this->engine->closeColumns();
        $this->engine->moveCursorY(-self::TABLE_GAP);

        $widths     = $this->tableColumnWidths($table->getColumnWidths(), $grid['columns'], $grid['reach']);
        $tableStyle = $table->getStyle();
        $padding    = $tableStyle?->getCellPadding() ?? 4.0;

        $look = [
            'padding'     => $padding,
            'borderWidth' => $tableStyle?->getBorderWidth() ?? 0.5,
            'borderColor' => $this->fillColor($tableStyle?->getBorderColor() ?? '#000000'),
            'headerBg'    => $this->fillColor($tableStyle?->getHeaderBg() ?? '#f3f4f6'),
            'minHeight'   => $document->getDefaultTextStyle()->getFontSize() * self::CELL_LINE_SPACING + $padding * 2,
        ];

        $startX  = $this->engine->getLeftMargin();
        $group   = [];
        $height  = 0.0;
        $covered = [];
        $until   = 0;

        foreach ($this->placeRows($rows, $grid) as $r => $slots) {
            $isHeader = $rows[$r]->isHeader();
            $boxes    = [];

            foreach ($slots as $slot) {
                $x     = $startX + array_sum(array_slice($widths, 0, $slot['from']));
                $width = (float) array_sum(array_slice($widths, $slot['from'], $slot['to'] - $slot['from']));

                $boxes[] = $slot['cell'] === null
                    ? $this->tableBox($x, $width)
                    : $this->tableBox($x, $width, $this->layOutCell($slot['cell'], max(1.0, $width - 2 * $padding), $isHeader, $document), $slot['rows']);
                $until = max($until, $r + $slot['rows']);
            }

            $group[] = ['boxes' => $boxes, 'header' => $isHeader];

            // Rows tied together by a rowspan are placed as a whole…
            if ($r + 1 < $until && $covered === []) {
                $height += $this->tableRowHeights([['boxes' => $boxes, 'header' => $isHeader]], $look)[0];

                // … as long as a page can hold them: a rowspan may run down
                // a table of any length.
                if ($height <= $this->bodyHeight()) {
                    continue;
                }
            }

            if ($covered === [] && $r + 1 >= $until) {
                $this->writeTableRows($group, $look);
            } else {
                $covered = $this->writeTallRowGroup($group, $look, $covered);
            }

            $group  = [];
            $height = 0.0;
        }

        $this->engine->moveCursorY(-12);
        $this->engine->closeColumns();
    }

    /**
     * The columns of a table, colspans and rowspans taken into account. Only
     * the columns a cell starts in count: those a `colspan="100"` adds past
     * the others would squeeze them for nothing.
     *
     * @param  list<TableRow> $rows
     * @return TableGrid `columns` maps the columns the slots of {@see placeRows()} refer to to those
     *         of the source, `reach` counts the latter
     */
    private function tableGrid(array $rows): array
    {
        $grid     = ['columns' => [], 'reach' => 0] + $this->tableShape($rows);
        $starts   = [];
        $spanning = [];

        foreach ($rows as $r => $row) {
            foreach ($this->placeCells($row, $r, count($rows), $spanning, $grid) as $slot) {
                $starts[$slot['from']] = $slot['from'];
                $grid['reach']         = max($grid['reach'], $slot['to']);
            }
        }

        sort($starts);

        return ['columns' => $starts] + $grid;
    }

    /**
     * How the rows count their cells: number of columns of the widest one,
     * and whether each cell stands for one column whatever its colspan.
     *
     * The latter is how Paperdoc 1.1.5 read a PPTX — an empty cell for every
     * column a merged one covers — and how the documents it saved describe
     * it. It shows when rows have the same number of cells in spite of their
     * colspans, and each colspan is followed by the empty cells it covers.
     *
     * @param  list<TableRow> $rows
     * @return array{widest: int, isIndexed: bool}
     */
    private function tableShape(array $rows): array
    {
        $widest    = 0;
        $counts    = [];
        $isIndexed = true;

        foreach ($rows as $row) {
            $width   = 0;
            $covered = 0;

            foreach ($row->getCells() as $cell) {
                $colspan   = $this->colspanOf($cell);
                $width    += $colspan;
                $isIndexed = $isIndexed && ($covered <= 0 || ($colspan === 1 && $this->isBlankCell($cell)));
                $covered   = max($covered - 1, $colspan - 1);
            }

            $isIndexed = $isIndexed && $covered <= 0;
            $widest    = max($widest, $width);

            $counts[count($row->getCells())] = true;
        }

        $isIndexed = $isIndexed && count($counts) === 1 && $widest > array_key_first($counts);

        return ['widest' => $isIndexed ? (int) array_key_first($counts) : $widest, 'isIndexed' => $isIndexed];
    }

    private function colspanOf(TableCell $cell): int
    {
        return max(1, min(self::MAX_COLSPAN, $cell->getColspan()));
    }

    private function isBlankCell(TableCell $cell): bool
    {
        foreach ($cell->getElements() as $element) {
            if (! $element instanceof Paragraph || trim($element->getPlainText()) !== '') {
                return false;
            }

            foreach ($element->getRuns() as $run) {
                if ($run->getFootnote() !== null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The slots of each row, one row at a time: a table may be too long to
     * be held twice in memory.
     *
     * @param  list<TableRow> $rows
     * @param  TableGrid      $grid
     * @return \Generator<int, list<TableSlot>>
     */
    private function placeRows(array $rows, array $grid): \Generator
    {
        $starts   = $grid['columns'];
        $index    = array_flip($starts);
        $busy     = [];
        $spanning = [];

        foreach ($rows as $r => $row) {
            $line = [];

            foreach ($this->placeCells($row, $r, count($rows), $spanning, $grid) as $slot) {
                $from = $index[$slot['from']];
                $to   = $from + 1;

                while (isset($starts[$to]) && $starts[$to] < $slot['to']) {
                    $to++;
                }

                for ($i = $from; $i < $to; $i++) {
                    $busy[$i] = $r + $slot['rows'];
                }

                $line[] = ['cell' => $slot['cell'], 'from' => $from, 'to' => $to, 'rows' => $slot['rows']];
            }

            // A row with fewer cells than the others is completed with
            // empty boxes.
            foreach (array_keys($starts) as $i) {
                if (($busy[$i] ?? 0) <= $r) {
                    $line[] = ['cell' => null, 'from' => $i, 'to' => $i + 1, 'rows' => 1];
                }
            }

            yield $r => $line;
        }
    }

    /**
     * The source columns each cell of a row takes, beside the cells that
     * span down from the rows above.
     *
     * @param  list<TableSpan> $spanning those cells; the ones of this row are added
     * @param  TableGrid       $grid
     * @return list<TableSlot>
     */
    private function placeCells(TableRow $row, int $r, int $rowCount, array &$spanning, array $grid): array
    {
        if ($spanning !== []) {
            $spanning = array_values(array_filter($spanning, static fn (array $slot): bool => $slot['until'] > $r));
            usort($spanning, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
        }

        $slots  = [];
        $opened = [];
        $column = 0;

        foreach ($this->ownCells($row, $spanning, $grid) as [$cell, $position]) {
            $column = max($column, $position);
            $to     = null;

            foreach ($spanning as $above) {
                if ($column < $above['from']) {
                    $to = $above['from'];

                    break;
                }

                $column = max($column, $above['to']);
            }

            $to      = min($to ?? PHP_INT_MAX, $column + $this->colspanOf($cell));
            $slot    = ['cell' => $cell, 'from' => $column, 'to' => $to, 'rows' => max(1, min($rowCount - $r, $cell->getRowspan()))];
            $slots[] = $slot;

            if ($slot['rows'] > 1) {
                $opened[] = ['from' => $column, 'to' => $to, 'until' => $r + $slot['rows']];
            }

            $column = $to;
        }

        array_push($spanning, ...$opened);

        return $slots;
    }

    /**
     * The cells of a row, each with the first column it may take, without
     * the empty ones that stand where a merged cell already is.
     *
     * A row has no such cells in HTML, but Paperdoc 1.1.5 kept those of DOCX
     * and PPTX, and the documents it saved still hold them. They show in a
     * row that would be wider than any other once the cells spanning down
     * from above are added: its cells count those columns already.
     *
     * @param  list<TableSpan> $spanning
     * @param  TableGrid       $grid
     * @return list<array{TableCell, int}>
     */
    private function ownCells(TableRow $row, array $spanning, array $grid): array
    {
        $all = array_map(static fn (TableCell $cell): array => [$cell, 0], array_values($row->getCells()));

        if ($spanning === [] && ! $grid['isIndexed']) {
            return $all;
        }

        $own     = [];
        $column  = 0;
        $beside  = 0;
        $isBlank = true;

        foreach ($row->getCells() as $cell) {
            $colspan   = $this->colspanOf($cell);
            $isCovered = $grid['isIndexed'] && $column < $beside;

            foreach ($spanning as $above) {
                $isCovered = $isCovered || ($column >= $above['from'] && $column < $above['to']);
            }

            if ($isCovered) {
                $isBlank = $isBlank && $this->isBlankCell($cell);
            } else {
                $own[] = [$cell, $column];
            }

            $beside  = max($beside, $column + $colspan);
            $column += $grid['isIndexed'] ? 1 : $colspan;
        }

        $above     = array_sum(array_map(static fn (array $span): int => $span['to'] - $span['from'], $spanning));
        $countsAll = $grid['isIndexed'] || $column + $above > $grid['widest'];

        return $countsAll && $isBlank && count($own) < count($all) ? $own : $all;
    }

    /**
     * Widths of the columns, filling the content width. A width that is
     * missing or unusable counts as the average of the others; those given
     * for columns the table does not have are ignored.
     *
     * @param  array<int|float> $given   relative widths, one per column of the source
     * @param  list<int>        $columns see {@see tableGrid()}
     * @return list<float>
     */
    private function tableColumnWidths(array $given, array $columns, int $reach): array
    {
        $contentWidth = $this->engine->getContentWidth();
        $given = array_slice(array_values($given), 0, $reach);
        $known = array_filter($given, static fn (int|float $width): bool => $width > 0 && is_finite($width));

        if ($known === []) {
            return array_fill(0, count($columns), $contentWidth / count($columns));
        }

        $average = array_sum($known) / count($known);
        $widths  = [];

        foreach ($columns as $i => $from) {
            $to    = $columns[$i + 1] ?? max($from + 1, count($given));
            $width = 0.0;

            for ($column = $from; $column < min($to, count($given)); $column++) {
                $width += $known[$column] ?? $average;
            }

            $widths[] = $width + max(0, $to - max($from, count($given))) * $average;
        }

        $total = array_sum($widths);

        return array_map(static fn (float $width): float => ($width / $total) * $contentWidth, $widths);
    }

    /**
     * Content of a cell fitted to its inner width: one paragraph per block,
     * then the images. Images are scaled down to the width and to 80pt of
     * height; the alternative text stands for one that cannot be shown.
     *
     * @return CellContent
     */
    private function layOutCell(TableCell $cell, float $width, bool $isHeader, DocumentInterface $document): array
    {
        $lines  = [];
        $images = [];

        foreach ($this->flattenBlocks($cell->getElements()) as $element) {
            $runs = [];

            if ($element instanceof Paragraph) {
                $runs = array_values($element->getRuns());
            } elseif ($element instanceof Image) {
                $image = $this->fitCellImage($element, $width);

                if ($image !== null) {
                    $images[] = $image;

                    continue;
                }

                $runs = [new TextRun($element->getAlt())];
            }

            if ($isHeader) {
                $runs = array_map(
                    fn (TextRun $run): TextRun => $this->restyle(
                        $run,
                        (clone ($run->getStyle() ?? $document->getDefaultTextStyle()))->setBold(),
                    ),
                    $runs,
                );
            }

            $isEmpty = array_filter(
                $runs,
                static fn (TextRun $run): bool => $run->getText() !== '' || $run->getFootnote() !== null,
            ) === [];

            if (! $isEmpty) {
                foreach ($this->composeLines($runs, $document, $width) as $line) {
                    // All the lines are held until the height of the row is
                    // known: keep what is drawn, not each word.
                    $lines[] = [
                        'segments' => $this->visualSegments($line, 0.0),
                        'size'     => $line['size'],
                        'notes'    => $this->notesOf($line),
                    ];
                }
            }
        }

        return ['lines' => $lines, 'images' => $images];
    }

    /**
     * @return CellImage|null null when there is nothing to draw
     */
    private function fitCellImage(Image $image, float $maxWidth): ?array
    {
        $bytes = $this->imageBytes($image);
        $size  = $bytes !== null ? $this->imageSize($image, $bytes) : null;

        if ($bytes === null || $size === null || $maxWidth <= 1.0) {
            return null;
        }

        $scale = min(1.0, $maxWidth / $size[0], self::CELL_IMAGE_MAX_HEIGHT / $size[1]);

        return [
            'bytes'  => $bytes,
            'alt'    => $image->getAlt(),
            'width'  => $size[0] * $scale,
            'height' => $size[1] * $scale,
        ];
    }

    /**
     * Draws rows that must stay together: a single one, or several tied by
     * a rowspan. What is taller than a page is cut.
     *
     * @param non-empty-list<TableLine> $rows
     * @param TableLook                 $look
     */
    private function writeTableRows(array $rows, array $look): void
    {
        $heights = $this->tableRowHeights($rows, $look);
        $height  = array_sum($heights);
        $notes   = $this->notesOfBoxes(array_merge(...array_column($rows, 'boxes')));

        if ($height > $this->fullWidthRoom($notes)) {
            $notesHeight = $notes !== [] ? $this->footnotesHeight($notes, $this->engine->getColumnWidth()) : 0.0;

            if ($height > $this->bodyHeight() - min($notesHeight, $this->footnoteLimit()) || $this->isFreshForTable()) {
                count($rows) > 1
                    ? $this->writeTallRowGroup($rows, $look)
                    : $this->writeTallRow($rows[0], $look);

                return;
            }

            $this->openPageFor($height, $notes);
        }

        $this->addFootnotes($notes);
        $y = $this->engine->getCursorY();

        foreach ($rows as $r => $row) {
            foreach ($row['boxes'] as $box) {
                $this->drawTableBox($box, $y, (float) array_sum(array_slice($heights, $r, $box['rows'])), $row['header'], $look);
            }

            $y -= $heights[$r];
        }

        $this->engine->moveCursorY(-$height);
    }

    /**
     * Whether there is nothing above the table on the page: the next one
     * would have no more room, and this one would stay blank.
     */
    private function isFreshForTable(): bool
    {
        return $this->fullWidthRoom() >= $this->bodyHeight() - self::TABLE_GAP - 0.01;
    }

    /**
     * Rows tied by a rowspan that do not fit on one page: the spanning cell
     * keeps its content in its first row and leaves its column empty below.
     *
     * @param  non-empty-list<TableLine> $rows
     * @param  TableLook                 $look
     * @param  list<TableBox>            $covered columns left empty by the rows above, for `rows` rows
     * @return list<TableBox> those left empty below
     */
    private function writeTallRowGroup(array $rows, array $look, array $covered = []): array
    {
        foreach ($rows as $row) {
            $boxes = [];
            $below = [];

            foreach ($covered as $box) {
                $boxes[] = ['rows' => 1] + $box;
                $below[] = ['rows' => $box['rows'] - 1] + $box;
            }

            foreach ($row['boxes'] as $box) {
                $boxes[] = ['rows' => 1] + $box;
                $below[] = $this->tableBox($box['x'], $box['width'], rows: $box['rows'] - 1);
            }

            $covered = array_values(array_filter($below, static fn (array $box): bool => $box['rows'] > 0));
            $this->writeTableRows([['boxes' => $boxes, 'header' => $row['header']]], $look);
        }

        return $covered;
    }

    /**
     * @param  CellContent $content
     * @return TableBox
     */
    private function tableBox(float $x, float $width, array $content = ['lines' => [], 'images' => []], int $rows = 1): array
    {
        return ['x' => $x, 'width' => $width, 'rows' => $rows, 'content' => $content];
    }

    /**
     * A row taller than a page goes on from page to page.
     *
     * @param TableLine $row
     * @param TableLook $look
     */
    private function writeTallRow(array $row, array $look): void
    {
        $done    = array_fill(0, count($row['boxes']), ['lines' => 0, 'images' => 0]);
        $isFirst = true;

        do {
            $here = $this->cutBoxes($row['boxes'], $done, $this->fullWidthRoom() - 2 * $look['padding']);
            $room = $this->fullWidthRoom($this->notesOfBoxes($here));

            if (! $isFirst || $room < $look['minHeight'] || ($room < 3 * $look['minHeight'] && ! $this->isFreshForTable())) {
                $this->openPageFor(3 * $look['minHeight']);

                $here = $this->cutBoxes($row['boxes'], $done, $this->fullWidthRoom() - 2 * $look['padding']);
                $room = $this->fullWidthRoom($this->notesOfBoxes($here));
            }

            $here    = $this->cutBoxes($row['boxes'], $done, $room - 2 * $look['padding']);
            $height  = $this->tableRowHeights([['boxes' => $here, 'header' => $row['header']]], $look)[0];
            $rest    = false;
            $isFirst = false;

            $this->addFootnotes($this->notesOfBoxes($here));

            foreach ($here as $i => $box) {
                $this->drawTableBox($box, $this->engine->getCursorY(), $height, $row['header'], $look);

                $lines    = $done[$i]['lines'] + count($box['content']['lines']);
                $images   = $done[$i]['images'] + count($box['content']['images']);
                $done[$i] = ['lines' => $lines, 'images' => $images];

                $content = $row['boxes'][$i]['content'];
                $rest    = $rest || $lines < count($content['lines']) || $images < count($content['images']);
            }

            $this->engine->moveCursorY(-$height);
        } while ($rest);
    }

    /**
     * @param  list<TableBox> $boxes
     * @return list<InlineNote>
     */
    private function notesOfBoxes(array $boxes): array
    {
        $notes = [];

        foreach ($boxes as $box) {
            foreach ($box['content']['lines'] as $line) {
                array_push($notes, ...$line['notes']);
            }
        }

        return $notes;
    }

    /**
     * What cells show in the given height — one line or image each at
     * least — of what the previous pages left.
     *
     * @param  list<TableBox>                      $boxes
     * @param  list<array{lines: int, images: int}> $done number of lines and images already drawn
     * @return list<TableBox>
     */
    private function cutBoxes(array $boxes, array $done, float $room): array
    {
        $cut = [];

        foreach ($boxes as $i => $box) {
            ['lines' => $lines, 'images' => $images] = $box['content'];
            ['lines' => $line, 'images' => $image]   = $done[$i];

            $content = ['lines' => [], 'images' => []];
            $height  = 0.0;

            for (; isset($lines[$line]); $line++) {
                $height += $lines[$line]['size'] * self::CELL_LINE_SPACING;

                if ($content['lines'] !== [] && $height > $room) {
                    break;
                }

                $content['lines'][] = $lines[$line];
            }

            for (; ! isset($lines[$line]) && isset($images[$image]); $image++) {
                $height += $images[$image]['height'] + self::CELL_IMAGE_GAP;

                if (($content['lines'] !== [] || $content['images'] !== []) && $height > $room) {
                    break;
                }

                $content['images'][] = $images[$image];
            }

            $cut[] = $this->tableBox($box['x'], $box['width'], $content);
        }

        return $cut;
    }

    /**
     * Each row is as tall as its tallest cell. The last row a cell spans
     * makes up for what the others lack.
     *
     * @param  non-empty-list<TableLine> $rows
     * @param  TableLook                 $look
     * @return non-empty-list<float>
     */
    private function tableRowHeights(array $rows, array $look): array
    {
        $needed  = [];
        $heights = [];

        foreach ($rows as $r => $row) {
            $heights[$r] = $look['minHeight'];

            foreach ($row['boxes'] as $box) {
                $height = 2 * $look['padding'];

                foreach ($box['content']['lines'] as $line) {
                    $height += $line['size'] * self::CELL_LINE_SPACING;
                }

                foreach ($box['content']['images'] as $image) {
                    $height += $image['height'] + self::CELL_IMAGE_GAP;
                }

                if ($box['rows'] === 1) {
                    $heights[$r] = max($heights[$r], $height);
                } else {
                    $needed[] = [$r, $r + $box['rows'] - 1, $height];
                }
            }
        }

        foreach ($needed as [$first, $last, $height]) {
            $missing = $height - array_sum(array_slice($heights, $first, $last - $first + 1));

            if ($missing > 0.0 && isset($heights[$last])) {
                $heights[$last] += $missing;
            }
        }

        return array_values($heights);
    }

    /**
     * @param TableBox  $box
     * @param TableLook $look
     */
    private function drawTableBox(array $box, float $topY, float $height, bool $isHeader, array $look): void
    {
        $background = $isHeader ? $look['headerBg'] : null;

        if ($background !== null || $look['borderColor'] !== null) {
            $this->engine->drawRect(
                $box['x'],
                $topY - $height,
                $box['width'],
                $height,
                $background,
                $look['borderColor'],
                $look['borderWidth'],
            );
        }

        $x     = $box['x'] + $look['padding'];
        $y     = $topY - $look['padding'];
        $width = max(1.0, $box['width'] - 2 * $look['padding']);

        foreach ($box['content']['lines'] as $line) {
            $this->drawSegments($line['segments'], $x, $y - $line['size']);
            $y -= $line['size'] * self::CELL_LINE_SPACING;
        }

        if ($box['content']['lines'] !== []) {
            $y -= $look['padding'];
        }

        foreach ($box['content']['images'] as $image) {
            if (! $this->drawImage($image['bytes'], $x, $y - $image['height'], $image['width'], $image['height'])
                && $image['alt'] !== '') {
                $this->engine->writeWrappedTextAt(
                    text:      $image['alt'],
                    fontName:  self::ALT_FONT,
                    fontSize:  self::ALT_SIZE,
                    x:         $x,
                    yTopLeft:  $this->engine->getPageHeight() - $y,
                    maxWidth:  $width,
                    r:         self::ALT_GREY,
                    g:         self::ALT_GREY,
                    b:         self::ALT_GREY,
                    maxHeight: $image['height'] + self::CELL_IMAGE_GAP,
                    ellipsis:  true,
                );
            }

            $y -= $image['height'] + self::CELL_IMAGE_GAP;
        }
    }

    /* =============================================================
     | TextZone (positioned text frame)
     |============================================================= */

    private function writeTextZone(TextZone $zone, DocumentInterface $document): void
    {
        $bg     = $this->fillColor($zone->getBackgroundColor());
        $border = $this->fillColor($zone->getBorderColor());
        $bw     = $zone->getBorderWidth();

        if ($bg !== null || $border !== null) {
            $this->engine->drawRectTopLeft(
                $zone->getX(),
                $zone->getY(),
                $zone->getWidth(),
                $zone->getHeight(),
                $bg,
                $border,
                $bw > 0 ? $bw : 0.5,
            );
        }

        $padding  = $zone->getPadding();
        $textX    = $zone->getX() + $padding;
        $textTopY = $zone->getY() + $padding;
        $maxWidth = max(0.0, $zone->getWidth() - 2 * $padding);

        $overflow = $zone->getOverflow();
        $hasMaxHeight = $overflow !== TextZone::OVERFLOW_VISIBLE;
        $maxHeight = $hasMaxHeight ? max(0.0, $zone->getHeight() - 2 * $padding) : null;
        $ellipsis  = $overflow === TextZone::OVERFLOW_ELLIPSIS;

        $cursorOffset      = 0.0;
        $prevLineHeightPt  = 0.0;
        $lastNote          = $this->footnoteCounter;
        // Local mirror of lastBlockLineHeight for in-zone stacking —
        // each TextZone is independent so we track its own "tail line"
        // separately and don't pollute the page-level state.

        foreach ($zone->getParagraphs() as $paragraph) {
            $paraStyle       = $paragraph->getStyle();
            $lineSpacing     = $paraStyle?->getLineSpacing() ?? 1.15;
            $spaceAfter      = $paraStyle?->getSpaceAfter() ?? 4.0;
            $spaceBefore     = $paraStyle?->getSpaceBefore() ?? 0.0;
            $align           = $paraStyle?->getAlignment()->value ?? 'left';
            $firstLineIndent = $paraStyle?->getFirstLineIndent() ?? 0.0;

            if ($maxHeight !== null && $cursorOffset >= $maxHeight) {
                break;
            }

            $runs     = array_values($paragraph->getRuns());
            $plainRun = count($runs) === 1 && $this->isPlainRun($runs[0], $document) ? $runs[0] : null;
            $lines    = $this->composeLines($plainRun === null ? $runs : [], $document, max(1.0, $maxWidth), $firstLineIndent, false);

            // Same overlap-prevention logic as writeParagraph(): if the
            // first line's font is much bigger than the previous tail
            // line, push the cursor down enough so its ascender clears
            // the previous baseline. cursorOffset uses top-down
            // coordinates here, so we ADD the reservation.
            if ($prevLineHeightPt > 0.0) {
                $firstStyle = $plainRun?->getStyle() ?? $document->getDefaultTextStyle();
                $ascentPt   = $lines->valid()
                    ? $lines->current()['ascent']
                    : $this->engine->getFontMetrics($this->resolveFontName($firstStyle))['ascender'] * $firstStyle->getFontSize() / 1000.0;
                $cursorOffset += max($spaceBefore, $ascentPt - $prevLineHeightPt);
            } elseif ($spaceBefore > 0.0) {
                $cursorOffset += $spaceBefore;
            }

            if ($plainRun !== null) {
                if ($maxHeight !== null && $cursorOffset >= $maxHeight) {
                    break;
                }

                $style = $this->inlineStyle($plainRun->getStyle() ?? $document->getDefaultTextStyle(), $plainRun->getLink(), false);
                $this->beginInlineStyle($style);

                try {
                    $result = $this->engine->writeWrappedTextAt(
                        text:            $plainRun->getText(),
                        fontName:        $style['font'],
                        fontSize:        $style['size'],
                        x:               $textX,
                        yTopLeft:        $textTopY + $cursorOffset,
                        maxWidth:        $maxWidth,
                        r:               $style['rgb'][0],
                        g:               $style['rgb'][1],
                        b:               $style['rgb'][2],
                        lineSpacing:     $lineSpacing,
                        maxHeight:       $maxHeight !== null ? $maxHeight - $cursorOffset : null,
                        ellipsis:        $ellipsis,
                        align:           $align,
                        letterSpacing:   $style['spacing'],
                        firstLineIndent: $firstLineIndent,
                    );
                } finally {
                    $this->endInlineStyle();
                }

                $cursorOffset    += $result['consumed'];
                $prevLineHeightPt = $style['size'] * $lineSpacing;

                if ($result['truncated']) {
                    break;
                }
            }

            for ($shift = $firstLineIndent; $lines->valid(); $shift = 0.0) {
                $line = $lines->current();
                $lines->next();
                $height = $line['size'] * $lineSpacing;

                if ($maxHeight !== null && $cursorOffset + $height > $maxHeight) {
                    break 2;
                }

                if ($ellipsis && $maxHeight !== null && $lines->valid()
                    && $cursorOffset + $height + $lines->current()['size'] * $lineSpacing > $maxHeight) {
                    $line = $this->withEllipsis($line, $maxWidth);
                }

                $notes    = $this->notesOf($line);
                $lastNote = $notes !== [] ? $notes[count($notes) - 1]['num'] : $lastNote;
                $this->addZoneFootnotes($notes);

                $this->drawLine(
                    $line,
                    $textX + $shift,
                    $this->engine->getPageHeight() - $textTopY - $cursorOffset - $line['size'],
                    $maxWidth - $shift,
                    $align,
                );

                $cursorOffset    += $height;
                $prevLineHeightPt = $height;
            }

            $cursorOffset += $spaceAfter;
        }

        // Notes of the text cut off are not printed: the next one takes
        // their number.
        $this->footnoteCounter = $lastNote;
    }

    /**
     * Drops the last words of a line until '…' fits after what is left.
     *
     * @param  InlineLine $line
     * @return InlineLine
     */
    private function withEllipsis(array $line, float $width): array
    {
        $pieces = $line['pieces'];

        while (($last = array_pop($pieces)) !== null) {
            $text = rtrim($last['text'], ' ');

            if ($text === '' || $last['note'] !== null) {
                continue;
            }

            $end  = $this->piece($text . '…', $last['style']);
            $used = array_sum(array_column($pieces, 'width')) + $end['width'];

            if ($used <= $width || $pieces === []) {
                return ['pieces' => [...$pieces, $end], 'width' => $used, 'last' => true] + $line;
            }
        }

        return $line;
    }

    /* =============================================================
     | Table of contents
     |============================================================= */

    private function writeTableOfContents(TableOfContents $toc, DocumentInterface $document): void
    {
        $entries = $this->tocResolver?->entries($toc->getMaxLevel()) ?? [];

        if ($entries === []) {
            return;
        }

        if ($toc->getTitle() !== '') {
            $this->engine->moveCursorY(-24.0);
            $this->engine->writeWrappedText(
                text:     $toc->getTitle(),
                fontName: 'Helvetica-Bold',
                fontSize: 16.0,
                r:        0.12,
                g:        0.22,
                b:        0.39,
                x:        $this->engine->getColumnOriginX(),
            );
            $this->engine->moveCursorY(-8.0);
        }

        foreach ($entries as $entry) {
            $indent   = $this->capIndent(($entry['level'] - 1) * 14.0);
            $fontSize = $entry['level'] === 1 ? 12.0 : 11.0;
            $fontName = $entry['level'] === 1 ? 'Helvetica-Bold' : 'Helvetica';

            $this->makeRoom($fontSize * 1.4);

            $this->engine->beginLink(null, $entry['anchor']);
            try {
                $this->engine->writeWrappedText(
                    text:        $entry['text'],
                    fontName:    $fontName,
                    fontSize:    $fontSize,
                    r:           0.12,
                    g:           0.22,
                    b:           0.39,
                    lineSpacing: 1.4,
                    maxWidth:    max(1.0, $this->engine->getColumnWidth() - $indent),
                    x:           $this->engine->getColumnOriginX() + $indent,
                );
            } finally {
                $this->engine->endLink();
            }
        }

        $this->engine->moveCursorY(-12.0);
        $this->lastBlockLineHeight = 0.0;
    }

    /* =============================================================
     | Horizontal rule (v0.8.0)
     |============================================================= */

    private function writeHorizontalRule(HorizontalRule $rule, DocumentInterface $document): void
    {
        $this->engine->closeColumns();

        $contentWidth = $this->engine->getContentWidth();
        $width        = $rule->resolveWidth($contentWidth);
        $thickness    = $rule->getThickness();
        $marginBottom = $rule->getMarginBottom();

        // We want the rule to break to a new page if there isn't enough
        // room for it plus its bottom margin. The engine's onNewPage
        // hook (set in layout()) handles chrome repaint and the
        // lastBlockLineHeight reset.
        $totalNeeded = $rule->getMarginTop() + $thickness + $marginBottom;
        if ($totalNeeded > $this->fullWidthRoom()) {
            $this->openPageFor($totalNeeded);
        }

        if ($rule->getMarginTop() > 0) {
            $this->engine->moveCursorY(-$rule->getMarginTop());
        }
        // Horizontal placement uses the engine's ACTUAL left margin
        // (since v0.8.2). Previously this was hardcoded to 40pt, which
        // misaligned the rule with the body text whenever the section's
        // gutter differed from 40pt — e.g. a custom 18mm (≈51pt) gutter
        // would centre the rule 11pt to the LEFT of the title that
        // follows it (because writeWrappedText inherits cursorX = the
        // real marginLeft, while this method assumed 40).
        $contentLeftX = $this->engine->getLeftMargin();
        $x = match ($rule->getAlignment()) {
            Alignment::CENTER => $contentLeftX + max(0.0, ($contentWidth - $width) / 2.0),
            Alignment::RIGHT  => $contentLeftX + max(0.0, $contentWidth - $width),
            default           => $contentLeftX,
        };

        $cursorY  = $this->engine->getCursorY();
        $bottomY  = $cursorY - ($thickness / 2.0);

        [$rr, $gg, $bb] = $this->hexToRgb($rule->getColor());

        // We can't easily call drawHorizontalLine() here (it uses
        // top-left coordinates) because the renderer cursor is in
        // PDF-native bottom-up. Drop down to drawLine() which expects
        // the same convention as cursorY.
        $this->engine->drawColoredLine($x, $bottomY, $x + $width, $bottomY, $thickness, $rr, $gg, $bb);

        // The reservation below only reaches the next paragraph, in the
        // first column: the others need the same clearance.
        if ($this->engine->getColumnCount() > 1) {
            $style = $document->getDefaultTextStyle();
            $ascent = $this->engine->getFontMetrics($this->resolveFontName($style))['ascender'] * $style->getFontSize() / 1000.0;
            $marginBottom = max($marginBottom, $ascent);
        }

        $this->engine->moveCursorY(-($thickness + $marginBottom));
        $this->engine->closeColumns();

        // Trailing-line bookkeeping (v0.8.1): the rule's bottom edge sits
        // exactly `marginBottom` ABOVE the post-rule cursor, so a
        // following paragraph whose ascender > marginBottom would punch
        // through the rule visually. Storing marginBottom here lets
        // reserveAscentFor() compute the right deficit for the NEXT
        // text block — `needed = max(0, ascender - marginBottom)` — and
        // automatically pad spaceBefore so the title's top of glyphs
        // lands exactly at the rule's bottom edge.
        //
        // (The rule's own thickness is excluded on purpose: the rule
        //  line is drawn centred on cursorY+marginBottom+thickness/2, so
        //  the BOTTOM of the rule already sits at cursorY+marginBottom.
        //  Adding thickness back in would over-reserve.)
        $this->lastBlockLineHeight = $marginBottom;
    }

    /**
     * Any colour {@see Color} reads → 0..1 RGB triplet.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private function hexToRgb(string $hex): array
    {
        return Color::toRgb($hex) ?? [0.6, 0.6, 0.6]; // sensible grey fallback
    }

    /**
     * A background colour, or null — nothing painted — when the value is not
     * one: `transparent`, `inherit`, a typo… Any default would hide the text.
     */
    private function fillColor(?string $color): ?string
    {
        $hex = $color !== null ? Color::toHex($color) : null;

        return $hex !== null ? '#' . $hex : null;
    }

    /* =============================================================
     | Images
     |============================================================= */

    private const ALT_FONT = 'Helvetica-Oblique';
    private const ALT_SIZE = 10.0;
    private const ALT_GREY = 0.42;

    /**
     * An image is scaled down to fit between the margins. It stays in its
     * column when it is not wider; the alternative text stands for one that
     * cannot be embedded.
     */
    private function writeImage(Image $image, DocumentInterface $document): void
    {
        $bytes = $this->imageBytes($image);

        if ($bytes === null) {
            return;
        }

        $size = $this->imageSize($image, $bytes);

        if ($size === null) {
            $this->writeImageAlt($image, $document);

            return;
        }

        $scale  = min(1.0, $this->engine->getContentWidth() / $size[0], $this->bodyHeight() / $size[1]);
        $width  = $size[0] * $scale;
        $height = $size[1] * $scale;

        // Rounding must not push an image as tall as the page to a new one.
        $needed = $height - 0.01;

        if ($width <= $this->engine->getColumnWidth() + 0.01) {
            $this->makeRoom($needed);
            $isDrawn = $this->drawImage($bytes, $this->engine->getColumnOriginX(), $this->engine->getCursorY() - $height, $width, $height);
            $this->engine->moveCursorY($isDrawn ? -($height + 10) : 0.0);
        } else {
            $this->engine->closeColumns();

            if ($needed > $this->fullWidthRoom()) {
                $this->openPageFor($needed);
            }

            $isDrawn = $this->drawImage($bytes, $this->engine->getLeftMargin(), $this->engine->getCursorY() - $height, $width, $height);
            $this->engine->moveCursorY($isDrawn ? -($height + 10) : 0.0);
            $this->engine->closeColumns();
        }

        if (! $isDrawn) {
            $this->writeImageAlt($image, $document);
        }
    }

    private function writeImageAlt(Image $image, DocumentInterface $document): void
    {
        if ($image->getAlt() === '') {
            return;
        }

        $style = (clone $document->getDefaultTextStyle())->setItalic()->setColor('#6B7280');
        $this->writeParagraph((new Paragraph())->addRun(new TextRun($image->getAlt(), $style)), $document, 0.0);
    }

    /**
     * Octets d'une image, ou null si elle n'a rien à montrer. Ceux que porte
     * l'élément priment sur `src`, qui n'est alors qu'un nom
     * (« embedded.png ») ; à défaut, seul un fichier qu'{@see ImageSource}
     * autorise est lu — `src` a pu être choisi par l'auteur d'un document
     * converti.
     */
    private function imageBytes(Image $image): ?string
    {
        $data = $image->getData();

        return $data !== null && $data !== '' ? $data : ImageSource::read($image->getSrc());
    }

    /**
     * Size at which an image is drawn before it is fitted to its container
     * (1 px = 1 pt). A dimension the element does not give is derived from
     * the picture, keeping its proportions.
     *
     * @return array{float, float}|null null when the bytes are not a picture
     */
    private function imageSize(Image $image, string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        $width  = (float) max(0, $image->getWidth());
        $height = (float) max(0, $image->getHeight());
        $ratio  = $info[0] / $info[1];

        if ($width <= 0.0 && $height <= 0.0) {
            return [(float) $info[0], (float) $info[1]];
        }

        return [
            $width > 0.0 ? $width : $height * $ratio,
            $height > 0.0 ? $height : $width / $ratio,
        ];
    }

    /**
     * @return bool false when the engine cannot embed the picture (a format
     *              or a corruption GD does not decode): nothing was drawn
     */
    private function drawImage(string $bytes, float $x, float $y, float $width, float $height): bool
    {
        $before = $this->engine->getPageContentLength();
        $this->engine->drawImageData($bytes, $x, $y, $width, $height);

        return $this->engine->getPageContentLength() > $before;
    }
}
