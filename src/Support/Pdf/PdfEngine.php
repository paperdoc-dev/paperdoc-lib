<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

use Paperdoc\Document\Style\PdfProtection;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Color;
use Paperdoc\Support\ImageSource;
use Paperdoc\Support\Text\ArabicShaper;
use Paperdoc\Support\Text\Bidi;

/**
 * Moteur PDF natif sans dépendance tierce.
 *
 * Génère des fichiers PDF valides en implémentant directement
 * la spécification PDF 1.4. Supporte les 14 polices standard,
 * le texte stylisé, les tableaux et les images JPEG/PNG.
 */
class PdfEngine
{
    /** @var PdfObject[] */
    private array $objects = [];

    /**
     * Stream objects, kept as raw payloads until the file is assembled.
     *
     * A stream is encrypted with a key derived from the protection in
     * force when output() runs; pages are flushed and images registered
     * long before that, possibly before setProtection() was even called.
     * `head` and `tail` are the dictionary text around the /Length value,
     * `eol` what separates the payload from `endstream`.
     *
     * @var array<int, array{head: string, tail: string, data: string, eol: string}>
     */
    private array $streams = [];

    private int $objectCounter = 0;

    /** @var int[] Object numbers for each page content */
    private array $pageObjects = [];

    /**
     * Per-page geometry captured at flush time so each page's MediaBox
     * can vary (size & margins set via setPageGeometry()).
     *
     * @var array<int, array{width: float, height: float, marginTop: float, marginRight: float, marginBottom: float, marginLeft: float}>
     */
    private array $pageGeometries = [];

    private int $catalogObj;
    private int $pagesObj;

    private float $pageWidth;
    private float $pageHeight;
    private float $marginTop;
    private float $marginBottom;
    private float $marginLeft;
    private float $marginRight;

    private float $cursorX;
    private float $cursorY;
    private string $currentPageContent = '';

    /** @var array<string, int> Font name => object number */
    private array $fonts = [];

    /** @var array<string, string> Font name => PDF reference (e.g. /F1) */
    private array $fontRefs = [];

    private int $fontCounter = 0;

    /**
     * Polices TrueType embarquées, par alias. Les 14 polices standard sont
     * limitées à WinAnsiEncoding ; embarquer un fichier est la seule façon
     * d'écrire autre chose que du latin-1.
     *
     * @var array<string, TrueTypeFont>
     */
    private array $embeddedFonts = [];

    /**
     * Points de code réellement écrits avec chaque police embarquée, et
     * l'identifiant de glyphe du sous-ensemble qui leur correspond. Sert
     * à bâtir la CMap ToUnicode.
     *
     * @var array<string, array<int, int>>
     */
    private array $embeddedFontCodepoints = [];

    /**
     * Renumérotation des glyphes, par police : ancien identifiant →
     * identifiant dans le sous-ensemble. Attribuée au fil de l'écriture
     * pour que le flux de contenu et la police réduite concordent.
     *
     * @var array<string, array<int, int>>
     */
    private array $embeddedFontGlyphs = [];

    /**
     * Chasse des caractères déjà mesurés, par police embarquée. La mesure
     * est l'opération la plus répétée de la mise en lignes.
     *
     * @var array<string, array<int, int>>
     */
    private array $embeddedFontWidths = [];

    /** @var array<string, int> alias => numéro d'objet Type0 à remplir */
    private array $pendingEmbeddedFonts = [];

    /**
     * Objets dépendants d'une police embarquée, par alias : CIDFont,
     * FontDescriptor, programme de police, CMap ToUnicode. Attribués une
     * fois pour que chaque output() réécrive les mêmes objets au lieu
     * d'en empiler de nouveaux.
     *
     * @var array<string, array{int, int, int, int}>
     */
    private array $embeddedFontObjects = [];

    /** @var array<string, int> Image hash (of the path, or `data:` and the hash of the bytes) => object number */
    private array $images = [];

    /** @var array<string, string> Image hash => PDF reference */
    private array $imageRefs = [];

    private int $imageCounter = 0;

    private string $title    = '';
    private string $creator  = 'Paperdoc';
    private string $author   = '';
    private string $subject  = '';
    private string $keywords = '';
    private ?\DateTimeInterface $creationDate = null;
    private ?\DateTimeInterface $modificationDate = null;

    /**
     * Link annotations recorded for already-flushed pages, indexed by
     * page index (0-based, aligned with $pageObjects). Each record is
     * either `['rect' => [x1,y1,x2,y2], 'uri' => string]` (external
     * URI action) or `['rect' => [...], 'anchor' => string]` (internal
     * GoTo destination, resolved by name at output() time so forward
     * references Just Work).
     *
     * @var array<int, list<array{rect: array{float,float,float,float}, uri?: string, anchor?: string}>>
     */
    private array $pageAnnotations = [];

    /** @var list<array{rect: array{float,float,float,float}, uri?: string, anchor?: string}> */
    private array $currentPageAnnotations = [];

    /**
     * Active link target while text is being emitted. When non-null,
     * every line drawn by emitTextLine() also records a clickable
     * rectangle on the current page — which is what makes multi-line
     * (wrapped) and page-spanning links work without the renderer
     * having to know anything about line geometry.
     *
     * @var array{uri?: string, anchor?: string}|null
     */
    private ?array $activeLink = null;

    /**
     * Named internal destinations: anchor name => 0-based page index
     * and the Y coordinate (PDF bottom-left) the viewport should
     * scroll to. `order` numbers the registrations: a name registered
     * again keeps its place in the array.
     *
     * @var array<string, array{page: int, y: float, order: int}>
     */
    private array $anchors = [];

    private int $anchorRegistrations = 0;

    /**
     * Flat list of document outline (bookmarks panel) entries in
     * reading order. The tree is reconstructed from the levels at
     * output() time.
     *
     * @var list<array{level: int, title: string, page: int, y: float}>
     */
    private array $outlineEntries = [];

    private bool $decoUnderline = false;
    private bool $decoStrikethrough = false;
    private ?string $decoHighlight = null;

    /** Base direction imposed by {@see setParagraphDirection()}. */
    private ?bool $paragraphIsRtl = null;

    private bool $keepLeadingSpaces = false;

    /** @var array<string, array{obj: int, ref: string}> */
    private array $extGStates = [];
    private int $gsCounter = 0;

    private bool $compressStreams = true;
    private ?PdfProtection $protection = null;
    private ?PdfStandardSecurity $security = null;
    private ?string $fileId = null;

    /**
     * Callback fired right after {@see newPage()} has flushed the
     * previous page and reset the cursor — i.e. when a brand-new empty
     * page is ready to receive content. The renderer uses this to
     * repaint the per-page "chrome" (page background, header, footer)
     * on EVERY physical page, including those created mid-paragraph by
     * automatic text overflow in {@see writeWrappedText()}.
     *
     * The hook is NOT called by the constructor's initial newPage()
     * because it is set after construction — callers are expected to
     * paint the chrome of the first page manually (the renderer does).
     *
     * Set to null to disable.
     */
    private ?\Closure $onNewPage = null;

    /**
     * Fired at the start of {@see flushPage()} while the page content
     * stream is still open — used to paint footnotes into the reserved
     * bottom band before the page is sealed.
     */
    private ?\Closure $beforeFlushPage = null;

    /** Extra bottom inset reserved for footnotes (points). */
    private float $reservedBottom = 0.0;

    private int $columnCount = 1;
    private float $columnGap = 18.0;
    private int $currentColumn = 0;
    private float $columnTopY = 0.0;

    /** Where the lowest of the columns already left on this page ends. */
    private float $columnsLowestY = INF;

    /**
     * Coarse per-font average width fallback (1000em units), used only
     * when neither a per-glyph table from {@see Core14Widths::FONTS}
     * nor the requested glyph itself is available. Centring,
     * right-alignment, justification and word wrapping all read from
     * the precise per-glyph table by default — these averages exist
     * just so the engine still produces something for unknown fonts.
     */
    private const CHAR_WIDTHS = [
        'Helvetica' => 550,
        'Helvetica-Bold' => 580,
        'Helvetica-Oblique' => 550,
        'Helvetica-BoldOblique' => 580,
        'Times-Roman' => 500,
        'Times-Bold' => 530,
        'Times-Italic' => 500,
        'Times-BoldItalic' => 530,
        'Courier' => 600,
        'Courier-Bold' => 600,
        'Courier-Oblique' => 600,
        'Courier-BoldOblique' => 600,
        'Symbol' => 500,
        'ZapfDingbats' => 800,
    ];

    /**
     * Characters missing from WinAnsi that have an exact stand-in there:
     * spaces of another width, hyphens and dashes. The other missing
     * characters are drawn as "?" so that the loss is visible, but a "?"
     * in the middle of "1 234,50 €" (whose thousands separator is
     * U+202F for ICU) is a loss of its own making. The spaces that forbid
     * a line break stay no-break spaces.
     */
    private const WINANSI_STAND_INS = [
        "\u{202F}" => "\u{A0}", "\u{2007}" => "\u{A0}",
        "\u{2000}" => ' ', "\u{2001}" => ' ', "\u{2002}" => ' ', "\u{2003}" => ' ', "\u{2004}" => ' ',
        "\u{2005}" => ' ', "\u{2006}" => ' ', "\u{2008}" => ' ', "\u{2009}" => ' ', "\u{200A}" => ' ',
        "\u{205F}" => ' ', "\u{3000}" => ' ',
        "\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-', "\u{2212}" => '-',
        "\u{2015}" => "\u{2014}",
    ];

    /**
     * Characters that act on the text around them and have no appearance
     * of their own: control codes, soft hyphen, zero-width space and
     * joiners, directional marks, variation selectors, byte order mark.
     * A font draws them as a box, a hyphen or a bar.
     */
    private const INVISIBLE_CHARACTERS = '/[\x{00}-\x{08}\x{0E}-\x{1F}\x{7F}\x{AD}\x{034F}\x{061C}\x{180E}'
        . '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}\x{E0000}-\x{E01EF}]/u';

    /** Spaces a tab is worth: a PDF has no tab stops. */
    private const TAB = '    ';

    public function __construct(
        float $pageWidth = 595.28,
        float $pageHeight = 841.89,
        float $marginTop = 40,
        float $marginBottom = 40,
        float $marginLeft = 40,
        float $marginRight = 40,
    ) {
        $this->pageWidth    = $pageWidth;
        $this->pageHeight   = $pageHeight;
        $this->marginTop    = $marginTop;
        $this->marginBottom = $marginBottom;
        $this->marginLeft   = $marginLeft;
        $this->marginRight  = $marginRight;

        $this->catalogObj = $this->allocateObject();
        $this->pagesObj   = $this->allocateObject();

        $this->newPage();
    }

    /* -------------------------------------------------------------
     | Configuration
     |------------------------------------------------------------- */

    public function setTitle(string $title): void { $this->title = $title; }
    public function setCreator(string $creator): void { $this->creator = $creator; }

    /**
     * Content streams are Flate-compressed by default (v1.0.0). Turn
     * off to produce human-readable streams (debugging, diffing).
     */
    public function setCompression(bool $enabled): void { $this->compressStreams = $enabled; }
    public function setAuthor(string $author): void { $this->author = $author; }
    public function setSubject(string $subject): void { $this->subject = $subject; }
    public function setKeywords(string $keywords): void { $this->keywords = $keywords; }
    public function setCreationDate(?\DateTimeInterface $date): void { $this->creationDate = $date; }
    public function setModificationDate(?\DateTimeInterface $date): void { $this->modificationDate = $date; }
    public function setProtection(?PdfProtection $protection): void
    {
        $this->protection = $protection?->isEnabled() ? $protection : null;

        // The handler (and the file identifier its key is derived from)
        // belongs to one protection: output() builds a new one.
        $this->security = null;
        $this->fileId = null;
    }

    /* -------------------------------------------------------------
     | Links, anchors & outline (v1.0.0)
     |------------------------------------------------------------- */

    /**
     * Opens a link scope: every text line emitted until {@see endLink()}
     * records a clickable rectangle on its page. Pass `$uri` for an
     * external URI action, or `$anchor` for an internal jump to a
     * destination registered (before OR after this call) via
     * {@see registerAnchor()}. When both are given, the URI wins.
     */
    public function beginLink(?string $uri, ?string $anchor = null): void
    {
        if ($uri !== null && $uri !== '') {
            $this->activeLink = ['uri' => $uri];
        } elseif ($anchor !== null && $anchor !== '') {
            $this->activeLink = ['anchor' => $anchor];
        } else {
            $this->activeLink = null;
        }
    }

    public function endLink(): void
    {
        $this->activeLink = null;
    }

    /**
     * Text decorations applied to every line emitted until
     * {@see clearTextDecorations()}: real drawn underline / strike
     * lines and a highlight rectangle painted behind the text.
     */
    public function setTextDecorations(
        bool $underline = false,
        bool $strikethrough = false,
        ?string $highlight = null,
    ): void {
        $this->decoUnderline     = $underline;
        $this->decoStrikethrough = $strikethrough;
        $this->decoHighlight     = $highlight;
    }

    public function clearTextDecorations(): void
    {
        $this->setTextDecorations();
    }

    /**
     * Base direction of the paragraph the next texts belong to: true =
     * right-to-left, false = left-to-right, null (default) = deduced from
     * each text.
     *
     * A paragraph has ONE direction, that of its first strong character
     * (UAX #9, P2/P3). The writeWrapped…() methods find it by themselves
     * when they are given the whole paragraph. A caller that draws it in
     * several calls — one per run, one per line of a table cell — is the
     * only one to know it: pass {@see Bidi::paragraphDirection()} of the
     * complete text before the first call, null after the last.
     */
    public function setParagraphDirection(?bool $rightToLeft): void
    {
        $this->paragraphIsRtl = $rightToLeft;
    }

    /**
     * Keep the spaces a text starts with when it is wrapped, as source
     * code needs. By default they are only kept after a line break inside
     * the text: at the very beginning they are usually the space between
     * two runs of a sentence, and would indent the line.
     */
    public function setKeepLeadingSpaces(bool $keep): void
    {
        $this->keepLeadingSpaces = $keep;
    }

    /**
     * Draws a rotated, semi-transparent text centred on the current
     * page — used for document watermarks. Call once per page, right
     * after the page background so it sits under the body content.
     */
    public function drawWatermarkText(
        string $text,
        string $fontName,
        float $fontSize,
        string $color,
        float $opacity,
        float $angleDegrees,
    ): void {
        if ($text === '') {
            return;
        }

        $gsRef   = $this->ensureExtGState(max(0.0, min(1.0, $opacity)));
        $fontRef = $this->ensureFont($fontName);
        [$r, $g, $b] = $this->colorToRgb($color);

        $rad = deg2rad($angleDegrees);
        $cos = cos($rad);
        $sin = sin($rad);
        $width = $this->measureTextWidth($text, $fontName, $fontSize);

        $this->currentPageContent .= "q\n{$gsRef} gs\n";
        $this->currentPageContent .= sprintf(
            "%.4F %.4F %.4F %.4F %.2F %.2F cm\n",
            $cos,
            $sin,
            -$sin,
            $cos,
            $this->pageWidth / 2.0,
            $this->pageHeight / 2.0,
        );
        $this->currentPageContent .= "BT\n";
        $this->currentPageContent .= sprintf("%.2F %.2F %.2F rg\n", $r, $g, $b);
        $this->currentPageContent .= sprintf("%s %.1F Tf\n", $fontRef, $fontSize);
        $this->currentPageContent .= sprintf("%.2F %.2F Td\n", -$width / 2.0, -$fontSize / 3.0);
        $this->currentPageContent .= sprintf("%s Tj\n", $this->showTextOperand($text, $fontName));
        $this->currentPageContent .= "ET\nQ\n";
    }

    private function ensureExtGState(float $alpha): string
    {
        $key = 'gs_' . sprintf('%.2F', $alpha);

        if (! isset($this->extGStates[$key])) {
            $objNum = $this->allocateObject();
            $ref = '/GS' . (++$this->gsCounter);
            $this->objects[$objNum] = new PdfObject($objNum, sprintf(
                '<< /Type /ExtGState /ca %.2F /CA %.2F >>',
                $alpha,
                $alpha,
            ));
            $this->extGStates[$key] = ['obj' => $objNum, 'ref' => $ref];
        }

        return $this->extGStates[$key]['ref'];
    }

    /**
     * Registers a named internal destination at the current cursor
     * position. `$y` (PDF bottom-left coordinate) overrides the
     * default "current baseline plus one line" target — pass the top
     * of the element you want the viewport to scroll to.
     */
    public function registerAnchor(string $name, ?float $y = null): void
    {
        if ($name === '') {
            return;
        }

        $this->anchors[$name] = [
            'page'  => count($this->pageObjects),
            'y'     => $y ?? min($this->pageHeight, $this->cursorY + 14.0),
            'order' => $this->anchorRegistrations++,
        ];
    }

    /**
     * Appends an entry to the document outline (the "bookmarks" panel
     * of PDF viewers). Entries must be added in reading order; the
     * hierarchy is rebuilt from `$level` (1 = top) at output() time.
     */
    public function addOutlineEntry(int $level, string $title, ?float $y = null): void
    {
        if (trim($title) === '') {
            return;
        }

        $this->outlineEntries[] = [
            'level' => max(1, $level),
            'title' => $title,
            'page'  => count($this->pageObjects),
            'y'     => $y ?? min($this->pageHeight, $this->cursorY + 14.0),
        ];
    }

    /**
     * Registers a hook fired on every new page started by the engine,
     * EXCEPT the first one created by the constructor (because at that
     * point no caller has had the chance to register a hook yet).
     *
     * The hook runs AFTER `flushPage()` has stored the previous page
     * and AFTER the cursor has been reset to the top-left of the new
     * page — meaning {@see getCurrentPageNumber()} already returns the
     * new page number and `cursorY` is at its initial value. Anything
     * the hook draws lands on the new page, at the very beginning of
     * its content stream, so a page-background fill emitted by the
     * hook is guaranteed to sit UNDER the body text.
     *
     * Pass `null` to disable a previously-registered hook.
     */
    public function setOnNewPage(?\Closure $callback): void
    {
        $this->onNewPage = $callback;
    }

    public function setBeforeFlushPage(?\Closure $callback): void
    {
        $this->beforeFlushPage = $callback;
    }

    public function setReservedBottom(float $height): void
    {
        $this->reservedBottom = max(0.0, $height);
    }

    public function getReservedBottom(): float
    {
        return $this->reservedBottom;
    }

    /**
     * Configure multi-column body flow. Call after {@see setPageGeometry()}.
     */
    public function setColumns(int $count, float $gap = 18.0): void
    {
        $this->columnCount = max(1, $count);
        $this->columnGap = max(0.0, $gap);
        $this->currentColumn = 0;
        $this->columnTopY = $this->pageHeight - $this->marginTop;
        $this->columnsLowestY = INF;
        $this->cursorX = $this->getColumnOriginX();
    }

    public function getColumnCount(): int
    {
        return $this->columnCount;
    }

    public function getColumnWidth(): float
    {
        if ($this->columnCount <= 1) {
            return $this->getContentWidth();
        }

        $gaps = ($this->columnCount - 1) * $this->columnGap;

        return max(0.0, ($this->getContentWidth() - $gaps) / $this->columnCount);
    }

    public function getColumnOriginX(): float
    {
        return $this->marginLeft + ($this->currentColumn * ($this->getColumnWidth() + $this->columnGap));
    }

    /* -------------------------------------------------------------
     | Page Management
     |------------------------------------------------------------- */

    public function newPage(): void
    {
        if ($this->currentPageContent !== '') {
            $this->flushPage();
        }

        $this->currentPageContent = '';
        $this->currentColumn = 0;
        $this->columnTopY = $this->pageHeight - $this->marginTop;
        $this->columnsLowestY = INF;
        $this->cursorX = $this->getColumnOriginX();
        $this->cursorY = $this->columnTopY;
        $this->reservedBottom = 0.0;

        // Fire the per-page hook AFTER cursor reset so getCurrentPageNumber()
        // already returns the new page index and any drawing the hook does
        // (e.g. page background fill) lands at the head of the content stream
        // — i.e. under the body text drawn next by the caller.
        if ($this->onNewPage !== null) {
            ($this->onNewPage)();
        }
    }

    /**
     * Met à jour la géométrie de la page courante (taille et marges).
     *
     * À appeler juste après {@see newPage()} pour que la nouvelle page
     * adopte les dimensions souhaitées avant d'y écrire quoi que ce soit.
     */
    public function setPageGeometry(
        float $width,
        float $height,
        float $marginTop,
        float $marginRight,
        float $marginBottom,
        float $marginLeft,
    ): void {
        $this->pageWidth    = $width;
        $this->pageHeight   = $height;
        $this->marginTop    = $marginTop;
        $this->marginRight  = $marginRight;
        $this->marginBottom = $marginBottom;
        $this->marginLeft   = $marginLeft;

        $this->cursorX = $this->marginLeft;
        $this->cursorY = $this->pageHeight - $this->marginTop;
        $this->currentColumn = 0;
        $this->columnTopY = $this->cursorY;
        $this->columnsLowestY = INF;
        $this->reservedBottom = 0.0;
    }

    public function getPageWidth(): float  { return $this->pageWidth; }
    public function getPageHeight(): float { return $this->pageHeight; }

    /**
     * Numéro de la page actuellement en cours d'écriture (1-indexé).
     * Tient compte des pages déjà flushées et de la page en cours de
     * remplissage.
     */
    public function getCurrentPageNumber(): int
    {
        $count = count($this->pageObjects);

        // currentPageContent !== '' means we have content on a fresh page
        // that hasn't been flushed yet. That page hasn't been counted in
        // pageObjects, so its number is count+1. When the page is empty
        // (just opened), it's also count+1.
        return $count + 1;
    }

    public function getContentWidth(): float
    {
        return $this->pageWidth - $this->marginLeft - $this->marginRight;
    }

    public function getCursorY(): float { return $this->cursorY; }

    /* -------------------------------------------------------------
     | Page margins — getters (read-only)
     |
     | The setters are bundled into setPageGeometry(); these getters
     | exist so the renderer can place absolute-coordinate elements
     | (tables, images, horizontal rules, …) flush against the actual
     | left/right margins of the current page instead of relying on
     | hardcoded values. Critical for documents with non-default
     | gutters.
     |------------------------------------------------------------- */

    public function getLeftMargin(): float   { return $this->marginLeft; }
    public function getRightMargin(): float  { return $this->marginRight; }
    public function getTopMargin(): float    { return $this->marginTop; }
    public function getBottomMargin(): float { return $this->marginBottom; }

    public function moveCursorY(float $delta): void
    {
        $this->cursorY += $delta;
    }

    public function needsNewPage(float $requiredHeight): bool
    {
        return $this->cursorY - $requiredHeight < ($this->marginBottom + $this->reservedBottom);
    }

    /**
     * Advance to the next column, or start a new page when the last
     * column of the current page is full.
     */
    public function advanceColumnOrPage(): void
    {
        if ($this->columnCount > 1 && $this->currentColumn < $this->columnCount - 1) {
            $this->columnsLowestY = min($this->columnsLowestY, $this->cursorY);
            $this->currentColumn++;
            $this->cursorX = $this->getColumnOriginX();
            $this->cursorY = $this->columnTopY;

            return;
        }

        $this->newPage();
    }

    /**
     * Ends the column flow at the height reached so far: the cursor goes
     * below the lowest column of the page, and the columns start again
     * from there. Call it before AND after a block drawn over the full
     * content width (table, image, rule), which would otherwise cover the
     * columns already filled. Does nothing outside a multi-column flow.
     */
    public function closeColumns(): void
    {
        if ($this->columnCount <= 1) {
            return;
        }

        $this->cursorY = min($this->cursorY, $this->columnsLowestY);
        $this->currentColumn = 0;
        $this->cursorX = $this->getColumnOriginX();
        $this->columnTopY = $this->cursorY;
        $this->columnsLowestY = INF;
    }

    /* -------------------------------------------------------------
     | Page Background (image / color)
     |------------------------------------------------------------- */

    /**
     * Remplit la page entière avec une couleur unie. À appeler juste
     * après newPage() (avant tout autre dessin) pour que le fond reste
     * sous le contenu.
     */
    public function drawPageBackgroundColor(string $color): void
    {
        $this->drawRect(0, 0, $this->pageWidth, $this->pageHeight, $color, null, 0);
    }

    /**
     * Dessine une image en arrière-plan de la page. À appeler tout en
     * début de page (avant tout autre dessin) pour que le fond reste
     * sous le contenu.
     *
     * Le paramètre `$size` calque la sémantique CSS :
     *
     *  - `'cover'`     : l'image remplit la page en préservant son
     *                    ratio ; l'excédent est rogné via un clip path.
     *  - `'contain'`   : l'image tient en entier dans la page en
     *                    préservant son ratio (peut laisser des bandes).
     *  - `'auto'`      : taille naturelle de l'image, centrée (rognée
     *                    si plus grande que la page).
     *  - `'100% 100%'`
     *    ou `'stretch'`: l'image est étirée pour remplir la page sans
     *                    préserver le ratio (comportement historique).
     *
     * Toute autre valeur retombe sur `'100% 100%'`.
     */
    public function drawPageBackgroundImage(string $path, string $size = 'cover'): void
    {
        $this->paintPageBackground(
            fn (float $x, float $y, float $w, float $h) => $this->drawImage($path, $x, $y, $w, $h),
            $this->getImageNaturalSize($path),
            $size,
        );
    }

    /**
     * Same as {@see drawPageBackgroundImage()} for an image held in memory.
     */
    public function drawPageBackgroundImageData(string $bytes, string $size = 'cover'): void
    {
        $info = @getimagesizefromstring($bytes);

        $this->paintPageBackground(
            fn (float $x, float $y, float $w, float $h) => $this->drawImageData($bytes, $x, $y, $w, $h),
            $info === false ? [0, 0] : [$info[0], $info[1]],
            $size,
        );
    }

    /**
     * @param \Closure(float, float, float, float): void $draw
     * @param array{0:int,1:int} $naturalSize
     */
    private function paintPageBackground(\Closure $draw, array $naturalSize, string $size): void
    {
        [$iw, $ih] = $naturalSize;

        // Sans dimensions exploitables, retombe sur l'étirement
        // (comportement précédent — aucune régression possible).
        if ($iw <= 0 || $ih <= 0) {
            $draw(0, 0, $this->pageWidth, $this->pageHeight);

            return;
        }

        [$x, $y, $w, $h, $needsClip] = $this->computeBackgroundPlacement(
            $iw,
            $ih,
            $this->pageWidth,
            $this->pageHeight,
            $size,
        );

        // En mode `cover` ou `auto`, l'image peut déborder. On pose un
        // clip path rectangulaire à la taille de la page pour rogner
        // proprement (équivalent CSS `overflow: hidden` sur la page).
        if ($needsClip) {
            $this->currentPageContent .= "q\n";
            $this->currentPageContent .= sprintf(
                "%.2F %.2F %.2F %.2F re W n\n",
                0.0,
                0.0,
                $this->pageWidth,
                $this->pageHeight,
            );
        }

        $draw($x, $y, $w, $h);

        if ($needsClip) {
            $this->currentPageContent .= "Q\n";
        }
    }

    /**
     * Calcule la position (en coordonnées PDF bottom-left) et la taille
     * cible d'une image de fond selon la stratégie demandée. Renvoie
     * également un drapeau indiquant si un clip path est nécessaire.
     *
     * @return array{0:float,1:float,2:float,3:float,4:bool} [x, y, w, h, needsClip]
     */
    private function computeBackgroundPlacement(
        float $iw,
        float $ih,
        float $pw,
        float $ph,
        string $size,
    ): array {
        $arImg  = $iw / $ih;
        $arPage = $pw / $ph;

        switch ($size) {
            case 'cover':
                if ($arImg > $arPage) {
                    $h = $ph;
                    $w = $h * $arImg;
                } else {
                    $w = $pw;
                    $h = $w / $arImg;
                }
                $x = ($pw - $w) / 2.0;
                $y = ($ph - $h) / 2.0;
                $needsClip = ($w > $pw + 0.01) || ($h > $ph + 0.01);
                break;

            case 'contain':
                if ($arImg > $arPage) {
                    $w = $pw;
                    $h = $w / $arImg;
                } else {
                    $h = $ph;
                    $w = $h * $arImg;
                }
                $x = ($pw - $w) / 2.0;
                $y = ($ph - $h) / 2.0;
                $needsClip = false;
                break;

            case 'auto':
                $w = $iw;
                $h = $ih;
                $x = ($pw - $w) / 2.0;
                $y = ($ph - $h) / 2.0;
                $needsClip = ($w > $pw + 0.01) || ($h > $ph + 0.01);
                break;

            case 'stretch':
            case '100% 100%':
            default:
                return [0.0, 0.0, $pw, $ph, false];
        }

        return [$x, $y, $w, $h, $needsClip];
    }

    /**
     * Lit les dimensions naturelles d'une image (en pixels). Renvoie
     * `[0, 0]` si l'image est illisible.
     *
     * @return array{0:int,1:int}
     */
    private function getImageNaturalSize(string $path): array
    {
        $file = ImageSource::path($path);

        if ($file === null) {
            return [0, 0];
        }

        $info = @getimagesize($file);

        if ($info === false) {
            return [0, 0];
        }

        return [(int) $info[0], (int) $info[1]];
    }

    /* -------------------------------------------------------------
     | Text Operations
     |------------------------------------------------------------- */

    /**
     * Écrit une ligne de texte à la position courante.
     */
    public function writeText(
        string $text,
        string $fontName = 'Helvetica',
        float $fontSize = 12,
        float $r = 0,
        float $g = 0,
        float $b = 0,
    ): void {
        $fontRef = $this->ensureFont($fontName);

        $this->currentPageContent .= "BT\n";
        $this->currentPageContent .= sprintf("%.2F %.2F %.2F rg\n", $r, $g, $b);
        $this->currentPageContent .= sprintf("%s %.1F Tf\n", $fontRef, $fontSize);
        $this->currentPageContent .= sprintf("%.2F %.2F Td\n", $this->cursorX, $this->cursorY);
        $this->currentPageContent .= sprintf("%s Tj\n", $this->showTextOperand($text, $fontName, $this->paragraphIsRtl));
        $this->currentPageContent .= "ET\n";
    }

    /**
     * Écrit du texte avec retour à la ligne automatique.
     *
     * Le paramètre `$align` accepte `left` (défaut), `center`, `right`
     * et `justify`. Pour `justify`, l'espace résiduel est réparti via
     * l'opérateur PDF `Tw` (word spacing) ; la dernière ligne reste
     * alignée à gauche pour ne pas étirer une ligne courte.
     *
     * @return float Hauteur totale consommée
     */
    public function writeWrappedText(
        string $text,
        string $fontName = 'Helvetica',
        float $fontSize = 12,
        float $r = 0,
        float $g = 0,
        float $b = 0,
        float $maxWidth = 0,
        float $lineSpacing = 1.15,
        float $x = 0,
        string $align = 'left',
        float $letterSpacing = 0.0,
        float $firstLineIndent = 0.0,
    ): float {
        $bodyIndent = 0.0;
        if ($x > 0) {
            $bodyIndent = max(0.0, $x - $this->getColumnOriginX());
            $this->cursorX = $this->getColumnOriginX() + $bodyIndent;
        } else {
            $this->cursorX = $this->getColumnOriginX();
        }

        if ($maxWidth <= 0) {
            // Up to the right margin, wherever the text starts. (An indent
            // wider than the column leaves nothing to wrap in.)
            $maxWidth = $this->getColumnWidth() - $bodyIndent;

            if ($maxWidth <= 0) {
                $maxWidth = $this->getColumnWidth();
            }
        }

        // L'origine X de la ligne est figée AVANT la boucle : on veut
        // que toutes les lignes utilisent la même boîte d'alignement
        // (sinon une ligne wrappée hériterait du décalage de la
        // précédente).
        $startX = $this->cursorX;

        // First-line indent: the wrapping engine sees a narrower budget
        // for the first line; the emit phase shifts the first line's
        // X by the same amount. Negative indent (hanging) extends the
        // first line to the LEFT — we don't currently widen the wrap
        // budget for that case (a paragraph with hanging indent is
        // typically used for short list-item style text where wrapping
        // matters less).
        $firstLineMaxWidth = ($firstLineIndent > 0.0)
            ? max(0.0, $maxWidth - $firstLineIndent)
            : $maxWidth;

        $lines       = $this->layOutLines($text, $fontName, $fontSize, $maxWidth, $letterSpacing, $firstLineMaxWidth);
        $lineHeight  = $fontSize * $lineSpacing;
        $totalHeight = 0;
        $isRtl       = $this->paragraphIsRtl ?? Bidi::paragraphDirection($text);

        $fontRef = $this->ensureFont($fontName);

        foreach ($lines as $i => $line) {
            if ($this->needsNewPage($lineHeight)) {
                $this->advanceColumnOrPage();
                $startX = $this->getColumnOriginX() + $bodyIndent;
                $this->cursorX = $startX;
            }

            $isFirstLine = ($i === 0);

            $lineX     = $isFirstLine ? $startX + $firstLineIndent : $startX;
            $lineWidth = $isFirstLine ? $firstLineMaxWidth          : $maxWidth;

            $this->emitTextLine(
                line:          $line['text'],
                fontRef:       $fontRef,
                fontName:      $fontName,
                fontSize:      $fontSize,
                x:             $lineX,
                baselineY:     $this->cursorY,
                maxWidth:      $lineWidth,
                r:             $r,
                g:             $g,
                b:             $b,
                align:         $align,
                isLastLine:    $line['last'],
                isRtl:         $isRtl,
                letterSpacing: $letterSpacing,
            );

            $this->cursorY -= $lineHeight;
            $totalHeight   += $lineHeight;
        }

        $this->cursorX = $this->marginLeft;

        return $totalHeight;
    }

    /* -------------------------------------------------------------
     | Drawing Operations
     |------------------------------------------------------------- */

    public function drawLine(float $x1, float $y1, float $x2, float $y2, float $width = 0.5): void
    {
        $this->currentPageContent .= sprintf("%.2F w\n", $width);
        $this->currentPageContent .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $x1, $y1, $x2, $y2);
    }

    /**
     * Like {@see drawLine()} but emits a stroke-colour change before
     * drawing and resets it to black afterwards. Useful for a single
     * coloured rule without leaking the colour into subsequent ops.
     */
    public function drawColoredLine(
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $width,
        float $r,
        float $g,
        float $b,
    ): void {
        $this->currentPageContent .= sprintf("%.2F %.2F %.2F RG\n", $r, $g, $b);
        $this->drawLine($x1, $y1, $x2, $y2, $width);
        $this->currentPageContent .= "0 0 0 RG\n";
    }

    /**
     * Draws a single coloured horizontal stroke. The y coordinate is
     * interpreted in user/CSS convention (origin at the top-left,
     * grows downwards) for symmetry with `drawImageAt` and
     * `writeWrappedTextAt`.
     */
    public function drawHorizontalLine(
        float $x,
        float $yTopLeft,
        float $width,
        float $thickness,
        string $color,
    ): void {
        [$r, $g, $bcol] = $this->colorToRgb($color);
        $bottomY = $this->pageHeight - $yTopLeft;

        $this->currentPageContent .= sprintf("%.2F %.2F %.2F RG\n", $r, $g, $bcol);
        $this->drawLine($x, $bottomY, $x + $width, $bottomY, $thickness);
        // Reset stroke colour to black so subsequent draws don't inherit it.
        $this->currentPageContent .= "0 0 0 RG\n";
    }

    /* -------------------------------------------------------------
     | Page-content windowing — used by Section vertical alignment
     | (v0.8.0) and any future "wrap an arbitrary slice in a CTM
     | transform" use case.
     |------------------------------------------------------------- */

    /**
     * Returns the current byte length of the in-flight page content
     * stream. Use it to mark a position before rendering a span of
     * elements, then later call {@see wrapPageContentSince()} with
     * that mark to wrap the rendered span in `q ... Q` graphics
     * state and an optional CTM (for translation/rotation).
     */
    public function getPageContentLength(): int
    {
        return strlen($this->currentPageContent);
    }

    /**
     * Wraps the page content emitted since {@see getPageContentLength()}
     * was sampled, by inserting `q\n<prefix>` at the offset and
     * appending `<suffix>\nQ\n` at the tail. Used by the renderer to
     * apply a translation matrix (`1 0 0 1 dx dy cm`) to a section's
     * body when it should be vertically centred or bottom-anchored.
     *
     * The graphics-state push/pop is mandatory: PDF content streams
     * accumulate transforms, so without `q ... Q` the cm would leak
     * into all subsequent content (header, footer, page background of
     * the next page, …).
     */
    public function wrapPageContentSince(int $offset, string $prefix = '', string $suffix = ''): void
    {
        $head = substr($this->currentPageContent, 0, $offset);
        $tail = substr($this->currentPageContent, $offset);

        $this->currentPageContent = $head
            . "q\n"
            . ($prefix !== '' ? rtrim($prefix, "\n") . "\n" : '')
            . $tail
            . ($suffix !== '' ? rtrim($suffix, "\n") . "\n" : '')
            . "Q\n";
    }

    /**
     * Companion of {@see getPageContentLength()} for what is recorded
     * beside the content stream: link rectangles, anchors and outline
     * entries. Take it at the same time, for {@see translateSince()}.
     *
     * @return array{page: int, annotations: int, anchors: int, outline: int}
     */
    public function getMarkState(): array
    {
        return [
            'page'        => count($this->pageObjects),
            'annotations' => count($this->currentPageAnnotations),
            'anchors'     => $this->anchorRegistrations,
            'outline'     => count($this->outlineEntries),
        ];
    }

    /**
     * Moves the link rectangles, anchors and outline entries recorded
     * since `$mark` by `$dy` points. They hold page coordinates that the
     * `cm` of {@see wrapPageContentSince()} does not reach: call it with
     * the same translation. Like the content stream, a mark is only good
     * for the page it was taken on; on another one this does nothing.
     *
     * @param array{page: int, annotations: int, anchors: int, outline: int} $mark
     */
    public function translateSince(array $mark, float $dy): void
    {
        if ($mark['page'] !== count($this->pageObjects)) {
            return;
        }

        foreach ($this->currentPageAnnotations as $i => $annotation) {
            if ($i >= $mark['annotations']) {
                $annotation['rect'][1] += $dy;
                $annotation['rect'][3] += $dy;
                $this->currentPageAnnotations[$i] = $annotation;
            }
        }

        foreach ($this->anchors as $name => $anchor) {
            if ($anchor['order'] >= $mark['anchors']) {
                $this->anchors[$name]['y'] += $dy;
            }
        }

        foreach ($this->outlineEntries as $i => $entry) {
            if ($i >= $mark['outline']) {
                $entry['y'] += $dy;
                $this->outlineEntries[$i] = $entry;
            }
        }
    }

    public function drawRect(
        float $x,
        float $y,
        float $w,
        float $h,
        ?string $fillColor = null,
        ?string $strokeColor = null,
        float $strokeWidth = 0.5,
    ): void {
        $this->currentPageContent .= sprintf("%.2F w\n", $strokeWidth);

        if ($fillColor !== null) {
            [$fr, $fg, $fb] = $this->colorToRgb($fillColor);
            $this->currentPageContent .= sprintf("%.2F %.2F %.2F rg\n", $fr, $fg, $fb);
        }

        if ($strokeColor !== null) {
            [$sr, $sg, $sb] = $this->colorToRgb($strokeColor);
            $this->currentPageContent .= sprintf("%.2F %.2F %.2F RG\n", $sr, $sg, $sb);
        }

        $this->currentPageContent .= sprintf("%.2F %.2F %.2F %.2F re\n", $x, $y, $w, $h);

        if ($fillColor !== null && $strokeColor !== null) {
            $this->currentPageContent .= "B\n";
        } elseif ($fillColor !== null) {
            $this->currentPageContent .= "f\n";
        } else {
            $this->currentPageContent .= "S\n";
        }
    }

    /* -------------------------------------------------------------
     | Image Operations
     |------------------------------------------------------------- */

    /**
     * Draws an image file. Only what {@see ImageSource} allows is read —
     * a regular local image file within the size limit; any other source
     * is skipped, like a missing file.
     */
    public function drawImage(string $path, float $x, float $y, float $w, float $h): void
    {
        $hash = md5($path);

        if (! isset($this->images[$hash])) {
            $data = ImageSource::read($path);

            if ($data === null || ! $this->registerImage($data, $hash)) {
                return;
            }
        }

        $this->placeImage($hash, $x, $y, $w, $h);
    }

    /**
     * Draws an image held in memory, without going through a file. The
     * same bytes are stored once however often they are drawn.
     */
    public function drawImageData(string $bytes, float $x, float $y, float $w, float $h): void
    {
        $hash = 'data:' . md5($bytes);

        if (isset($this->images[$hash]) || $this->registerImage($bytes, $hash)) {
            $this->placeImage($hash, $x, $y, $w, $h);
        }
    }

    private function placeImage(string $hash, float $x, float $y, float $w, float $h): void
    {
        $this->currentPageContent .= "q\n";
        $this->currentPageContent .= sprintf("%.2F 0 0 %.2F %.2F %.2F cm\n", $w, $h, $x, $y);
        $this->currentPageContent .= sprintf("%s Do\n", $this->imageRefs[$hash]);
        $this->currentPageContent .= "Q\n";
    }

    /* -------------------------------------------------------------
     | Text Measurement
     |------------------------------------------------------------- */

    /**
     * Mesure la largeur réelle d'une chaîne dans une police PDF en
     * utilisant la table de métriques per-glyphe Core 14 (générée à
     * partir des AFM URW Base35, métriquement compatibles avec les
     * polices standard PDF). Les calculs de centrage,
     * d'alignement-droit, de justification et de wrapping reposent
     * tous sur cette mesure, donc une bonne précision ici fait
     * littéralement la différence entre un titre centré et un titre
     * « presque centré ».
     *
     * Pipeline :
     *   1. La chaîne UTF-8 est convertie en WinAnsi (cp1252) — c'est
     *      l'encodage qu'on émet réellement dans le PDF, donc c'est
     *      bien sur cette représentation qu'il faut additionner, « ? »
     *      de substitution compris.
     *   2. Pour chaque octet, on lit la largeur dans la table Core 14.
     *   3. Si la police n'est pas dans la table (police custom future)
     *      ou si l'octet n'a pas de largeur (cas .notdef), on retombe
     *      sur la largeur moyenne par police (CHAR_WIDTHS).
     */
    public function measureTextWidth(
        string $text,
        string $fontName,
        float $fontSize,
        float $letterSpacing = 0.0,
    ): float {
        $embedded = $this->embeddedFonts[$fontName] ?? null;

        if ($embedded !== null) {
            // Mesurer les formes réellement dessinées : une lettre arabe
            // médiane n'a pas la chasse de sa forme isolée. Le
            // réordonnancement, lui, ne change pas la largeur totale.
            $codepoints = $embedded->codepoints($this->drawableText(ArabicShaper::shape($text)));
            $units = 0;

            foreach ($codepoints as $codepoint) {
                $units += $this->embeddedFontWidths[$fontName][$codepoint]
                    ??= $embedded->glyphWidth($embedded->glyphForCodepoint($codepoint));
            }

            return $units * $fontSize / 1000.0 + max(0, count($codepoints) - 1) * $letterSpacing;
        }

        $fontTable = Core14Widths::FONTS[$fontName] ?? null;

        $winAnsi = $this->toWinAnsi($this->drawableText($text));

        if ($fontTable === null) {
            $avgWidth = self::CHAR_WIDTHS[$fontName] ?? 550;
            $glyphCount = strlen($winAnsi);
            $base = $glyphCount * $avgWidth * $fontSize / 1000;

            return $base + max(0, $glyphCount - 1) * $letterSpacing;
        }

        $widths   = $fontTable['widths'];
        $units    = 0;
        $len      = strlen($winAnsi);

        for ($i = 0; $i < $len; $i++) {
            $code = ord($winAnsi[$i]);
            $units += $widths[$code];
        }

        $base = $units * $fontSize / 1000.0;

        // Tc is applied between every pair of adjacent glyphs, hence
        // (len - 1) extra advances. Negative letterSpacing shrinks
        // the line.
        return $base + max(0, $len - 1) * $letterSpacing;
    }

    /**
     * Returns vertical metrics for a font in 1000em units. Used by the
     * renderer to reserve enough vertical space when the next paragraph
     * uses a much larger font size than the previous one (otherwise the
     * top of the new glyphs collides with the previous baseline).
     *
     * @return array{ascender:int, descender:int, capHeight:int}
     */
    public function getFontMetrics(string $fontName): array
    {
        $embedded = $this->embeddedFonts[$fontName] ?? null;

        if ($embedded !== null) {
            return [
                'ascender'  => $embedded->getAscender(),
                'descender' => $embedded->getDescender(),
                'capHeight' => $embedded->getCapHeight(),
            ];
        }

        $t = Core14Widths::FONTS[$fontName] ?? null;
        if ($t === null) {
            return ['ascender' => 718, 'descender' => -207, 'capHeight' => 718];
        }

        return [
            'ascender'  => $t['ascender'],
            'descender' => $t['descender'],
            'capHeight' => $t['capHeight'],
        ];
    }

    /**
     * Écrit du texte à une position absolue sans déplacer le curseur.
     */
    public function writeTextAt(
        string $text,
        string $fontName,
        float $fontSize,
        float $x,
        float $y,
        float $r = 0,
        float $g = 0,
        float $b = 0,
    ): void {
        $fontRef = $this->ensureFont($fontName);

        $this->currentPageContent .= "BT\n";
        $this->currentPageContent .= sprintf("%.2F %.2F %.2F rg\n", $r, $g, $b);
        $this->currentPageContent .= sprintf("%s %.1F Tf\n", $fontRef, $fontSize);
        $this->currentPageContent .= sprintf("%.2F %.2F Td\n", $x, $y);
        $this->currentPageContent .= sprintf("%s Tj\n", $this->showTextOperand($text, $fontName, $this->paragraphIsRtl));
        $this->currentPageContent .= "ET\n";
    }

    /**
     * Écrit un bloc de texte avec retour à la ligne automatique dans une
     * largeur donnée, à une position absolue (x, y) où l'origine est le
     * coin supérieur gauche de la page (convention utilisateur/CSS).
     *
     * Si $maxHeight est fourni, les lignes qui dépassent sont tronquées.
     * Si $ellipsis vaut true, la dernière ligne visible reçoit '…' lorsqu'il
     * reste du contenu non rendu.
     *
     * @return array{consumed: float, truncated: bool, totalLines: int, drawnLines: int}
     */
    public function writeWrappedTextAt(
        string $text,
        string $fontName,
        float $fontSize,
        float $x,
        float $yTopLeft,
        float $maxWidth,
        float $r = 0,
        float $g = 0,
        float $b = 0,
        float $lineSpacing = 1.15,
        ?float $maxHeight = null,
        bool $ellipsis = false,
        string $align = 'left',
        float $letterSpacing = 0.0,
        float $firstLineIndent = 0.0,
    ): array {
        $fontRef    = $this->ensureFont($fontName);
        $lineHeight = $fontSize * $lineSpacing;

        $firstLineMaxWidth = ($firstLineIndent > 0.0)
            ? max(0.0, $maxWidth - $firstLineIndent)
            : $maxWidth;

        $lines      = $this->layOutLines($text, $fontName, $fontSize, $maxWidth, $letterSpacing, $firstLineMaxWidth);
        $totalLines = count($lines);
        $isRtl      = $this->paragraphIsRtl ?? Bidi::paragraphDirection($text);

        $consumed   = 0.0;
        $drawn      = 0;
        $truncated  = false;

        foreach ($lines as $i => ['text' => $line, 'last' => $isLastLine]) {
            $topOffset = $i * $lineHeight;

            if ($maxHeight !== null && $topOffset + $lineHeight > $maxHeight) {
                $truncated = true;
                break;
            }

            $isLastDrawable = $maxHeight !== null
                && $i + 1 < $totalLines
                && $topOffset + 2 * $lineHeight > $maxHeight;

            if ($isLastDrawable && $ellipsis) {
                $line = $this->appendEllipsis($line, $fontName, $fontSize, $maxWidth);
                $truncated = true;
            }

            $baselineY = $this->pageHeight - $yTopLeft - $topOffset - $fontSize;

            $isFirstLine = ($i === 0);

            $lineX     = $isFirstLine ? $x + $firstLineIndent : $x;
            $lineWidth = $isFirstLine ? $firstLineMaxWidth     : $maxWidth;

            $this->emitTextLine(
                line:          $line,
                fontRef:       $fontRef,
                fontName:      $fontName,
                fontSize:      $fontSize,
                x:             $lineX,
                baselineY:     $baselineY,
                maxWidth:      $lineWidth,
                r:             $r,
                g:             $g,
                b:             $b,
                align:         $align,
                isLastLine:    $isLastLine || $isLastDrawable,
                isRtl:         $isRtl,
                letterSpacing: $letterSpacing,
            );

            $consumed = $topOffset + $lineHeight;
            $drawn++;
        }

        return [
            'consumed'   => $consumed,
            'truncated'  => $truncated,
            'totalLines' => $totalLines,
            'drawnLines' => $drawn,
        ];
    }

    /**
     * Émet une ligne de texte au content stream PDF en gérant
     * l'alignement horizontal :
     *
     *  - `left`    : la ligne commence à `$x` (comportement par défaut).
     *  - `right`   : la ligne se termine à `$x + $maxWidth`.
     *  - `center`  : la ligne est centrée dans `[x, x+maxWidth]`.
     *  - `justify` : les espaces sont étirés (opérateur `Tw`, ou `TJ`
     *                avec une police embarquée) pour que la ligne occupe
     *                toute la largeur. La dernière ligne d'un paragraphe,
     *                ou avant un retour à la ligne (`$isLastLine`), garde
     *                l'alignement gauche pour ne pas étirer une ligne
     *                courte.
     */
    /**
     * If a justified line ends up needing more than this much extra
     * word-spacing per inter-word gap, we silently fall back to
     * left-alignment for that line. Stretching beyond ~3pt produces
     * the visible "rivers" you can see in cheap typesetting; better to
     * accept a ragged right edge than a galleried look.
     */
    private const JUSTIFY_MAX_EXTRA_TW_PT = 3.0;

    /**
     * Cap on character-spacing assistance for justification, in 1000em
     * units. We split the leftover space between Tw (word spacing) and
     * Tc (character spacing) — Tc is per glyph so even small values
     * compound; we conservatively limit it to 0.10 em (= 1.2pt at 12pt
     * size) so individual letters never look unnaturally pulled apart.
     */
    private const JUSTIFY_MAX_TC_EM = 0.10;

    private function emitTextLine(
        string $line,
        string $fontRef,
        string $fontName,
        float $fontSize,
        float $x,
        float $baselineY,
        float $maxWidth,
        float $r,
        float $g,
        float $b,
        string $align,
        bool $isLastLine,
        ?bool $isRtl,
        float $letterSpacing = 0.0,
    ): void {
        $justified = $align === 'justify' && ! $isLastLine;

        if ($justified) {
            // The right margin is where the last word ends.
            $line = rtrim($line, ' ');
        }

        $lineWidth = $this->measureTextWidth($line, $fontName, $fontSize, $letterSpacing);
        $drawX     = $x;
        $extraTw   = 0.0;
        // The Tc operator we'll actually emit is the SUM of the
        // user-requested letterSpacing (from TextStyle) and any extra
        // character-spacing that justification might add. We emit one
        // Tc, then reset to 0 at the end of the BT/ET block.
        $extraTc   = 0.0;

        switch ($align) {
            case 'right':
                $drawX = $x + max(0.0, $maxWidth - $lineWidth);
                break;
            case 'center':
                $drawX = $x + max(0.0, ($maxWidth - $lineWidth) / 2.0);
                break;
            case 'justify':
                if ($justified && $lineWidth < $maxWidth && $fontSize > 0.0) {
                    [$extraTw, $extraTc] = $this->computeJustifySpacing($line, $fontName, $maxWidth, $lineWidth, $fontSize);
                    // Couldn't reach a reasonable Tw under the threshold —
                    // fall back to left-alignment for this single line so
                    // we don't produce a visually ugly "river".
                    if ($extraTw === null) {
                        $extraTw = 0.0;
                        $extraTc = 0.0;
                    }
                }
                break;
            case 'left':
            default:
                break;
        }

        $totalTc = $extraTc + $letterSpacing;

        $visualWidth = ($extraTw > 0.0 || $extraTc > 0.0) ? $maxWidth : $lineWidth;
        $metrics = $this->getFontMetrics($fontName);

        if ($this->decoHighlight !== null && trim($line) !== '') {
            $this->drawRect(
                $drawX,
                $baselineY + $metrics['descender'] * $fontSize / 1000.0,
                $visualWidth,
                ($metrics['ascender'] - $metrics['descender']) * $fontSize / 1000.0,
                $this->decoHighlight,
            );
        }

        $this->currentPageContent .= "BT\n";
        $this->currentPageContent .= sprintf("%.2F %.2F %.2F rg\n", $r, $g, $b);
        $this->currentPageContent .= sprintf("%s %.1F Tf\n", $fontRef, $fontSize);
        // Tw stretches the single-byte code 32 and nothing else
        // (§9.3.3): the two-byte codes of an embedded font need the space
        // written out between the glyphs instead.
        $usesTw = $extraTw > 0.0 && ! isset($this->embeddedFonts[$fontName]);
        if ($usesTw) {
            $this->currentPageContent .= sprintf("%.3F Tw\n", $extraTw);
        }
        if (abs($totalTc) > 1e-4) {
            $this->currentPageContent .= sprintf("%.3F Tc\n", $totalTc);
        }
        $this->currentPageContent .= sprintf("%.2F %.2F Td\n", $drawX, $baselineY);
        $this->currentPageContent .= $extraTw > 0.0 && ! $usesTw
            ? sprintf("%s TJ\n", $this->showStretchedTextOperand($line, $fontName, $extraTw * 1000.0 / $fontSize, $isRtl))
            : sprintf("%s Tj\n", $this->showTextOperand($line, $fontName, $isRtl));
        if ($usesTw) {
            // Always reset Tw so subsequent text isn't accidentally justified.
            $this->currentPageContent .= "0 Tw\n";
        }
        if (abs($totalTc) > 1e-4) {
            $this->currentPageContent .= "0 Tc\n";
        }
        $this->currentPageContent .= "ET\n";

        if (($this->decoUnderline || $this->decoStrikethrough) && trim($line) !== '') {
            $thickness = max(0.4, $fontSize * 0.055);

            if ($this->decoUnderline) {
                $y = $baselineY - $fontSize * 0.11;
                $this->drawColoredLine($drawX, $y, $drawX + $visualWidth, $y, $thickness, $r, $g, $b);
            }
            if ($this->decoStrikethrough) {
                $y = $baselineY + ($metrics['capHeight'] * $fontSize / 1000.0) / 2.0;
                $this->drawColoredLine($drawX, $y, $drawX + $visualWidth, $y, $thickness, $r, $g, $b);
            }
        }

        // Link scope open? Record a clickable rectangle covering this
        // line on the CURRENT page (annotations follow automatic page
        // breaks for free because they're recorded per in-flight page).
        if ($this->activeLink !== null && trim($line) !== '') {
            $this->currentPageAnnotations[] = $this->activeLink + ['rect' => [
                $drawX,
                $baselineY + $metrics['descender'] * $fontSize / 1000.0,
                $drawX + $visualWidth,
                $baselineY + $metrics['ascender'] * $fontSize / 1000.0,
            ]];
        }
    }

    /**
     * Splits the missing horizontal space between word-spacing (Tw)
     * and character-spacing (Tc), so a justified line doesn't
     * concentrate all of the extra slack on inter-word gaps (which is
     * what creates the visual "rivers" of whitespace classic to cheap
     * justification).
     *
     * Strategy:
     *   1. Try pure word-spacing first (visually preferred).
     *   2. If Tw alone would exceed JUSTIFY_MAX_EXTRA_TW_PT, give part
     *      of the gap to Tc (character spacing). Tc is bounded to
     *      JUSTIFY_MAX_TC_EM × fontSize — beyond that, individual
     *      letters look unnaturally stretched.
     *   3. If even with Tc capped we still need Tw above the threshold,
     *      give up: return [null, 0] and the caller falls back to
     *      left-alignment for this single line.
     *
     * @return array{0:?float,1:float} [Tw_pt, Tc_pt] or [null, 0] when
     *         the line should fall back to flush-left
     */
    private function computeJustifySpacing(string $line, string $fontName, float $maxWidth, float $lineWidth, float $fontSize): array
    {
        // Counted on what is drawn: an invisible character takes no
        // share, and a thin space becomes an ordinary one in WinAnsi.
        $drawn = isset($this->embeddedFonts[$fontName])
            ? $this->drawableText(ArabicShaper::shape($line))
            : strtr($this->drawableText($line), self::WINANSI_STAND_INS);

        $spaces = substr_count($drawn, ' ');
        $glyphs = max(0, mb_strlen($drawn, 'UTF-8') - 1);

        $missing = $maxWidth - $lineWidth;
        if ($missing <= 0.0) {
            return [0.0, 0.0];
        }

        // First, attempt with Tw only.
        if ($spaces > 0) {
            $twOnly = $missing / $spaces;
            if ($twOnly <= self::JUSTIFY_MAX_EXTRA_TW_PT) {
                return [$twOnly, 0.0];
            }
        }

        // Tw alone would be too large. Cap Tw at the threshold and use
        // Tc to absorb the remainder.
        $maxTcPt = self::JUSTIFY_MAX_TC_EM * $fontSize;

        $tw = ($spaces > 0) ? min(self::JUSTIFY_MAX_EXTRA_TW_PT, $missing / $spaces) : 0.0;
        $contributedByTw = $tw * $spaces;
        $remaining       = $missing - $contributedByTw;

        if ($glyphs > 0 && $remaining > 0.0) {
            $tcNeeded = $remaining / $glyphs;
            $tc = min($maxTcPt, max(0.0, $tcNeeded));

            // After applying capped Tc, is the residual gap still too
            // big? If so, this line is just too short to justify
            // gracefully; fall back to flush-left.
            $contributedByTc = $tc * $glyphs;
            if ($contributedByTw + $contributedByTc + 0.5 < $missing) {
                return [null, 0.0];
            }

            return [$tw, $tc];
        }

        // Lonely-word lines (0 spaces, 0 inter-glyph candidates) — never justify.
        return [null, 0.0];
    }

    /**
     * Tronque la fin d'une ligne pour y faire tenir '…' dans la largeur
     * disponible.
     */
    private function appendEllipsis(string $line, string $fontName, float $fontSize, float $maxWidth): string
    {
        $candidate = rtrim($line) . '…';

        while ($candidate !== '…' && $this->measureTextWidth($candidate, $fontName, $fontSize) > $maxWidth) {
            $candidate = mb_substr($candidate, 0, mb_strlen($candidate) - 2) . '…';
        }

        return $candidate;
    }

    /**
     * Dessine un rectangle aux coordonnées top-left (origine page haut-gauche),
     * en convertissant vers la convention PDF interne. Pratique pour
     * encadrer une zone de texte.
     */
    public function drawRectTopLeft(
        float $x,
        float $yTopLeft,
        float $width,
        float $height,
        ?string $fillColor = null,
        ?string $strokeColor = null,
        float $strokeWidth = 0.5,
    ): void {
        $bottomY = $this->pageHeight - $yTopLeft - $height;
        $this->drawRect($x, $bottomY, $width, $height, $fillColor, $strokeColor, $strokeWidth);
    }

    /**
     * Dessine une image aux coordonnées top-left.
     */
    public function drawImageTopLeft(string $path, float $x, float $yTopLeft, float $width, float $height): void
    {
        $bottomY = $this->pageHeight - $yTopLeft - $height;
        $this->drawImage($path, $x, $bottomY, $width, $height);
    }

    /**
     * Lines of a text laid out in `$maxWidth`. A line break in the text
     * (LF, CR, CR LF…) starts a new line, a tab is worth four spaces.
     *
     * @return string[]
     */
    public function wrapText(
        string $text,
        string $fontName,
        float $fontSize,
        float $maxWidth,
        float $letterSpacing = 0.0,
        ?float $firstLineMaxWidth = null,
    ): array {
        return array_column(
            $this->layOutLines($text, $fontName, $fontSize, $maxWidth, $letterSpacing, $firstLineMaxWidth),
            'text',
        );
    }

    /**
     * {@see wrapText()}, each line telling whether it ends there on its
     * own (end of the text, or line break) rather than for lack of room.
     *
     * @return non-empty-list<array{text: string, last: bool}>
     */
    private function layOutLines(
        string $text,
        string $fontName,
        float $fontSize,
        float $maxWidth,
        float $letterSpacing,
        ?float $firstLineMaxWidth,
    ): array {
        $text = str_replace("\t", self::TAB, $text);
        $hardLines = preg_split('/\R/u', $text) ?: preg_split('/\r\n|\r|\n/', $text) ?: [$text];

        // The break at the end of a text ends its last line, it does not
        // open an empty one: a run made of a lone "\n" is one line.
        if (count($hardLines) > 1 && end($hardLines) === '') {
            array_pop($hardLines);
        }

        $lines = [];

        foreach ($hardLines as $index => $hardLine) {
            // For the first emitted line, a possibly tighter budget applies
            // (text-indent shrinks the first line's available width).
            $budget = $index === 0 ? $firstLineMaxWidth ?? $maxWidth : $maxWidth;
            $indent = '';

            if ($index > 0 || $this->keepLeadingSpaces) {
                $indent = substr($hardLine, 0, strspn($hardLine, ' '));
                $indentWidth = $this->measureTextWidth($indent, $fontName, $fontSize, $letterSpacing);

                if ($indentWidth < $budget) {
                    $budget -= $indentWidth;
                } else {
                    $indent = '';
                }
            }

            $wrapped = $this->wrapWords($hardLine, $fontName, $fontSize, $budget, $maxWidth, $letterSpacing);

            if ($wrapped[0] !== '') {
                $wrapped[0] = $indent . $wrapped[0];
            }

            foreach ($wrapped as $i => $line) {
                $lines[] = ['text' => $line, 'last' => $i === count($wrapped) - 1];
            }
        }

        return $lines;
    }

    /**
     * Fills lines with the words of a text without line breaks. Spaces at
     * its beginning are dropped.
     *
     * @return non-empty-list<string>
     */
    private function wrapWords(
        string $text,
        string $fontName,
        float $fontSize,
        float $firstBudget,
        float $restBudget,
        float $letterSpacing,
    ): array {
        $words = explode(' ', $text);
        $lines = [];
        $currentLine = '';

        foreach ($words as $word) {
            $testLine  = $currentLine === '' ? $word : $currentLine . ' ' . $word;
            $testWidth = $this->measureTextWidth($testLine, $fontName, $fontSize, $letterSpacing);
            $budget    = $lines === [] ? $firstBudget : $restBudget;

            if ($testWidth <= $budget) {
                $currentLine = $testLine;

                continue;
            }

            if ($currentLine !== '') {
                $lines[] = $currentLine;
                $currentLine = '';
                $budget = $restBudget;
            }

            if ($this->measureTextWidth($word, $fontName, $fontSize, $letterSpacing) <= $budget) {
                $currentLine = $word;

                continue;
            }

            // Le japonais, le chinois et le thaï ne séparent pas les mots
            // par des espaces : tout le paragraphe arrive ici en un seul
            // « mot ». Sans coupure interne il tenait sur une ligne unique
            // qui débordait de la page. Sert aussi aux URL interminables.
            $pieces = $this->breakOversizedWord(
                $word,
                $fontName,
                $fontSize,
                $letterSpacing,
                $budget,
                $restBudget,
            );

            $currentLine = (string) array_pop($pieces);

            foreach ($pieces as $piece) {
                $lines[] = $piece;
            }
        }

        if ($currentLine !== '') {
            $lines[] = $currentLine;
        }

        return $lines ?: [''];
    }

    /**
     * Découpe un mot plus large que la ligne, sur des limites de groupes
     * de graphèmes — une voyelle thaïe ou une matra devanagari doit rester
     * attachée à sa consonne.
     *
     * @return string[] jamais vide ; seul le dernier élément est incomplet
     */
    private function breakOversizedWord(
        string $word,
        string $fontName,
        float $fontSize,
        float $letterSpacing,
        float $firstBudget,
        float $restBudget,
    ): array {
        preg_match_all('/\X/u', $word, $matches);

        $clusters = $matches[0] ?: [$word];
        $pieces = [];
        $piece = '';

        foreach ($clusters as $cluster) {
            $candidate = $piece . $cluster;
            $budget = $pieces === [] ? $firstBudget : $restBudget;

            // Le test sur $piece garantit au moins un groupe par ligne,
            // sinon un caractère plus large que la ligne bouclerait.
            if ($piece !== ''
                && $this->measureTextWidth($candidate, $fontName, $fontSize, $letterSpacing) > $budget) {
                $pieces[] = $piece;
                $piece = $cluster;

                continue;
            }

            $piece = $candidate;
        }

        $pieces[] = $piece;

        return $pieces;
    }

    /* -------------------------------------------------------------
     | Output
     |------------------------------------------------------------- */

    public function output(): string
    {
        $this->flushPage();

        // The handler must exist before any string is written: the font
        // dictionaries hold strings too (CIDSystemInfo).
        $this->bootstrapSecurity();
        $this->flushEmbeddedFonts();

        // The page tree, annotations, outline, Info and /Encrypt objects
        // built from here on belong to this one file. Kept, they would
        // pile up in the next one — in clear, should a protection be set
        // in between.
        $objects = $this->objects;
        $streams = $this->streams;
        $objectCounter = $this->objectCounter;
        $isBlank = $this->pageObjects === [];

        try {
            if ($isBlank) {
                // Readers refuse a file without pages: a document in which
                // nothing was drawn is one blank page. It belongs to this
                // file only, the first page is still to be written.
                $this->sealPage("\n");
            }

            return $this->assembleDocument();
        } finally {
            if ($isBlank) {
                $this->pageObjects = [];
                $this->pageAnnotations = [];
                $this->pageGeometries = [];
            }

            $this->objects = $objects;
            $this->streams = $streams;
            $this->objectCounter = $objectCounter;
        }
    }

    private function assembleDocument(): string
    {
        $pageCount = count($this->pageObjects);

        // Page object numbers are allocated up-front so internal link
        // destinations and outline entries can reference pages that
        // come AFTER the element that points at them.
        $pageObjNumbers = [];
        foreach ($this->pageObjects as $i => $contentObj) {
            $pageObjNumbers[] = $this->allocateObject();
        }

        foreach ($this->pageObjects as $i => $contentObj) {
            $pageObj = $pageObjNumbers[$i];

            $resourceDict = $this->buildResourceDict($i);

            $geometry = $this->pageGeometries[$i] ?? [
                'width'  => $this->pageWidth,
                'height' => $this->pageHeight,
            ];

            $annots = $this->buildPageAnnotations($i, $pageObjNumbers);

            $this->objects[$pageObj] = new PdfObject($pageObj, sprintf(
                "<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources %s%s >>",
                $this->pagesObj,
                $geometry['width'],
                $geometry['height'],
                $contentObj,
                $resourceDict,
                $annots !== '' ? " /Annots {$annots}" : ''
            ));
        }

        $kids = implode(' ', array_map(fn (int $n) => "{$n} 0 R", $pageObjNumbers));
        $this->objects[$this->pagesObj] = new PdfObject(
            $this->pagesObj,
            "<< /Type /Pages /Kids [{$kids}] /Count {$pageCount} >>"
        );

        $outlinesObj = $this->buildOutlines($pageObjNumbers);

        $this->objects[$this->catalogObj] = new PdfObject(
            $this->catalogObj,
            $outlinesObj !== null
                ? "<< /Type /Catalog /Pages {$this->pagesObj} 0 R /Outlines {$outlinesObj} 0 R /PageMode /UseOutlines >>"
                : "<< /Type /Catalog /Pages {$this->pagesObj} 0 R >>"
        );

        return $this->buildPdf($this->buildInfoObject(), $this->buildEncryptObject());
    }

    /**
     * Builds the /Annots array for a page: one Link annotation object
     * per rectangle recorded while a link scope was open. Internal
     * anchors are resolved by name here — an annotation pointing at an
     * anchor that was never registered is silently dropped (the text
     * itself was still drawn, it just isn't clickable).
     *
     * @param int[] $pageObjNumbers
     * @return string PDF array literal (e.g. "[12 0 R 13 0 R]") or ''
     */
    private function buildPageAnnotations(int $pageIndex, array $pageObjNumbers): string
    {
        $records = $this->pageAnnotations[$pageIndex] ?? [];

        if ($records === []) {
            return '';
        }

        $refs = [];

        foreach ($records as $record) {
            $objNum = $this->allocateObject();
            [$x1, $y1, $x2, $y2] = $record['rect'];
            $rect = sprintf('[%.2F %.2F %.2F %.2F]', $x1, $y1, $x2, $y2);

            if (isset($record['uri'])) {
                $target = sprintf(
                    '/A << /S /URI /URI %s >>',
                    $this->formatLiteralString($record['uri'], $objNum)
                );
            } else {
                $anchor = $this->anchors[$record['anchor'] ?? ''] ?? null;
                if ($anchor === null || ! isset($pageObjNumbers[$anchor['page']])) {
                    continue;
                }
                $target = sprintf(
                    '/Dest [%d 0 R /XYZ null %.2F null]',
                    $pageObjNumbers[$anchor['page']],
                    $anchor['y']
                );
            }

            $this->objects[$objNum] = new PdfObject($objNum, sprintf(
                "<< /Type /Annot /Subtype /Link /Rect %s /Border [0 0 0] %s >>",
                $rect,
                $target
            ));
            $refs[] = "{$objNum} 0 R";
        }

        return $refs === [] ? '' : '[' . implode(' ', $refs) . ']';
    }

    /**
     * Builds the document outline tree (the "bookmarks" panel) from
     * the flat, reading-ordered entry list. Returns the root Outlines
     * object number, or null when no entry was registered.
     *
     * Levels deeper than `parent level + 1` are clamped (an H4 right
     * after an H2 becomes a direct child of the H2) so the tree stays
     * well-formed whatever the heading sequence.
     *
     * @param int[] $pageObjNumbers
     */
    private function buildOutlines(array $pageObjNumbers): ?int
    {
        if ($this->outlineEntries === []) {
            return null;
        }

        $rootObj = $this->allocateObject();
        $items = $this->materializeOutlineItems();
        $topLevel = [];

        foreach ($items as $idx => $item) {
            if ($item['parent'] === null) {
                $topLevel[] = $idx;
            }

            $pageObj = $pageObjNumbers[$item['page']] ?? $pageObjNumbers[0];

            $dict = sprintf(
                '<< /Title %s /Parent %d 0 R /Dest [%d 0 R /XYZ null %.2F null]',
                $this->formatTextString($item['title'], $item['obj']),
                $item['parent'] !== null ? $items[$item['parent']]['obj'] : $rootObj,
                $pageObj,
                $item['y']
            );

            if ($item['prev'] !== null) {
                $dict .= sprintf(' /Prev %d 0 R', $items[$item['prev']]['obj']);
            }
            if ($item['next'] !== null) {
                $dict .= sprintf(' /Next %d 0 R', $items[$item['next']]['obj']);
            }
            if ($item['children'] !== []) {
                $firstChildIdx = $item['children'][0];
                $lastChildIdx = $item['children'][count($item['children']) - 1];
                $first = $items[$firstChildIdx]['obj'];
                $last  = $items[$lastChildIdx]['obj'];
                // Negative count = children are collapsed by default.
                $dict .= sprintf(' /First %d 0 R /Last %d 0 R /Count %d', $first, $last, count($item['children']));
            }

            $dict .= ' >>';

            $this->objects[$item['obj']] = new PdfObject($item['obj'], $dict);
        }

        $firstTop = $items[$topLevel[0]]['obj'];
        $lastTop  = $items[$topLevel[count($topLevel) - 1]]['obj'];

        $this->objects[$rootObj] = new PdfObject($rootObj, sprintf(
            '<< /Type /Outlines /First %d 0 R /Last %d 0 R /Count %d >>',
            $firstTop,
            $lastTop,
            count($topLevel)
        ));

        return $rootObj;
    }

    /**
     * @return list<array{obj: int, title: string, page: int, y: float, parent: int|null, children: list<int>, prev: int|null, next: int|null}>
     */
    private function materializeOutlineItems(): array
    {
        /** @var list<int> $objs */
        $objs = [];
        /** @var list<string> $titles */
        $titles = [];
        /** @var list<int> $pages */
        $pages = [];
        /** @var list<float> $ys */
        $ys = [];
        /** @var list<int|null> $parents */
        $parents = [];
        /** @var list<list<int>> $children */
        $children = [];
        /** @var list<int|null> $prevs */
        $prevs = [];
        /** @var list<int|null> $nexts */
        $nexts = [];
        /** @var array<int, int> $stack */
        $stack = [];

        foreach ($this->outlineEntries as $entry) {
            $idx = count($objs);
            $depth = min($entry['level'], count($stack) + 1);
            $parentIdx = $depth > 1 ? ($stack[$depth - 1] ?? null) : null;

            $objs[] = $this->allocateObject();
            $titles[] = $entry['title'];
            $pages[] = $entry['page'];
            $ys[] = $entry['y'];
            $parents[] = $parentIdx;
            $children[] = [];
            $prevs[] = null;
            $nexts[] = null;

            if ($parentIdx !== null) {
                $siblings = $children[$parentIdx];
                if ($siblings !== []) {
                    $prevIdx = $siblings[array_key_last($siblings)];
                    $prevs[$idx] = $prevIdx;
                    $nexts[$prevIdx] = $idx;
                }
                $children[$parentIdx][] = $idx;
            } else {
                for ($j = $idx - 1; $j >= 0; $j--) {
                    if ($parents[$j] === null) {
                        $prevs[$idx] = $j;
                        $nexts[$j] = $idx;
                        break;
                    }
                }
            }

            $stack = array_slice($stack, 0, $depth - 1, true);
            $stack[$depth] = $idx;
        }

        $items = [];
        foreach ($objs as $idx => $obj) {
            $items[] = [
                'obj'      => $obj,
                'title'    => $titles[$idx],
                'page'     => $pages[$idx],
                'y'        => $ys[$idx],
                'parent'   => $parents[$idx],
                'children' => $children[$idx],
                'prev'     => $prevs[$idx],
                'next'     => $nexts[$idx],
            ];
        }

        return $items;
    }

    /**
     * Builds the /Info dictionary from the typed metadata setters.
     * Empty fields are omitted so a minimal document keeps a minimal
     * Info dict.
     */
    private function buildInfoObject(): int
    {
        $entries = [];
        $infoObj = $this->allocateObject();

        if ($this->title !== '') {
            $entries[] = sprintf('/Title %s', $this->formatTextString($this->title, $infoObj));
        }
        if ($this->author !== '') {
            $entries[] = sprintf('/Author %s', $this->formatTextString($this->author, $infoObj));
        }
        if ($this->subject !== '') {
            $entries[] = sprintf('/Subject %s', $this->formatTextString($this->subject, $infoObj));
        }
        if ($this->keywords !== '') {
            $entries[] = sprintf('/Keywords %s', $this->formatTextString($this->keywords, $infoObj));
        }

        $entries[] = sprintf('/Creator %s', $this->formatTextString($this->creator, $infoObj));
        $entries[] = sprintf('/Producer %s', $this->formatTextString('Paperdoc PHP Library', $infoObj));

        $creation = $this->creationDate?->format('YmdHis') ?? date('YmdHis');
        $entries[] = sprintf('/CreationDate %s', $this->formatLiteralString("D:{$creation}", $infoObj));

        if ($this->modificationDate !== null) {
            $entries[] = sprintf('/ModDate %s', $this->formatLiteralString('D:' . $this->modificationDate->format('YmdHis'), $infoObj));
        }

        $this->objects[$infoObj] = new PdfObject($infoObj, '<< ' . implode(' ', $entries) . ' >>');

        return $infoObj;
    }

    /**
     * Escapes a byte string for a PDF literal string WITHOUT charset
     * conversion — used for URIs, which must keep their original bytes
     * (they are typically ASCII / percent-encoded already).
     *
     * A bare carriage return is escaped as well: inside a literal string
     * a reader turns CR and CR LF into a single LF (§7.3.4.2).
     */
    private function escapePdfLiteral(string $text): string
    {
        return str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', '\\r'], $text);
    }

    private function bootstrapSecurity(): void
    {
        if ($this->protection === null) {
            $this->security = null;
            $this->fileId = null;

            return;
        }

        if ($this->security !== null) {
            return;
        }

        $seed = $this->title . '|' . $this->creator . '|' . microtime(true) . '|' . random_int(0, PHP_INT_MAX);
        $this->fileId = md5($seed, true);
        $this->security = new PdfStandardSecurity($this->protection, $this->fileId);
    }

    private function buildEncryptObject(): ?int
    {
        if ($this->security === null) {
            return null;
        }

        $encryptObj = $this->allocateObject();
        $this->objects[$encryptObj] = $this->security->buildEncryptDictionary($encryptObj);

        return $encryptObj;
    }

    /**
     * A PDF *text string* (Info entries, bookmark titles): see
     * {@see PdfDocEncoding::textString()}. Not the WinAnsi bytes of a
     * content stream, which only a font gives a meaning to.
     */
    private function formatTextString(string $text, int $objectNumber): string
    {
        $bytes = PdfDocEncoding::textString($text);

        if ($this->security !== null || ! str_starts_with($bytes, "\xFE\xFF")) {
            return $this->formatLiteralString($bytes, $objectNumber);
        }

        // UTF-16 code units routinely contain the bytes of ( ) and \
        // (U+5929 is 59 29). Octal escapes leave no delimiter byte in
        // the string, so even a parser that stops at the first ")" reads
        // it whole.
        return '(' . strtr($bytes, [
            '\\' => '\\134',
            '('  => '\\050',
            ')'  => '\\051',
            "\r" => '\\015',
            "\n" => '\\012',
        ]) . ')';
    }

    /**
     * Writes the string VALUE given: escaping belongs to the literal
     * notation only. An encrypted string is written in hexadecimal, and
     * escaping it first would make the backslashes part of the value.
     */
    private function formatLiteralString(string $bytes, int $objectNumber): string
    {
        if ($this->security === null) {
            return '(' . $this->escapePdfLiteral($bytes) . ')';
        }

        return '<' . bin2hex($this->security->encryptString($bytes, $objectNumber)) . '>';
    }

    /**
     * @throws RendererException when the file cannot be written
     */
    public function save(string $filename): void
    {
        $pdf = $this->output();

        // Silenced because the exception says it: a PHP warning would only
        // say it twice.
        if (@file_put_contents($filename, $pdf) === false) {
            throw new RendererException("Impossible d'écrire le fichier : {$filename}");
        }
    }

    /* -------------------------------------------------------------
     | Internal: Object Management
     |------------------------------------------------------------- */

    private function allocateObject(): int
    {
        return ++$this->objectCounter;
    }

    /**
     * Registers a stream object. `$data` is the payload as it must reach
     * the reader once decrypted: already compressed when the dictionary
     * says so (compress first, encrypt last).
     */
    private function addStream(int $objectNumber, string $head, string $tail, string $data, string $eol): void
    {
        $this->streams[$objectNumber] = ['head' => $head, 'tail' => $tail, 'data' => $data, 'eol' => $eol];
    }

    /**
     * @param array{head: string, tail: string, data: string, eol: string} $stream
     */
    private function renderStream(int $objectNumber, array $stream): string
    {
        $data = $stream['data'];
        $eol  = $stream['eol'];

        if ($this->security !== null) {
            $data = $this->security->encryptString($data, $objectNumber);
            // Ciphertext ends on any byte: never rely on the payload's
            // own last line feed to separate it from the keyword.
            $eol = "\n";
        }

        return sprintf(
            "%d 0 obj\n%s%d%s\nstream\n%s%sendstream\nendobj",
            $objectNumber,
            $stream['head'],
            strlen($data),
            $stream['tail'],
            $data,
            $eol,
        );
    }

    private function flushPage(): void
    {
        if ($this->currentPageContent === '') {
            return;
        }

        if ($this->beforeFlushPage !== null) {
            ($this->beforeFlushPage)();
        }

        $this->sealPage($this->currentPageContent);
        $this->currentPageContent = '';
    }

    private function sealPage(string $content): void
    {
        $streamObj = $this->allocateObject();

        if ($this->compressStreams) {
            $data = gzcompress($content, 6);
            if ($data === false) {
                throw new RendererException('Failed to compress PDF page stream.');
            }
            $this->addStream($streamObj, '<< /Length ', ' /Filter /FlateDecode >>', $data, "\n");
        } else {
            $this->addStream($streamObj, '<< /Length ', ' >>', $content, '');
        }

        $this->pageObjects[] = $streamObj;
        $this->pageAnnotations[] = $this->currentPageAnnotations;
        $this->currentPageAnnotations = [];
        $this->pageGeometries[] = [
            'width'        => $this->pageWidth,
            'height'       => $this->pageHeight,
            'marginTop'    => $this->marginTop,
            'marginRight'  => $this->marginRight,
            'marginBottom' => $this->marginBottom,
            'marginLeft'   => $this->marginLeft,
        ];
    }

    private function buildResourceDict(int $pageIndex): string
    {
        $fontEntries = [];
        foreach ($this->fontRefs as $name => $ref) {
            $objNum = $this->fonts[$name];
            $fontEntries[] = "{$ref} {$objNum} 0 R";
        }

        $fontDict = '<< ' . implode(' ', $fontEntries) . ' >>';

        // Keyed by name: one picture may be known under several paths.
        $imageEntries = [];
        foreach ($this->imageRefs as $hash => $ref) {
            $objNum = $this->images[$hash];
            $imageEntries[$ref] = "{$ref} {$objNum} 0 R";
        }

        $dict = "/Font {$fontDict}";

        if (! empty($imageEntries)) {
            $dict .= ' /XObject << ' . implode(' ', $imageEntries) . ' >>';
        }

        if ($this->extGStates !== []) {
            $gsEntries = array_map(
                static fn (array $gs): string => "{$gs['ref']} {$gs['obj']} 0 R",
                array_values($this->extGStates),
            );
            $dict .= ' /ExtGState << ' . implode(' ', $gsEntries) . ' >>';
        }

        return "<< {$dict} >>";
    }

    /**
     * Rend une police TrueType disponible sous $alias. Le texte rendu avec
     * cet alias est encodé en identifiants de glyphes, ce qui lève la
     * limite du latin-1 des 14 polices standard.
     *
     * La bibliothèque ne livre aucune donnée de police : c'est à l'appelant
     * de fournir le fichier, et de s'assurer que sa licence en autorise
     * l'incorporation dans un document.
     *
     * @throws RendererException si le fichier n'est pas un TrueType exploitable
     */
    public function registerTrueTypeFont(string $alias, string $filename, int $fontIndex = 0): void
    {
        $this->embeddedFonts[$alias] = TrueTypeFont::fromFile($filename, $fontIndex);
        unset($this->embeddedFontWidths[$alias]);
    }

    public function hasEmbeddedFont(string $alias): bool
    {
        return isset($this->embeddedFonts[$alias]);
    }

    private function ensureFont(string $fontName): string
    {
        if (isset($this->fontRefs[$fontName])) {
            return $this->fontRefs[$fontName];
        }

        $objNum = $this->allocateObject();
        $this->fonts[$fontName] = $objNum;

        $ref = '/F' . (++$this->fontCounter);
        $this->fontRefs[$fontName] = $ref;

        if (isset($this->embeddedFonts[$fontName])) {
            // Le contenu n'est écrit qu'à output() : la CMap ToUnicode a
            // besoin de connaître tous les points de code employés, or on
            // est ici au premier usage, avant que le texte ne soit émis.
            $this->pendingEmbeddedFonts[$fontName] = $objNum;

            return $ref;
        }

        $this->objects[$objNum] = new PdfObject(
            $objNum,
            sprintf(
                "<< /Type /Font /Subtype /Type1 /BaseFont /%s /Encoding /WinAnsiEncoding >>",
                $this->escapePdfName($fontName)
            )
        );

        return $ref;
    }

    /**
     * Graphe d'objets d'une police embarquée : Type0 (Identity-H) →
     * CIDFontType2 → FontDescriptor → FontFile2, plus un CMap ToUnicode
     * pour que le texte reste sélectionnable et extractible.
     */
    private function flushEmbeddedFonts(): void
    {
        // Rewritten on every output(): the subset, the CMap and the
        // encrypted strings all depend on what was drawn and on the
        // protection in force by then.
        foreach ($this->pendingEmbeddedFonts as $alias => $objNum) {
            $this->writeEmbeddedFontObjects($objNum, $this->embeddedFonts[$alias], $alias);
        }
    }

    private function writeEmbeddedFontObjects(int $type0Obj, TrueTypeFont $font, string $alias): void
    {
        [$cidObj, $descriptorObj, $fileObj, $toUnicodeObj] = $this->embeddedFontObjects[$alias] ??= [
            $this->allocateObject(),
            $this->allocateObject(),
            $this->allocateObject(),
            $this->allocateObject(),
        ];

        $name = $this->escapePdfName($font->getPostScriptName());
        [$x0, $y0, $x1, $y1] = $font->getBoundingBox();

        // Réduire la police aux seuls glyphes employés : embarquer le
        // fichier entier coûte 423 Ko en latin et plus de 4 Mo en CJK,
        // quelle que soit la quantité de texte réellement écrite.
        $subsetter = new TrueTypeSubset($font);
        $glyphMap = $this->embeddedFontGlyphs[$alias] ?? [0 => 0];
        $isCff = $font->isCff();

        if (! $isCff && $subsetter->isSupported()) {
            $glyphMap = $subsetter->closeOverComponents($glyphMap);
            $raw = $subsetter->build($glyphMap);

            // Two subsets of a font hold different glyphs under the same
            // codes: the tag tells a reader, or a tool that merges files,
            // not to take one for the other (§9.6.4).
            $name = strtr(substr(md5($raw), 0, 6), '0123456789abcdef', 'ABCDEFGHIJKLMNOP') . '+' . $name;
        } else {
            // Contours CFF : les découper demanderait de réécrire le CFF
            // lui-même. On embarque le fichier tel quel, identifiants de
            // glyphes d'origine compris.
            $raw = $font->getStandaloneData();
        }

        $this->objects[$type0Obj] = new PdfObject($type0Obj, sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H '
            . '/DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $name,
            $cidObj,
            $toUnicodeObj,
        ));

        // Un CFF s'embarque en CIDFontType0 : le PDF prend alors les CID
        // pour des indices de glyphes, ce que fait déjà Identity-H.
        $this->objects[$cidObj] = new PdfObject($cidObj, sprintf(
            '<< /Type /Font /Subtype /%s /BaseFont /%s '
            . '/CIDSystemInfo << /Registry %s /Ordering %s /Supplement 0 >> '
            . '/FontDescriptor %d 0 R /DW 1000 /W %s%s >>',
            $isCff ? 'CIDFontType0' : 'CIDFontType2',
            $name,
            $this->formatLiteralString('Adobe', $cidObj),
            $this->formatLiteralString('Identity', $cidObj),
            $descriptorObj,
            $this->buildCidWidthArray($font, $glyphMap),
            $isCff ? '' : ' /CIDToGIDMap /Identity',
        ));

        $this->objects[$descriptorObj] = new PdfObject($descriptorObj, sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags %d /FontBBox [%d %d %d %d] '
            . '/ItalicAngle %d /Ascent %d /Descent %d /CapHeight %d /StemV 80 /%s %d 0 R >>',
            $name,
            $font->getFlags(),
            $x0,
            $y0,
            $x1,
            $y1,
            $font->getItalicAngle(),
            $font->getAscender(),
            $font->getDescender(),
            $font->getCapHeight(),
            $isCff ? 'FontFile3' : 'FontFile2',
            $fileObj,
        ));

        $tail = $isCff ? ' /Subtype /OpenType' : sprintf(' /Length1 %d', strlen($raw));

        if ($this->compressStreams) {
            $deflated = gzcompress($raw, 6);

            if ($deflated !== false) {
                $raw = $deflated;
                $tail .= ' /Filter /FlateDecode';
            }
        }

        $this->addStream($fileObj, '<< /Length ', $tail . ' >>', $raw, "\n");

        $this->addStream($toUnicodeObj, '<< /Length ', ' >>', $this->buildToUnicodeCMap($font, $alias), "\n");
    }

    /**
     * Tableau /W : les glyphes dont la chasse diffère de /DW 1000. Écrit
     * en plages consécutives pour ne pas gonfler le fichier.
     *
     * @param array<int, int> $glyphMap ancien identifiant → nouveau
     */
    private function buildCidWidthArray(TrueTypeFont $font, array $glyphMap): string
    {
        // Les identifiants du sous-ensemble, dans l'ordre.
        $byNewGid = array_flip($glyphMap);
        ksort($byNewGid);

        // Seuls les glyphes dont la chasse diffère du /DW ont besoin d'une
        // entrée.
        $widths = [];

        foreach ($byNewGid as $gid => $oldGid) {
            $width = $font->glyphWidth($oldGid);

            if ($width !== 1000) {
                $widths[$gid] = $width;
            }
        }

        $entries = [];
        $runStart = null;
        $expected = null;
        $run = [];

        foreach ($widths as $gid => $width) {
            // Une plage « C [w1 w2 …] » attribue ses largeurs à des CID
            // consécutifs. Ils le sont dans un sous-ensemble, mais épars
            // pour une police CFF embarquée telle quelle : rompre la plage
            // évite d'attribuer les largeurs aux mauvais glyphes.
            if ($runStart !== null && $gid !== $expected) {
                $entries[] = $runStart . ' [' . implode(' ', $run) . ']';
                $runStart = null;
                $run = [];
            }

            $runStart ??= $gid;
            $run[] = $width;
            $expected = $gid + 1;
        }

        if ($runStart !== null) {
            $entries[] = $runStart . ' [' . implode(' ', $run) . ']';
        }

        return '[' . implode(' ', $entries) . ']';
    }

    /**
     * CMap ToUnicode : sans elle le texte du PDF n'est qu'une suite
     * d'identifiants de glyphes, illisible pour un copier-coller comme
     * pour un extracteur.
     */
    private function buildToUnicodeCMap(TrueTypeFont $font, string $alias): string
    {
        // Fonts draw several characters with one glyph (space and no-break
        // space, hyphen and soft hyphen). A code has a single meaning, the
        // ordinary character: the one with the lowest code point.
        $meanings = [];

        foreach ($this->embeddedFontCodepoints[$alias] ?? [] as $codepoint => $gid) {
            $meanings[$gid] = min($codepoint, $meanings[$gid] ?? $codepoint);
        }

        ksort($meanings);
        $pairs = [];

        foreach ($meanings as $gid => $codepoint) {
            $value = '';

            // The shaped forms of the Arabic letters stand for the letters
            // that were typed. The page is written in visual order, which
            // readers reverse: a lam-alef has to be reversed as well.
            foreach (array_reverse(ArabicShaper::baseCodepoints($codepoint)) as $letter) {
                if ($letter > 0xFFFF) {
                    // Hors BMP : paire de substitution UTF-16BE
                    $adjusted = $letter - 0x10000;
                    $value .= sprintf('%04X%04X', 0xD800 + ($adjusted >> 10), 0xDC00 + ($adjusted & 0x3FF));
                } else {
                    $value .= sprintf('%04X', $letter);
                }
            }

            $pairs[] = sprintf('<%04X> <%s>', $gid, $value);
        }

        $body = '';

        // bfchar n'accepte que 100 entrées par bloc (PDF 1.7 §9.10.3).
        foreach (array_chunk($pairs, 100) as $chunk) {
            $body .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }

        return "/CIDInit /ProcSet findresource begin\n"
            . "12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . $body
            . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
    }


    /**
     * Enregistre l'image comme XObject DCT, avec son masque de
     * transparence s'il y en a un. N'écrit jamais de référence partielle :
     * faux si l'image n'est pas exploitable.
     */
    private function registerImage(string $data, string $hash): bool
    {
        // One XObject per picture, whatever the number of paths (or of
        // copies in memory) it is reached through.
        $contentHash = 'data:' . md5($data);

        if (! isset($this->images[$contentHash])) {
            $image = PdfImage::fromBytes($data);

            if ($image === null) {
                return false;
            }

            $this->images[$contentHash] = $this->addImageObjects($image);
            $this->imageRefs[$contentHash] = '/Im' . (++$this->imageCounter);
        }

        $this->images[$hash] = $this->images[$contentHash];
        $this->imageRefs[$hash] = $this->imageRefs[$contentHash];

        return true;
    }

    /**
     * @return int object number of the image XObject
     */
    private function addImageObjects(PdfImage $image): int
    {
        $objNum = $this->allocateObject();
        $extra = $image->inverted ? ' /Decode [1 0 1 0 1 0 1 0]' : '';

        if ($image->alpha !== null) {
            $maskObj = $this->allocateObject();
            $extra .= " /SMask {$maskObj} 0 R";

            $this->addStream(
                $maskObj,
                sprintf(
                    '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ',
                    $image->width,
                    $image->height,
                ),
                ' >>',
                $image->alpha,
                "\n",
            );
        }

        $this->addStream(
            $objNum,
            sprintf(
                '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8%s /Filter /DCTDecode /Length ',
                $image->width,
                $image->height,
                $image->colorSpace,
                $extra,
            ),
            ' >>',
            $image->jpeg,
            '',
        );

        return $objNum;
    }

    /* -------------------------------------------------------------
     | Internal: PDF Assembly
     |------------------------------------------------------------- */

    private function buildPdf(int $infoObj, ?int $encryptObj): string
    {
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        $numbers = array_keys($this->objects + $this->streams);
        sort($numbers);

        foreach ($numbers as $number) {
            $offsets[$number] = strlen($pdf);
            $pdf .= isset($this->streams[$number])
                ? $this->renderStream($number, $this->streams[$number]) . "\n"
                : $this->objects[$number]->render() . "\n";
        }

        $xrefOffset = strlen($pdf);
        $objectCount = $this->objectCounter + 1;

        $pdf .= "xref\n0 {$objectCount}\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i < $objectCount; $i++) {
            if (isset($offsets[$i])) {
                $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
            } else {
                $pdf .= "0000000000 00000 f \n";
            }
        }

        $pdf .= "trailer\n";
        $trailer = sprintf(
            "<< /Size %d /Root %d 0 R /Info %d 0 R",
            $objectCount,
            $this->catalogObj,
            $infoObj
        );
        if ($encryptObj !== null && $this->fileId !== null) {
            $trailer .= sprintf(' /Encrypt %d 0 R /ID [<%s> <%s>]', $encryptObj, bin2hex($this->fileId), bin2hex($this->fileId));
        }
        $pdf .= $trailer . " >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF";

        return $pdf;
    }

    /* -------------------------------------------------------------
     | Internal: Helpers
     |------------------------------------------------------------- */

    /**
     * Opérande de l'opérateur Tj. Une police standard reçoit une chaîne
     * littérale WinAnsi ; une police embarquée reçoit une chaîne
     * hexadécimale d'identifiants de glyphes, seule façon d'adresser un
     * caractère hors latin-1.
     */
    private function showTextOperand(string $text, string $fontName, ?bool $isRtl = null): string
    {
        $text = $this->prepareForDisplay($text, $isRtl);

        $font = $this->embeddedFonts[$fontName] ?? null;

        if ($font === null) {
            return '(' . $this->escapePdfLiteral($this->toWinAnsi($text)) . ')';
        }

        $hex = '';

        foreach ($font->codepoints($text) as $codepoint) {
            $hex .= $this->glyphCode($font, $fontName, $codepoint);
        }

        return '<' . $hex . '>';
    }

    /**
     * Operand of the TJ operator: the text in an embedded font with every
     * space widened by `$extraSpace` (thousandths of the font size).
     */
    private function showStretchedTextOperand(string $text, string $fontName, float $extraSpace, ?bool $isRtl): string
    {
        $font = $this->embeddedFonts[$fontName];
        $array = '';
        $hex = '';

        foreach ($font->codepoints($this->prepareForDisplay($text, $isRtl)) as $codepoint) {
            $hex .= $this->glyphCode($font, $fontName, $codepoint);

            if ($codepoint === 0x20) {
                // TJ subtracts the number from the position: negative
                // moves forward.
                $array .= sprintf('<%s> %.3F ', $hex, -$extraSpace);
                $hex = '';
            }
        }

        return '[' . ($hex === '' ? rtrim($array) : $array . '<' . $hex . '>') . ']';
    }

    /**
     * Two-byte code of a character, noted down for the ToUnicode CMap.
     */
    private function glyphCode(TrueTypeFont $font, string $fontName, int $codepoint): string
    {
        $newGid = $this->mapGlyph($fontName, $font->glyphForCodepoint($codepoint));
        $this->embeddedFontCodepoints[$fontName][$codepoint] = $newGid;

        return sprintf('%04X', $newGid);
    }

    /**
     * A name object ends at the first space or delimiter; these characters
     * are written #xx in it (§7.3.5).
     */
    private function escapePdfName(string $name): string
    {
        return preg_replace_callback(
            '~[^!-\~]|[#%()<>[\]{}/]~',
            static fn (array $match): string => sprintf('#%02X', ord($match[0])),
            $name,
        ) ?? $name;
    }

    /**
     * Identifiant d'un glyphe dans le sous-ensemble, attribué à la volée.
     * .notdef occupe toujours la place 0, comme l'exige le format.
     */
    private function mapGlyph(string $alias, int $oldGid): int
    {
        // Une police CFF s'embarque telle quelle : ses identifiants doivent
        // rester ceux d'origine, sans quoi le CFF ne s'y retrouve plus.
        if (! ($this->embeddedFonts[$alias] ?? null)?->isSubsettable()) {
            $this->embeddedFontGlyphs[$alias][$oldGid] = $oldGid;

            return $oldGid;
        }

        if (! isset($this->embeddedFontGlyphs[$alias])) {
            $this->embeddedFontGlyphs[$alias] = [0 => 0];
        }

        return $this->embeddedFontGlyphs[$alias][$oldGid]
            ??= count($this->embeddedFontGlyphs[$alias]);
    }

    /**
     * Passe du texte en ordre logique à l'ordre visuel.
     *
     * HTML et DOCX déclarent le sens et laissent le navigateur ou Word
     * faire ce travail. PDF pose les glyphes exactement là où on le lui
     * dit : sans cette étape, une phrase arabe ou hébraïque sort à
     * l'envers, et les lettres arabes restent détachées.
     *
     * Sans caractère droite-à-gauche, les deux passes rendent la chaîne
     * telle quelle.
     */
    private function prepareForDisplay(string $text, ?bool $isRtl): string
    {
        // Invisible characters go last: a joiner or a directional mark
        // does its work in the two passes before.
        return $this->drawableText(Bidi::reorder(ArabicShaper::shape($text), $isRtl));
    }

    /**
     * The text without the characters no font should draw. Measuring and
     * drawing both go through here, or alignment and wrapping would be
     * computed for another text than the one on the page.
     */
    private function drawableText(string $text): string
    {
        if (preg_match('/[^\x20-\x7E]/', $text) !== 1) {
            return $text;
        }

        // A text drawn on a single line has nowhere to break.
        $text = strtr($text, [
            "\r\n" => ' ', "\n" => ' ', "\r" => ' ', "\x0B" => ' ', "\x0C" => ' ',
            "\u{85}" => ' ', "\u{2028}" => ' ', "\u{2029}" => ' ', "\t" => self::TAB,
        ]);

        return preg_replace(self::INVISIBLE_CHARACTERS, '', $text) ?? $text;
    }

    /**
     * Encode a PHP UTF-8 string for the PDF Type 1 fonts, which use
     * /WinAnsiEncoding and can only represent the characters present in
     * cp1252. Anything outside (Greek, CJK, mathematical operators not in
     * WinAnsi, …) is replaced by '?' rather than silently dropped, so the
     * missing characters are visible in the output instead of producing
     * mysterious word-spacing or wrong widths downstream.
     */
    private function toWinAnsi(string $text): string
    {
        if (preg_match('/[\x80-\xFF]/', $text) !== 1) {
            return $text;
        }

        $text = strtr($text, self::WINANSI_STAND_INS);

        // mb_convert_encoding() uses whatever substitute the application
        // configured, "none" included.
        $prevSubstitute = mb_substitute_character();
        mb_substitute_character(0x3F); // '?'
        try {
            $encoded = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        } finally {
            mb_substitute_character($prevSubstitute);
        }

        return $encoded;
    }

    /**
     * Any colour notation the document model lets through; black when the
     * string is not a colour.
     *
     * @return array{float, float, float}
     */
    private function colorToRgb(string $color): array
    {
        return Color::toRgb($color) ?? [0.0, 0.0, 0.0];
    }
}
