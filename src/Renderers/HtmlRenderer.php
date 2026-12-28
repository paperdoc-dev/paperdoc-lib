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
    PageBreak,
    Paragraph,
    Section,
    Table,
    TextRun,
    TextZone,
};
use Paperdoc\Document\Style\{PageSetup, RunningElement};
use Paperdoc\Enum\{Alignment, VerticalAlignment};
use Paperdoc\Support\{Color, ImageSource, TextDirection};

class HtmlRenderer extends AbstractRenderer
{
    public function getFormat(): string { return 'html'; }

    /** Schemes a link may use; a URL without a scheme is always accepted. */
    private const LINK_SCHEMES = ['http', 'https', 'mailto', 'tel', 'ftp'];

    /** Schemes an image may use, besides data:image/… */
    private const IMAGE_SCHEMES = ['http', 'https'];

    private ?\Paperdoc\Support\TocResolver $tocResolver = null;

    /** @var array<int|string, true> ids of headings and bookmarks already in the page */
    private array $printedIds = [];
    private bool $autoHeadingIds = false;
    private ?\Paperdoc\Document\Style\Watermark $watermark = null;
    /** @var list<string> */
    private array $sectionFootnotes = [];

    /**
     * Maps the document's typed {@see \Paperdoc\Document\Metadata} to
     * standard <head> meta tags (author, description, keywords,
     * generator, dcterms dates). Returns '' when there is nothing to
     * emit so the head stays minimal.
     */
    private function buildHeadMetaTags(?\Paperdoc\Document\Metadata $properties): string
    {
        $tags = [];

        if ($properties !== null) {
            $pairs = [
                'author'      => $properties->getAuthor(),
                'description' => $properties->getDescription() !== ''
                    ? $properties->getDescription()
                    : $properties->getSubject(),
                'keywords'    => $properties->getKeywords(),
            ];

            foreach ($pairs as $name => $content) {
                if ($content !== '') {
                    $tags[] = sprintf('<meta name="%s" content="%s">', $name, htmlspecialchars($content));
                }
            }

            if ($properties->getCreatedAt() !== null) {
                $tags[] = sprintf(
                    '<meta name="dcterms.created" content="%s">',
                    $properties->getCreatedAt()->format('Y-m-d\TH:i:sP'),
                );
            }
            if ($properties->getModifiedAt() !== null) {
                $tags[] = sprintf(
                    '<meta name="dcterms.modified" content="%s">',
                    $properties->getModifiedAt()->format('Y-m-d\TH:i:sP'),
                );
            }
        }

        if ($tags === []) {
            return '';
        }

        return "\n    " . implode("\n    ", $tags);
    }

    public function render(DocumentInterface $document): string
    {
        $this->tocResolver = new \Paperdoc\Support\TocResolver($document);
        $this->printedIds = [];
        $this->autoHeadingIds = false;

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof \Paperdoc\Document\TableOfContents) {
                    $this->autoHeadingIds = true;
                    break 2;
                }
            }
        }

        $defaultStyle = $document->getDefaultTextStyle();
        $bodyStyle = sprintf(
            'font-family:%s;font-size:%spt;color:%s;',
            $this->cssFontFamily($defaultStyle->getFontFamily()),
            $defaultStyle->getFontSize(),
            $this->cssColor($defaultStyle->getColor()) ?? '#000000',
        );

        $documentHeader = $document instanceof Document ? $document->getHeader() : null;
        $documentFooter = $document instanceof Document ? $document->getFooter() : null;
        $this->watermark = $document instanceof Document ? $document->getWatermark() : null;

        $sections   = $document->getSections();
        $totalPages = max(1, count($sections));
        $title      = $document->getTitle();

        $body = '';

        foreach ($sections as $i => $section) {
            $pageNumber = $i + 1;

            // Per-section override / hide flags (since v0.8.0). The
            // section decides which (if any) running element to draw,
            // falling back to the document-level ones unless an
            // explicit hideHeader()/hideFooter() was set.
            $sectionHeader = $section->resolveHeader($documentHeader);
            $sectionFooter = $section->resolveFooter($documentFooter);

            $body .= $this->renderSection($section, $sectionHeader, $sectionFooter, $pageNumber, $totalPages, $title);
        }

        $title = htmlspecialchars($document->getTitle());
        $charset = 'UTF-8';

        // <html lang> and the <head> meta tags come from the document's
        // typed properties (v1.0.0). Fallback: English, no extra meta.
        $properties = $document instanceof Document ? $document->getProperties() : null;
        $language   = $properties !== null ? $properties->getLanguage() : '';
        $langAttr   = htmlspecialchars($language !== '' ? $language : 'en');
        $metaTags   = $this->buildHeadMetaTags($properties);

        // Déclarer le sens laisse le navigateur appliquer l'algorithme
        // bidirectionnel Unicode : ponctuation, chiffres et mots latins
        // insérés dans de l'arabe ou de l'hébreu se placent correctement.
        $dirAttr = TextDirection::detect(strip_tags($body));

        return <<<HTML
        <!DOCTYPE html>
        <html lang="{$langAttr}" dir="{$dirAttr}">
        <head>
            <meta charset="{$charset}">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">{$metaTags}
            <title>{$title}</title>
            <style>
                * { box-sizing: border-box; margin: 0; padding: 0; }
                body { line-height: 1.6; background: #f3f4f6; }
                table { border-collapse: collapse; width: 100%; margin: 1em 0; }
                th, td { border: 1px solid #d1d5db; padding: 8px 12px; text-align: left; }
                th { background: #f3f4f6; font-weight: 600; }
                tr:nth-child(even) { background: #f9fafb; }
                img { max-width: 100%; height: auto; }
                section.paperdoc-page {
                    background: #ffffff;
                    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
                    margin: 24px auto;
                    background-size: cover;
                    background-position: center center;
                    background-repeat: no-repeat;
                    position: relative;
                    overflow: hidden;
                }
                section.paperdoc-page.flow {
                    max-width: 800px;
                    padding: 40px 20px;
                }
                /*
                 * v0.8.0: Section::setVerticalAlignment() wraps the body
                 * in this element. The wrapping section uses flexbox to
                 * align it (justify-content: center / flex-end), so the
                 * body itself doesn't need to grow.
                 */
                .paperdoc-section-body { flex: 0 0 auto; }
                .paperdoc-text-zone {
                    position: absolute;
                    box-sizing: border-box;
                    word-wrap: break-word;
                    overflow-wrap: break-word;
                    overflow: hidden;
                }
                .paperdoc-text-zone p,
                .paperdoc-text-zone p[style] { margin: 0 !important; }
                .paperdoc-text-zone p + p { margin-top: 0.4em !important; }
                .paperdoc-text-zone.visible { overflow: visible; }
                /*
                 * Inner clamp: pure max-height + overflow:hidden. This
                 * approach clips at an exact integer number of lines
                 * (max-height = N × line-height in pt) regardless of
                 * browser, with no reliance on -webkit-line-clamp which
                 * has been observed to leak content past N lines when
                 * the parent box has a fixed height in position:absolute.
                 */
                .paperdoc-clamp {
                    overflow: hidden;
                    max-height: var(--paperdoc-clamp-h, none);
                }
                .paperdoc-text-zone.ellipsis .paperdoc-clamp {
                    position: relative;
                }
                .paperdoc-text-zone.ellipsis .paperdoc-clamp::after {
                    content: "…";
                    position: absolute;
                    right: 0;
                    bottom: 0;
                    padding: 0 4pt 0 16pt;
                    background: var(--paperdoc-zone-bg, #ffffff);
                    line-height: inherit;
                    pointer-events: none;
                }
                .paperdoc-running {
                    position: absolute;
                    left: 0;
                    right: 0;
                    box-sizing: border-box;
                    display: flex;
                    align-items: center;
                    pointer-events: none;
                    color: #4b5563;
                    font-size: 10pt;
                    /*
                     * Bande semi-transparente : assure la lisibilité quand
                     * la page a une image de fond ET garantit visuellement
                     * une zone de respiration entre les TextZones et le
                     * header/footer (sinon ils peuvent paraître collés).
                     */
                    background: rgba(255, 255, 255, 0.85);
                    backdrop-filter: blur(2px);
                    min-height: 24pt;
                }
                .paperdoc-running.header { top: 0;    padding: 8pt 24pt; }
                .paperdoc-running.footer { bottom: 0; padding: 8pt 24pt; }
                .paperdoc-running.align-left   { justify-content: flex-start; }
                .paperdoc-running.align-center { justify-content: center; }
                .paperdoc-running.align-right  { justify-content: flex-end; }
                .page-break { page-break-after: always; border-top: 2px dashed #d1d5db; margin: 2em 0; }
                blockquote { border-left: 4px solid #d1d5db; padding: 0.25em 1em; margin: 1em 0; color: #4b5563; font-style: italic; }
                blockquote > :last-child { margin-bottom: 0; }
                pre { background: #f3f4f6; padding: 1em; overflow-x: auto; border-radius: 6px; margin: 1em 0; }
                pre code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.9em; white-space: pre; }
                ul, ol { margin: 1em 0; padding-left: 2em; }
                li { margin: 0.25em 0; }
                @media print {
                    body { background: #ffffff; }
                    section.paperdoc-page { box-shadow: none; margin: 0; }
                }
            </style>
        </head>
        <body style="{$bodyStyle}">
        {$body}
        </body>
        </html>
        HTML;
    }

    private function renderSection(
        Section $section,
        ?RunningElement $header = null,
        ?RunningElement $footer = null,
        int $pageNumber = 1,
        int $totalPages = 1,
        string $title = '',
    ): string {
        $this->sectionFootnotes = [];
        $id    = htmlspecialchars($section->getName());
        $setup = $section->getPageSetup();

        $sectionStyle  = $this->buildSectionStyle($setup);
        $cssClass      = $setup !== null ? 'paperdoc-page' : 'paperdoc-page flow';
        $verticalAlign = $section->getVerticalAlignment();

        // Vertical alignment (v0.8.0). For TOP we keep the original DOM
        // (header / content / footer as siblings); for CENTER/BOTTOM we
        // wrap the content in a flex column whose justify-content
        // pushes the body to the centre or to the bottom of the
        // page-padding box. Header/footer stay absolutely positioned
        // (.paperdoc-running uses absolute), so they don't participate
        // in the flex layout.
        $extraStyle = '';
        if ($verticalAlign !== VerticalAlignment::TOP) {
            $justify = $verticalAlign === VerticalAlignment::CENTER ? 'center' : 'flex-end';
            $extraStyle = sprintf(';display:flex;flex-direction:column;justify-content:%s', $justify);
        }

        $styleAttr = ($sectionStyle . $extraStyle) !== ''
            ? sprintf(' style="%s%s"', $sectionStyle, $extraStyle)
            : '';

        $html = "<section id=\"{$id}\" class=\"{$cssClass}\"{$styleAttr}>\n";

        if ($this->watermark !== null) {
            $html .= sprintf(
                "<div class=\"paperdoc-watermark\" style=\"position:absolute;top:50%%;left:50%%;"
                . "transform:translate(-50%%,-50%%) rotate(%.1Fdeg);font-size:%.1Fpt;font-weight:bold;"
                . "font-family:%s;color:%s;opacity:%.2F;pointer-events:none;"
                . "white-space:nowrap;user-select:none;z-index:0;\">%s</div>\n",
                $this->watermark->getAngle(),
                $this->watermark->getFontSize(),
                $this->cssFontFamily($this->watermark->getFontFamily()),
                $this->cssColor($this->watermark->getColor()) ?? '#C8C8C8',
                $this->watermark->getOpacity(),
                htmlspecialchars($this->watermark->getText()),
            );
        }

        if ($header !== null) {
            $html .= $this->renderRunningElement($header, RunningElement::TYPE_HEADER, $pageNumber, $totalPages, $title);
        }

        // When vertical alignment is non-TOP, wrap body content in a
        // div so flex-grow can balance it against an empty box at the
        // top/bottom (justify-content already handles that for us).
        $wrapBody = $verticalAlign !== VerticalAlignment::TOP;
        if ($wrapBody) {
            $html .= "<div class=\"paperdoc-section-body\">\n";
        }

        foreach ($section->getElements() as $element) {
            $html .= $this->renderBlock($element);
        }

        $html .= $this->renderFootnotesBlock();

        if ($wrapBody) {
            $html .= "</div>\n";
        }

        if ($footer !== null) {
            $html .= $this->renderRunningElement($footer, RunningElement::TYPE_FOOTER, $pageNumber, $totalPages, $title);
        }

        $html .= "</section>\n";

        return $html;
    }

    private function renderRunningElement(
        RunningElement $element,
        string $type,
        int $pageNumber,
        int $totalPages,
        string $title,
    ): string {
        $text = $element->resolve($pageNumber, $totalPages, $title);

        if ($text === '') {
            return '';
        }

        $alignClass = 'align-' . $element->getAlignment()->value;
        $cssClass   = sprintf('paperdoc-running %s %s', htmlspecialchars($type), htmlspecialchars($alignClass));

        $style    = $element->getStyle();
        $inlineParts = [];
        $inlineParts[] = 'font-family:' . $this->cssFontFamily($style->getFontFamily());
        $inlineParts[] = sprintf('font-size:%spt', $style->getFontSize());
        $inlineParts[] = 'color:' . ($this->cssColor($style->getColor()) ?? '#000000');

        if ($style->isBold()) {
            $inlineParts[] = 'font-weight:bold';
        }
        if ($style->isItalic()) {
            $inlineParts[] = 'font-style:italic';
        }

        $inlineParts[] = sprintf('height:%.2Fpt', $element->getHeight());

        $inlineStyle = implode(';', $inlineParts);

        return sprintf(
            "<div class=\"%s\" style=\"%s\"><span>%s</span></div>\n",
            $cssClass,
            $inlineStyle,
            htmlspecialchars($text),
        );
    }

    private function buildSectionStyle(?PageSetup $setup): string
    {
        if ($setup === null) {
            return '';
        }

        $parts = [];
        $parts[] = sprintf('width:%.2Fpt', $setup->getWidth());
        $parts[] = sprintf('height:%.2Fpt', $setup->getHeight());
        $parts[] = sprintf(
            'padding:%.2Fpt %.2Fpt %.2Fpt %.2Fpt',
            $setup->getPaddingTop(),
            $setup->getPaddingRight(),
            $setup->getPaddingBottom(),
            $setup->getPaddingLeft(),
        );

        $backgroundColor = $this->cssColor($setup->getBackgroundColor());

        if ($backgroundColor !== null) {
            $parts[] = 'background-color:' . $backgroundColor;
        }

        if ($setup->getColumnCount() > 1) {
            $parts[] = sprintf('column-count:%d', $setup->getColumnCount());
            $parts[] = sprintf('column-gap:%.2Fpt', $setup->getColumnGap());
        }

        $bgImage = $setup->getBackgroundImage();
        if ($bgImage !== null) {
            $url = $this->backgroundUrl($bgImage);

            if ($url !== '') {
                $parts[] = sprintf("background-image:url('%s')", $url);
                // Per-section overrides for sizing (cover/contain/auto/...),
                // position and repeat. Sane defaults (cover/center/no-repeat)
                // also live in the global stylesheet so any section without
                // a PageSetup keeps its previous look.
                $parts[] = 'background-size:' . $this->cssValue($this->cssBackgroundSize($setup->getBackgroundSize()), 'cover');
                $parts[] = 'background-position:' . $this->cssValue($setup->getBackgroundPosition(), 'center center');
                $parts[] = 'background-repeat:' . $this->cssValue($setup->getBackgroundRepeat(), 'no-repeat');
            }
        }

        return implode(';', $parts);
    }

    /**
     * Normalises a Paperdoc background-size value to a CSS-valid one.
     * The library accepts the convenience alias `'stretch'` (clearer
     * intent than `'100% 100%'`), but browsers don't recognise it — so
     * we expand it for HTML output. All other values are passed through
     * unchanged so users can supply any CSS-valid string (`50% auto`,
     * `300pt 200pt`, etc.).
     */
    private function cssBackgroundSize(string $value): string
    {
        return $value === 'stretch' ? '100% 100%' : $value;
    }

    /**
     * URL à placer dans `url('…')`, à l'intérieur d'un attribut `style`. Un
     * fichier local est encodé en data URI pour que le HTML reste portable
     * et autonome, à condition d'être une image (cf. ImageSource) ; toute
     * autre source est conservée telle quelle si son schéma est admis.
     *
     * L'échappement HTML ne suffit pas ici : le navigateur décode `&#039;`
     * avant de lire le CSS, et l'apostrophe fermerait la chaîne.
     */
    private function backgroundUrl(Image $image): string
    {
        $embedded = $this->embeddedImageUri($image);

        if ($embedded !== null) {
            return $embedded;
        }

        $bytes = ImageSource::read($image->getSrc());

        if ($bytes !== null) {
            return 'data:' . ImageSource::mimeType($bytes) . ';base64,' . base64_encode($bytes);
        }

        $url = $this->imageUrl($image->getSrc());

        return htmlspecialchars(preg_replace_callback(
            '/[\x00-\x1F\x7F"\'\\\\]/',
            static fn (array $m): string => sprintf('\\%X ', ord($m[0])),
            $url,
        ) ?? '');
    }

    /**
     * Data URI of the bytes an image carries. Their media type may come from
     * the converted file: one that is not an image type is not repeated.
     */
    private function embeddedImageUri(Image $image): ?string
    {
        $data = $image->getData();

        if ($data === null) {
            return null;
        }

        $mime = $image->getMimeType() ?? '';

        if (preg_match('#^image/[a-z0-9.+-]+$#iD', $mime) !== 1) {
            $mime = ImageSource::mimeType($data);
        }

        return $mime === null ? null : 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    /* -------------------------------------------------------------
     | Values taken from the document
     |
     | The model accepts any string, and a converted file chooses it:
     | escaping keeps a value inside its attribute, not inside its URL
     | scheme or its CSS declaration. What these methods refuse is left
     | out or replaced by a default; the rest is written unchanged.
     |------------------------------------------------------------- */

    /**
     * Whether a URL is relative or uses one of the given schemes. The scheme
     * is read as a browser does: leading control characters and spaces are
     * skipped, tabs and line feeds ignored anywhere.
     *
     * @param list<string> $schemes
     */
    private function hasSafeScheme(string $url, array $schemes): bool
    {
        $url = str_replace(["\t", "\n", "\r"], '', ltrim($url, "\x00..\x20"));

        return preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $m) !== 1
            || in_array(strtolower($m[1]), $schemes, true);
    }

    /**
     * An image source as written, '' when its scheme is refused.
     */
    private function imageUrl(string $src): string
    {
        $isSafe = $this->hasSafeScheme($src, self::IMAGE_SCHEMES)
            || preg_match('#^\s*data:image/[a-z0-9.+-]+[;,]#i', $src) === 1;

        return $isSafe ? $src : '';
    }

    /**
     * Any colour CSS knows; null when the value is something else.
     */
    private function cssColor(?string $value): ?string
    {
        $value = trim($value ?? '');

        // Color reads the notations every format shares, whatever the alpha
        // channel holds: here the text itself is written, not what it means.
        if (preg_match('/^[a-z0-9#%.,\/+\s()-]+$/iD', $value) !== 1) {
            return null;
        }

        // CSS has more, all of them a keyword or a function without nested
        // parentheses.
        $isColor = Color::toHex($value) !== null
            || preg_match('/^(?:[a-z]+|(?:hsla?|hwb|lab|lch|oklab|oklch|color|var)\([a-z0-9#%.,\/+\s-]*\))$/iD', $value) === 1;

        return $isColor ? htmlspecialchars($value) : null;
    }

    /**
     * A font stack ending with the generic family. A name is made of letters,
     * digits and a few signs, bare or between quotes.
     */
    private function cssFontFamily(string $families): string
    {
        $stack = array_filter(
            explode(',', $families),
            static fn (string $name): bool => preg_match('/^\s*(["\']?)[\p{L}\p{N}_-][\p{L}\p{M}\p{N} _.+-]*\1\s*$/u', $name) === 1,
        );

        return htmlspecialchars(implode(',', [...$stack, 'sans-serif']));
    }

    /**
     * Keywords, lengths, percentages, var() and the arithmetic functions,
     * nested or not. No other function (url()…) and no comment gets in.
     */
    private function cssValue(string $value, string $default): string
    {
        $isSafe = preg_match(
            '/^(?:(?<sum>(?<![\w-])(?:calc|min|max|clamp|var)?\((?:(?&sum)|[a-z0-9%.,+*\s-]|\/(?!\*))*+\))|[a-z0-9%.,+\s-])++$/iD',
            $value,
        ) === 1;

        return $isSafe ? $value : $default;
    }

    private function renderBlock(DocumentElementInterface $element): string
    {
        return match (true) {
            $element instanceof Heading        => $this->renderHeading($element),
            $element instanceof Paragraph      => $this->renderParagraph($element),
            $element instanceof ListBlock      => $this->renderList($element),
            $element instanceof Blockquote     => $this->renderBlockquote($element),
            $element instanceof CodeBlock      => $this->renderCodeBlock($element),
            $element instanceof Bookmark       => $this->renderBookmark($element),
            $element instanceof Table          => $this->renderTable($element),
            $element instanceof Image          => $this->renderImage($element),
            $element instanceof TextZone       => $this->renderTextZone($element),
            $element instanceof HorizontalRule => $this->renderHorizontalRule($element),
            $element instanceof \Paperdoc\Document\TableOfContents => $this->renderTableOfContents($element),
            $element instanceof PageBreak      => "<div class=\"page-break\"></div>\n",
            default                            => '',
        };
    }

    private function renderTableOfContents(\Paperdoc\Document\TableOfContents $toc): string
    {
        $entries = $this->tocResolver?->entries($toc->getMaxLevel()) ?? [];

        if ($entries === []) {
            return '';
        }

        $html = "<nav class=\"paperdoc-toc\">\n";

        if ($toc->getTitle() !== '') {
            $html .= sprintf("<p class=\"paperdoc-toc-title\">%s</p>\n", htmlspecialchars($toc->getTitle()));
        }

        $html .= "<ul>\n";
        foreach ($entries as $entry) {
            $html .= sprintf(
                "<li class=\"toc-level-%d\" style=\"margin-left:%dpx\"><a href=\"#%s\">%s</a></li>\n",
                $entry['level'],
                ($entry['level'] - 1) * 16,
                htmlspecialchars($entry['anchor']),
                htmlspecialchars($entry['text']),
            );
        }

        return $html . "</ul>\n</nav>\n";
    }

    /**
     * Renders a {@see HorizontalRule} as a CSS-styled `<hr>` element.
     * The `width`, alignment, thickness, colour and margins are all
     * honoured; an `<hr>` carries no semantic role for screen readers
     * other than "thematic break", which matches our intent exactly.
     */
    private function renderHorizontalRule(HorizontalRule $rule): string
    {
        $widthCss = is_string($rule->getWidth()) ? $rule->getWidth() : sprintf('%.2Fpt', (float) $rule->getWidth());

        $marginLeftRight = match ($rule->getAlignment()) {
            Alignment::LEFT   => 'margin-left:0;margin-right:auto',
            Alignment::RIGHT  => 'margin-left:auto;margin-right:0',
            Alignment::CENTER => 'margin-left:auto;margin-right:auto',
            default           => 'margin-left:auto;margin-right:auto',
        };

        $style = sprintf(
            'border:none;border-top:%.2Fpt solid %s;width:%s;margin-top:%.2Fpt;margin-bottom:%.2Fpt;%s',
            $rule->getThickness(),
            $this->cssColor($rule->getColor()) ?? '#999999',
            $this->cssValue($widthCss, '100%'),
            $rule->getMarginTop(),
            $rule->getMarginBottom(),
            $marginLeftRight,
        );

        return sprintf("<hr style=\"%s\">\n", $style);
    }

    private function renderTextZone(TextZone $zone): string
    {
        $parts = [];
        $parts[] = sprintf('left:%.2Fpt', $zone->getX());
        $parts[] = sprintf('top:%.2Fpt', $zone->getY());
        $parts[] = sprintf('width:%.2Fpt', $zone->getWidth());
        $parts[] = sprintf('height:%.2Fpt', $zone->getHeight());

        if ($zone->getPadding() > 0) {
            $parts[] = sprintf('padding:%.2Fpt', $zone->getPadding());
        }

        $background = $this->cssColor($zone->getBackgroundColor());

        if ($background !== null) {
            $parts[] = 'background:' . $background;
            // Re-exposed as a CSS variable so the ellipsis pseudo-element
            // can mask the clipped text behind a matching background.
            $parts[] = '--paperdoc-zone-bg:' . $background;
        }

        if ($zone->getBorderColor() !== null && $zone->getBorderWidth() > 0) {
            $parts[] = sprintf(
                'border:%.2Fpt solid %s',
                $zone->getBorderWidth(),
                $this->cssColor($zone->getBorderColor()) ?? '#000000',
            );
        }

        $overflow  = $zone->getOverflow();
        $cssClass  = 'paperdoc-text-zone';
        $isClamped = false;
        $clampLines  = 1;
        $lineHeightPt = 12.0;

        switch ($overflow) {
            case TextZone::OVERFLOW_VISIBLE:
                $cssClass .= ' visible';
                break;
            case TextZone::OVERFLOW_ELLIPSIS:
                $cssClass .= ' ellipsis';
                $isClamped = true;
                break;
            case TextZone::OVERFLOW_CLIP:
            default:
                $cssClass .= ' clip';
                $isClamped = true;
                break;
        }

        // En mode clamp, le wrapper porte font-size/line-height en
        // valeurs ABSOLUES (pt) cohérentes avec celles du contenu :
        //  - la même font-size évite tout décalage entre le clamp et les
        //    spans enfants ;
        //  - line-height en pt absolu garantit que le calcul du
        //    `max-height` côté serveur correspond pile-poil au rendu CSS.
        //
        // L'alignement (left / center / right / justify) est en revanche
        // porté PAR PARAGRAPHE (chaque paragraphe est un <div> dans le
        // clamp), pour qu'on puisse mélanger plusieurs alignements dans
        // une même zone. Cf. renderTextZoneInline().
        if ($isClamped) {
            $paraStyle    = $this->firstParagraphStyle($zone);
            $runStyle     = $this->firstRunStyle($zone);
            $lineSpacing  = $paraStyle?->getLineSpacing() ?? 1.15;
            $fontSize     = $runStyle?->getFontSize() ?? 12.0;
            $lineHeightPt = $fontSize * $lineSpacing;
            $clampLines   = $this->estimateLineClamp($zone);

            $parts[] = sprintf('font-size:%.2Fpt', $fontSize);
            $parts[] = sprintf('line-height:%.2Fpt', $lineHeightPt);

            if ($runStyle !== null) {
                $parts[] = 'font-family:' . $this->cssFontFamily($runStyle->getFontFamily());
                $parts[] = 'color:' . ($this->cssColor($runStyle->getColor()) ?? '#000000');
                if ($runStyle->isBold()) {
                    $parts[] = 'font-weight:bold';
                }
                if ($runStyle->isItalic()) {
                    $parts[] = 'font-style:italic';
                }
            }
        }

        $style = implode(';', $parts);

        if ($isClamped) {
            $maxHeightPt  = $clampLines * $lineHeightPt;
            $clampStyle   = sprintf('max-height:%.2Fpt;--paperdoc-clamp-h:%.2Fpt', $maxHeightPt, $maxHeightPt);
            $innerContent = $this->renderTextZoneInline($zone);

            return sprintf(
                "<div class=\"%s\" style=\"%s\"><div class=\"paperdoc-clamp\" style=\"%s\">%s</div></div>\n",
                $cssClass,
                $style,
                $clampStyle,
                $innerContent,
            );
        }

        return "<div class=\"{$cssClass}\" style=\"{$style}\">" . $this->renderTextZoneBlocks($zone) . "</div>\n";
    }

    /**
     * Renders zone content as block paragraphs (used when overflow is
     * "visible"). Each paragraph keeps its own styling.
     */
    private function renderTextZoneBlocks(TextZone $zone): string
    {
        $inner = '';
        foreach ($zone->getParagraphs() as $paragraph) {
            $inner .= $this->renderParagraph($paragraph);
        }

        return $inner;
    }

    /**
     * Renders zone content inside the inner clamp container. Each
     * paragraph becomes its own `<div>` so it can carry its individual
     * `text-align` (left / center / right / justify). Block-level divs
     * also produce natural line breaks between paragraphs without
     * breaking the `max-height` line-clamp calculation, since they
     * inherit the wrapper's `line-height`.
     */
    private function renderTextZoneInline(TextZone $zone): string
    {
        $out = '';

        foreach ($zone->getParagraphs() as $paragraph) {
            $runs = $this->renderRuns($paragraph->getRuns());

            if ($runs === '') {
                continue;
            }

            $style    = $paragraph->getStyle();
            $align    = $style?->getAlignment()->value ?? 'left';
            $cssParts = ['margin:0', 'text-align:' . $align];

            if ($style !== null && abs($style->getFirstLineIndent()) > 1e-4) {
                $cssParts[] = sprintf('text-indent:%.2Fpt', $style->getFirstLineIndent());
            }

            $out .= sprintf(
                '<div class="paperdoc-text-zone-line" style="%s">%s</div>',
                implode(';', $cssParts),
                $runs,
            );
        }

        return $out;
    }

    private function firstParagraphStyle(TextZone $zone): ?\Paperdoc\Document\Style\ParagraphStyle
    {
        foreach ($zone->getParagraphs() as $paragraph) {
            $style = $paragraph->getStyle();
            if ($style !== null) {
                return $style;
            }
        }

        return null;
    }

    private function firstRunStyle(TextZone $zone): ?\Paperdoc\Document\Style\TextStyle
    {
        foreach ($zone->getParagraphs() as $paragraph) {
            foreach ($paragraph->getRuns() as $run) {
                $style = $run->getStyle();
                if ($style !== null) {
                    return $style;
                }
            }
        }

        return null;
    }

    /**
     * Calcule le nombre de lignes de texte qui tiennent dans la hauteur
     * visible de la zone. On utilise la première paire (font-size,
     * line-spacing) qu'on rencontre comme représentative ; les zones
     * mixant plusieurs tailles sont rares en pratique.
     */
    private function estimateLineClamp(TextZone $zone): int
    {
        $available = $zone->getHeight() - 2 * $zone->getPadding();

        if ($available <= 0) {
            return 1;
        }

        $fontSize    = 12.0;
        $lineSpacing = 1.15;
        $found       = false;

        foreach ($zone->getParagraphs() as $paragraph) {
            $paraStyle = $paragraph->getStyle();
            if ($paraStyle !== null) {
                $lineSpacing = $paraStyle->getLineSpacing() ?: $lineSpacing;
            }

            foreach ($paragraph->getRuns() as $run) {
                $runStyle = $run->getStyle();
                if ($runStyle !== null && $runStyle->getFontSize() > 0) {
                    $fontSize = $runStyle->getFontSize();
                    $found = true;
                    break 2;
                }
            }
        }

        $lineHeight = $fontSize * $lineSpacing;

        if ($lineHeight <= 0) {
            return 1;
        }

        return max(1, (int) floor($available / $lineHeight));
    }

    private function renderHeading(Heading $heading): string
    {
        $level = max(1, min(6, $heading->getLevel()));
        $id = $heading->getId() !== ''
            ? $heading->getId()
            : ($this->autoHeadingIds ? ($this->tocResolver?->anchorFor($heading) ?? '') : '');
        $idAttr = $this->idAttribute($id);

        $content = $this->renderRuns($heading->getRuns());

        return "<h{$level}{$idAttr}>{$content}</h{$level}>\n";
    }

    private function renderList(ListBlock $list): string
    {
        $tag = $list->isOrdered() ? 'ol' : 'ul';
        $startAttr = '';

        if ($list->isOrdered() && $list->getStart() !== 1) {
            $startAttr = sprintf(' start="%d"', $list->getStart());
        }

        $html = "<{$tag}{$startAttr}>\n";

        foreach ($list->getItems() as $item) {
            $html .= $this->renderListItem($item);
        }

        $html .= "</{$tag}>\n";

        return $html;
    }

    private function renderListItem(ListItem $item): string
    {
        $content = $this->renderRuns($item->getRuns());

        $childHtml = '';
        foreach ($item->getBlocks() as $child) {
            $childHtml .= $this->renderBlock($child);
        }

        return "<li>{$content}{$childHtml}</li>\n";
    }

    private function renderBlockquote(Blockquote $quote): string
    {
        $inner = '';
        foreach ($quote->getElements() as $child) {
            $inner .= $this->renderBlock($child);
        }

        return "<blockquote>\n{$inner}</blockquote>\n";
    }

    private function renderCodeBlock(CodeBlock $code): string
    {
        $lang = $code->getLanguage();
        $class = $lang !== ''
            ? sprintf(' class="language-%s"', htmlspecialchars($lang))
            : '';

        $escaped = htmlspecialchars($code->getCode());

        return "<pre><code{$class}>{$escaped}</code></pre>\n";
    }

    private function renderBookmark(Bookmark $bookmark): string
    {
        return sprintf("<a%s class=\"paperdoc-bookmark\"></a>\n", $this->idAttribute($bookmark->getId()));
    }

    /**
     * An id names one element of a page: when the same heading is added
     * twice, the links go to the first copy, which alone carries it.
     */
    private function idAttribute(string $id): string
    {
        if ($id === '' || isset($this->printedIds[$id])) {
            return '';
        }

        $this->printedIds[$id] = true;

        return sprintf(' id="%s"', htmlspecialchars($id));
    }

    private function renderParagraph(Paragraph $paragraph): string
    {
        $style = $paragraph->getStyle();
        $headingLevel = $style?->getHeadingLevel();
        $css = '';

        if ($style) {
            $parts = [];
            $parts[] = 'text-align:' . $style->getAlignment()->value;

            if ($style->getSpaceBefore() > 0) {
                $parts[] = sprintf('margin-top:%spt', $style->getSpaceBefore());
            }

            if ($style->getSpaceAfter() > 0) {
                $parts[] = sprintf('margin-bottom:%spt', $style->getSpaceAfter());
            }

            if ($style->getLineSpacing() !== 1.0) {
                $parts[] = sprintf('line-height:%.2F', $style->getLineSpacing());
            }

            // First-line indent (CSS text-indent). Negative values are
            // supported and produce a hanging indent. Skip when zero
            // so we don't pollute every paragraph's style attribute.
            if (abs($style->getFirstLineIndent()) > 1e-4) {
                $parts[] = sprintf('text-indent:%.2Fpt', $style->getFirstLineIndent());
            }

            $css = ' style="' . implode(';', $parts) . '"';
        }

        $content = $this->renderRuns($paragraph->getRuns());

        if ($headingLevel !== null && $headingLevel >= 1 && $headingLevel <= 6) {
            $tag = 'h' . $headingLevel;
            $id = $this->autoHeadingIds ? ($this->tocResolver?->anchorFor($paragraph) ?? '') : '';
            $idAttr = $this->idAttribute($id);

            return "<{$tag}{$idAttr}{$css}>{$content}</{$tag}>\n";
        }

        return "<p{$css}>{$content}</p>\n";
    }

    /**
     * Browsers show neither a blank that starts a line or follows another
     * one, nor a tab: a run that has some (code, columns aligned with
     * spaces…) asks for them to be kept. What ends a run counts for the next.
     *
     * @param iterable<TextRun> $runs the runs of a paragraph, from its start
     */
    private function renderRuns(iterable $runs): string
    {
        $html     = '';
        $previous = "\n";

        foreach ($runs as $run) {
            $text     = $previous . $run->getText();
            $html    .= $this->renderTextRun($run, preg_match('/\t|[ \r\n] /', $text) === 1);
            $previous = substr($text, -1);
        }

        return $html;
    }

    private function renderTextRun(TextRun $run, bool $keepBlanks): string
    {
        // "\n" is the line break of the model (<br>, <w:br/>…). The line feed
        // after <br> is for the reader of the source, and would show here.
        $break = $keepBlanks ? '<br>' : "<br>\n";
        $text = strtr(htmlspecialchars($run->getText()), ["\r\n" => $break, "\r" => $break, "\n" => $break]);
        $style = $run->getStyle();
        $link = $run->getLink();
        $footnoteMarker = '';

        if ($link !== null && ! $this->hasSafeScheme($link->getHref(), self::LINK_SCHEMES)) {
            $link = null;
        }

        if ($run->getFootnote() !== null) {
            $footnoteMarker = $this->registerFootnoteMarker($run->getFootnote()->getText());
        }

        if ($style === null && $link === null && ! $keepBlanks) {
            return $text . $footnoteMarker;
        }

        $parts = [];
        if ($style) {
            $parts[] = 'font-family:' . $this->cssFontFamily($style->getFontFamily());
            $parts[] = sprintf('font-size:%spt', $style->getFontSize());
            $parts[] = 'color:' . ($this->cssColor($style->getColor()) ?? '#000000');

            if ($style->isBold()) {
                $parts[] = 'font-weight:bold';
            }

            if ($style->isItalic()) {
                $parts[] = 'font-style:italic';
            }

            $decorations = array_filter([
                $style->isUnderline() ? 'underline' : null,
                $style->isStrikethrough() ? 'line-through' : null,
            ]);
            if ($decorations !== []) {
                $parts[] = 'text-decoration:' . implode(' ', $decorations);
            }

            $highlight = $this->cssColor($style->getHighlight());

            if ($highlight !== null) {
                $parts[] = 'background-color:' . $highlight;
            }

            // letter-spacing (v0.8.0). Same units as the rest of the
            // library (points). Skip when zero to avoid noisy markup.
            if (abs($style->getLetterSpacing()) > 1e-4) {
                $parts[] = sprintf('letter-spacing:%.2Fpt', $style->getLetterSpacing());
            }
        }

        if ($keepBlanks) {
            $parts[] = 'white-space:pre-wrap';
        }

        $css = implode(';', $parts);

        if ($link !== null) {
            $href = htmlspecialchars($link->getHref());
            $attrs = "href=\"{$href}\"";

            if ($css !== '') {
                $attrs .= " style=\"{$css}\"";
            }

            if ($link->getTitle() !== '') {
                $attrs .= sprintf(' title="%s"', htmlspecialchars($link->getTitle()));
            }

            if ($link->isExternal()) {
                $attrs .= ' target="_blank" rel="noopener noreferrer"';
            }

            return "<a {$attrs}>{$text}</a>" . $footnoteMarker;
        }

        return "<span style=\"{$css}\">{$text}</span>" . $footnoteMarker;
    }

    /**
     * @phpstan-impure
     */
    private function registerFootnoteMarker(string $text): string
    {
        $this->sectionFootnotes[] = $text;
        $number = count($this->sectionFootnotes);

        return sprintf('<sup class="paperdoc-footnote-ref">[%d]</sup>', $number);
    }

    private function renderFootnotesBlock(): string
    {
        $footnotes = $this->sectionFootnotes;
        if ($footnotes === []) {
            return '';
        }

        $html = "<section class=\"paperdoc-footnotes\">\n<hr>\n<ol>\n";

        foreach ($footnotes as $text) {
            $html .= sprintf("<li>%s</li>\n", htmlspecialchars($text));
        }

        return $html . "</ol>\n</section>\n";
    }

    private function renderTable(Table $table): string
    {
        $style = $table->getStyle();
        $css = '';

        $headerBg = null;
        $stripedBg = null;

        if ($style) {
            $parts = [];
            $parts[] = 'border-color:' . ($this->cssColor($style->getBorderColor()) ?? '#000000');

            if ($style->getBorderWidth() > 0) {
                $parts[] = sprintf('border-width:%spx', $style->getBorderWidth());
            }

            $parts[] = sprintf('border-style:%s', $style->getBorderStyle()->value);

            if ($style->getCellPadding() > 0) {
                $parts[] = sprintf('--cell-padding:%spt', $style->getCellPadding());
            }

            $css = ' style="' . implode(';', $parts) . '"';
            $headerBg = $this->cssColor($style->getHeaderBg());
            $stripedBg = $this->cssColor($style->getStripedBg());
        }

        // Only the header rows at the top make the <thead>: browsers lay it
        // out above every other row. One further down is a row of the body.
        $rows = array_values($table->getRows());
        $headRows = 0;

        while (isset($rows[$headRows]) && $rows[$headRows]->isHeader()) {
            $headRows++;
        }

        $html = "<table{$css}>\n" . ($headRows > 0 ? "<thead>\n" : '');
        $dataRowIndex = 0;

        foreach ($rows as $rowIndex => $row) {
            $rowStyle = '';

            if ($row->isHeader() && $headerBg !== null) {
                $rowStyle = sprintf(' style="background:%s"', $headerBg);
            } elseif (! $row->isHeader() && $stripedBg !== null && $dataRowIndex % 2 === 1) {
                $rowStyle = sprintf(' style="background:%s"', $stripedBg);
            }

            $html .= "<tr{$rowStyle}>";
            $tag = $row->isHeader() ? 'th' : 'td';

            foreach ($row->getCells() as $cell) {
                $attrs = '';

                if ($cell->getColspan() > 1) {
                    $attrs .= sprintf(' colspan="%d"', $cell->getColspan());
                }

                if ($cell->getRowspan() > 1) {
                    $attrs .= sprintf(' rowspan="%d"', $cell->getRowspan());
                }

                $content = '';
                $paragraphs = array_filter($cell->getElements(), static fn ($el): bool => $el instanceof Paragraph);

                foreach ($cell->getElements() as $el) {
                    // A lone paragraph renders inline so single-line cells
                    // stay visually compact (no <p> wrapper inside <td>).
                    if ($el instanceof Paragraph && count($paragraphs) === 1) {
                        $content .= $this->renderRuns($el->getRuns());
                        continue;
                    }

                    if ($el instanceof BlockElementInterface) {
                        $content .= $this->renderBlock($el);
                    }
                }

                $html .= "<{$tag}{$attrs}>{$content}</{$tag}>";
            }

            $html .= "</tr>\n";

            if ($rowIndex === $headRows - 1) {
                $html .= "</thead>\n<tbody>\n";
            }

            if (! $row->isHeader()) {
                $dataRowIndex++;
            }
        }

        if ($headRows > 0) {
            $html .= "</tbody>\n";
        }

        $html .= "</table>\n";

        return $html;
    }

    private function renderImage(Image $image): string
    {
        $src = htmlspecialchars($this->embeddedImageUri($image) ?? $this->imageUrl($image->getSrc()));
        $alt = htmlspecialchars($image->getAlt());

        $attrs = "src=\"{$src}\" alt=\"{$alt}\"";

        if ($image->getWidth() > 0) {
            $attrs .= sprintf(' width="%d"', $image->getWidth());
        }

        if ($image->getHeight() > 0) {
            $attrs .= sprintf(' height="%d"', $image->getHeight());
        }

        // No <figure> wrapper — keeps the element valid inside <td>/<li>
        // and lets the host page wrap it in its own semantic container
        // when needed.
        return "<img {$attrs}>\n";
    }
}
