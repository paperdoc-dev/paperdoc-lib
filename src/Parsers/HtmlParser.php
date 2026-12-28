<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{BlockElementInterface, DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image, ListBlock, ListItem, PageBreak, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{ParagraphStyle, TableStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Exceptions\ParserException;

/**
 * Parser HTML natif utilisant l'extension DOM de PHP.
 *
 * Convertit un fichier HTML en modèle Document unifié.
 *
 * A LineRun is a run of the line being read; it becomes a TextRun when the
 * line is complete.
 *
 * @phpstan-type LineRun array{text: string, style: ?TextStyle, link: ?TextLink}
 */
class HtmlParser extends AbstractParser implements ParserInterface
{
    /**
     * Elements laid out as blocks: they end the line of text they appear in.
     * Every other element, known or not, is part of the line, as in a browser
     * (<label>, <time>, the <st1:City> of a Word export…).
     */
    private const BLOCK_ELEMENTS = [
        'address', 'article', 'aside', 'blockquote', 'body', 'caption', 'center', 'dd', 'details',
        'dialog', 'dir', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'legend', 'li', 'main', 'menu',
        'nav', 'ol', 'optgroup', 'option', 'p', 'pre', 'search', 'section', 'summary', 'table',
        'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul',
    ];

    /** Elements whose text is code or inert markup, never document content. */
    private const SKIPPED_ELEMENTS = ['script', 'style', 'template'];

    /** White space HTML collapses; a no-break space is not part of it. */
    private const WHITE_SPACE = " \t\r\n\f";

    /**
     * A <meta> tag, up to the end of the text when it is not closed. A value
     * may contain a ">", but only a quote that follows "=" opens one: that of
     * content=O'Brien is a character like any other.
     */
    private const META_TAG = '/<meta\b(?:=\s*+(?:"[^"]*+"|\'[^\']*+\')|[^>=]++|=)*+/i';

    /** A tag with thousands of attributes, see refuseOverloadedTags(). */
    private const OVERLOADED_TAG = '/<[a-z][^\s<>"\'=]*+(\s*+[^\s<>"\'=]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'<>]++))?)(?1){1999}(?1)*+/i';

    /**
     * Charset labels of the web and the mbstring encoding that decodes them.
     * As in browsers, a national standard stands for the Windows code page
     * that extends it: "iso-8859-1" pages do contain “ ” – and €.
     */
    private const CHARSETS = [
        'us-ascii' => 'Windows-1252', 'ascii' => 'Windows-1252', 'iso-8859-1' => 'Windows-1252',
        'latin1' => 'Windows-1252', 'cp1252' => 'Windows-1252', 'windows-1252' => 'Windows-1252',
        'iso-8859-2' => 'ISO-8859-2', 'iso-8859-3' => 'ISO-8859-3', 'iso-8859-4' => 'ISO-8859-4',
        'iso-8859-5' => 'ISO-8859-5', 'iso-8859-6' => 'ISO-8859-6', 'iso-8859-7' => 'ISO-8859-7',
        'iso-8859-8' => 'ISO-8859-8', 'iso-8859-9' => 'Windows-1254', 'iso-8859-10' => 'ISO-8859-10',
        'iso-8859-13' => 'ISO-8859-13', 'iso-8859-14' => 'ISO-8859-14', 'iso-8859-15' => 'ISO-8859-15',
        'iso-8859-16' => 'ISO-8859-16', 'windows-1251' => 'Windows-1251', 'cp1251' => 'Windows-1251',
        'windows-1254' => 'Windows-1254', 'koi8-r' => 'KOI8-R', 'koi8-u' => 'KOI8-U',
        'ibm866' => 'CP866', 'cp866' => 'CP866', 'gb2312' => 'CP936', 'gbk' => 'CP936',
        'gb18030' => 'GB18030', 'big5' => 'CP950', 'euc-kr' => 'UHC', 'ks_c_5601-1987' => 'UHC',
        'euc-jp' => 'eucJP-win', 'iso-2022-jp' => 'ISO-2022-JP', 'shift_jis' => 'SJIS-win',
        'x-sjis' => 'SJIS-win', 'windows-31j' => 'SJIS-win',
    ];

    public function supports(string $extension): bool
    {
        return in_array(strtolower($extension), ['html', 'htm'], true);
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $html = file_get_contents($filename);

        if ($html === false) {
            throw new ParserException("Impossible de lire le fichier HTML : {$filename}");
        }

        $document = new Document('html');

        $dom = $this->loadDom($html);

        $title = $dom->getElementsByTagName('title')->item(0);

        if ($title) {
            $document->setTitle(trim($this->collapseWhiteSpace($title->textContent), self::WHITE_SPACE));
        }

        $body = $dom->getElementsByTagName('body')->item(0);

        if (! $body) {
            return $document;
        }

        $sections = [];
        $loose = new Section('main');

        $this->collectSections($body, $loose, $sections);

        if ($sections === [] || count($loose->getElements()) > 0) {
            $sections[] = $loose;
        }

        foreach ($sections as $section) {
            $document->addSection($section);
        }

        return $document;
    }

    /**
     * Walks the body in document order, opening a new Section on each <section>.
     * Content sitting outside any <section> lands in $loose so it is never
     * dropped — a <table> before the first <section> used to vanish entirely.
     *
     * @param array<int, Section> $sections
     */
    private function collectSections(\DOMNode $parent, Section &$loose, array &$sections): void
    {
        $blocks = [];
        $line   = [];

        foreach ($parent->childNodes as $node) {
            // A wrapper may hold <section> children; descend so their
            // boundaries are honoured wherever they sit in the tree.
            if (! $node instanceof \DOMElement || ! $this->holdsSection($node)) {
                $this->parseNode($node, $blocks, $line);

                continue;
            }

            $this->closeLine($blocks, $line);
            $this->fillSection($loose, $blocks);
            $blocks = [];

            if (strtolower($node->nodeName) !== 'section') {
                $this->collectSections($node, $loose, $sections);

                continue;
            }

            if (count($loose->getElements()) > 0) {
                $sections[] = $loose;
                $loose = new Section('main');
            }

            $section = new Section($node->getAttribute('id'));
            $this->fillSection($section, $this->parseContent($node));
            $sections[] = $section;
        }

        $this->closeLine($blocks, $line);
        $this->fillSection($loose, $blocks);
    }

    private function holdsSection(\DOMElement $node): bool
    {
        $tag = strtolower($node->nodeName);

        return $tag === 'section'
            || (! in_array($tag, self::SKIPPED_ELEMENTS, true) && $node->getElementsByTagName('section')->length > 0);
    }

    /**
     * @param list<BlockElementInterface> $blocks
     */
    private function fillSection(Section $section, array $blocks): void
    {
        foreach ($blocks as $block) {
            $section->addElement($block);
        }
    }

    /**
     * The libxml error mode belongs to the application and is given back as it
     * was found. An application that collects the errors itself keeps those it
     * had pending — PHP offers no way to take out only the ones of this file,
     * which are added to them.
     */
    private function loadDom(string $html): \DOMDocument
    {
        $this->refuseOverloadedTags($html);

        $dom      = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $dom->loadHTML($this->toUtf8($html), LIBXML_NOWARNING | LIBXML_NOERROR);
        } finally {
            if (! $previous) {
                libxml_clear_errors();
            }

            libxml_use_internal_errors($previous);
        }

        return $dom;
    }

    /**
     * libxml compares each attribute with those its tag already has: one
     * megabyte of them keeps it busy for half a minute. A name that comes
     * again is dropped, and costs nothing.
     *
     * @throws ParserException
     */
    private function refuseOverloadedTags(string $html): void
    {
        if ((int) preg_match_all(self::OVERLOADED_TAG, $html, $tags) === 0) {
            return;
        }

        foreach ($tags[0] as $tag) {
            preg_match_all('/\s([^\s<>"\'=]++)/', $tag, $names);

            if (count(array_flip($names[1])) >= 2000) {
                throw new ParserException("Balise HTML illisible : elle porte des milliers d'attributs");
            }
        }
    }

    /**
     * The source as UTF-8, whatever its encoding: byte order mark, else
     * declaration, else UTF-8.
     *
     * Not left to libxml, which settles for ISO-8859-1 at the first accent it
     * meets before the <meta> (a <title> is enough) and changes encoding when
     * it reaches it. It obeys the first declaration only: ours goes ahead of
     * the file, whose own declarations — a forwarded e-mail has some in its
     * body — then change nothing. </head> keeps the content of a fragment
     * ("<section>…") out of the <head> this <meta> opens.
     */
    private function toUtf8(string $html): string
    {
        $encoding = 'utf-8';

        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        } elseif (str_starts_with($html, "\xFF\xFE")) {
            $html = mb_convert_encoding(substr($html, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($html, "\xFE\xFF")) {
            $html = mb_convert_encoding(substr($html, 2), 'UTF-8', 'UTF-16BE');
        } else {
            $charset = $this->declaredCharset($html) ?? 'utf-8';

            if (isset(self::CHARSETS[$charset])) {
                $html = mb_convert_encoding($html, 'UTF-8', self::CHARSETS[$charset]);
            } elseif (! in_array($charset, ['utf-8', 'utf8'], true) && ! mb_check_encoding($html, 'UTF-8')) {
                // A charset mbstring does not know; libxml may (windows-1250…).
                $encoding = $charset;
            }
        }

        if ($encoding === 'utf-8' && ! mb_check_encoding($html, 'UTF-8')) {
            $html = self::decodeStrayBytes($html);
        }

        return "<meta charset=\"{$encoding}\"></head>{$html}";
    }

    /**
     * Reads as Windows-1252 the bytes that are not UTF-8, and leaves the
     * others alone. Not left to libxml either: 2.9 reads them, and all that
     * follows, as ISO-8859-1, and 2.15 replaces them ("Caf\u{FFFD}").
     */
    private static function decodeStrayBytes(string $html): string
    {
        $character = '(?:[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
            . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})';

        return preg_replace_callback(
            "/{$character}(*SKIP)(*FAIL)|(?:(?!{$character})[\x80-\xFF])++/",
            static fn (array $match): string => mb_convert_encoding($match[0], 'UTF-8', 'Windows-1252'),
            $html,
        ) ?? mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
    }

    /**
     * Encodage déclaré par le document. La déclaration ne peut vivre que dans
     * le prologue, et dans un attribut précis : chercher « encoding » ou
     * « charset= » n'importe où faisait passer pour déclaré tout texte
     * employant le mot.
     */
    private function declaredCharset(string $html): ?string
    {
        $bodyStart = stripos($html, '<body');
        $prologue  = $this->withoutCommentsAndScripts(substr($html, 0, $bodyStart === false ? 4096 : $bodyStart));

        if (preg_match('/<\?xml[^>]*\bencoding\s*=\s*["\']?([\w.:-]+)/i', $prologue, $m) === 1) {
            return strtolower($m[1]);
        }

        preg_match_all(self::META_TAG, $prologue, $metas);

        foreach ($metas[0] as $meta) {
            preg_match_all('/(?<![a-z-])([a-z-]++)\s*+=\s*+(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']\S*))/i', rtrim($meta, '/'), $matches, PREG_SET_ORDER);
            $attributes = [];

            foreach ($matches as $match) {
                $attributes[strtolower($match[1])] ??= trim(implode('', array_slice($match, 2)));
            }

            $charset = $attributes['charset'] ?? '';

            if ($charset === ''
                && strtolower($attributes['http-equiv'] ?? '') === 'content-type'
                && preg_match('/\bcharset\s*=\s*["\']?([\w.:-]+)/i', $attributes['content'] ?? '', $m) === 1) {
                $charset = $m[1];
            }

            if (preg_match('/^[\w.:-]+$/D', $charset) === 1) {
                return strtolower($charset);
            }
        }

        return null;
    }

    /**
     * Not done with one regular expression: a <head> may hold megabytes of
     * scripts, more than PCRE agrees to go through.
     */
    private function withoutCommentsAndScripts(string $html): string
    {
        $lower = strtolower($html);
        $kept  = '';
        $from  = 0;

        while (preg_match('/<!--|<script\b/', $lower, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
            [$opening, $start] = $m[0];

            $closing = $opening === '<!--' ? '-->' : '</script';
            $end     = strpos($lower, $closing, $start);

            if ($end === false) {
                break;
            }

            $kept .= substr($html, $from, $start - $from);
            $from  = $end + strlen($closing);
        }

        return $kept . substr($html, $from);
    }

    /* -------------------------------------------------------------
     | Content
     |------------------------------------------------------------- */

    /**
     * The content of an element as blocks, in document order: paragraphs,
     * lists, tables, images…
     *
     * @return list<BlockElementInterface>
     */
    private function parseContent(
        \DOMNode $parent,
        ?TextLink $link = null,
        ?TextStyle $style = null,
        bool $preserveSpace = false,
    ): array {
        $blocks = [];
        $line   = [];

        foreach ($parent->childNodes as $node) {
            $this->parseNode($node, $blocks, $line, $link, $style, $preserveSpace);
        }

        $this->closeLine($blocks, $line);

        return $blocks;
    }

    /**
     * Reads one node. Text and inline elements extend the current line,
     * whether or not it sits in a <p>; a block or an image ends it.
     *
     * $link, $style and $preserveSpace come from the enclosing elements:
     * every run produced below <a>, <strong>, <span style>… carries the
     * hyperlink and the sum of the styles.
     *
     * @param list<BlockElementInterface> $blocks blocks read so far
     * @param list<LineRun>               $line   runs of the paragraph being read
     */
    private function parseNode(
        \DOMNode $node,
        array &$blocks,
        array &$line,
        ?TextLink $link = null,
        ?TextStyle $style = null,
        bool $preserveSpace = false,
    ): void {
        if ($node->nodeType === XML_TEXT_NODE) {
            $this->appendText($line, $node->textContent, $link, $style, $preserveSpace);

            return;
        }

        if (! $node instanceof \DOMElement) {
            return;
        }

        $tag = strtolower($node->nodeName);

        if (in_array($tag, self::SKIPPED_ELEMENTS, true)) {
            return;
        }

        if ($tag === 'br') {
            $this->appendLineBreak($line, $link);

            return;
        }

        $preserveSpace = $this->preservesSpace($node, $tag, $preserveSpace);

        if ($tag === 'img') {
            $image = $this->parseImage($node);

            if ($image !== null) {
                $this->closeLine($blocks, $line);
                $blocks[] = $image;
            }

            return;
        }

        if (in_array($tag, self::BLOCK_ELEMENTS, true)) {
            $this->closeLine($blocks, $line);
            array_push($blocks, ...$this->parseBlock($node, $tag, $link, $style, $preserveSpace));

            return;
        }

        $style = $this->inlineStyle($node, $tag, $style);

        if ($tag === 'a') {
            $link = $this->extractLink($node) ?? $link;
        }

        foreach ($node->childNodes as $child) {
            $this->parseNode($child, $blocks, $line, $link, $style, $preserveSpace);
        }
    }

    /**
     * @return list<BlockElementInterface>
     */
    private function parseBlock(\DOMElement $node, string $tag, ?TextLink $link, ?TextStyle $style, bool $preserveSpace): array
    {
        return match ($tag) {
            'p'          => $this->parseParagraph($node, $link, $style, $preserveSpace),
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6'
                         => $this->parseHeading($node, (int) $tag[1]),
            'ul', 'ol'   => $this->parseList($node),
            'table'      => [$this->parseTable($node)],
            'hr'         => [new PageBreak()],
            // Any other block (<div>, <aside>, <blockquote>, <figure>, <dd>…)
            // is a container: what it carries is kept, blocks and text alike.
            default      => $this->parseContent($node, $link, $style, $preserveSpace),
        };
    }

    /**
     * An <hr> stands for a page break between the blocks of a page. In a
     * heading, a list or a cell it is only a rule, and the break would cut
     * the list or the table in two.
     *
     * @param list<BlockElementInterface> $blocks
     *
     * @return list<BlockElementInterface>
     */
    private function withoutPageBreaks(array $blocks): array
    {
        return array_values(array_filter($blocks, static fn (BlockElementInterface $block): bool => ! $block instanceof PageBreak));
    }

    /**
     * An image is an element of its own in the model: one in the middle of a
     * paragraph splits it, and each part keeps the paragraph style.
     *
     * @return list<BlockElementInterface>
     */
    private function parseParagraph(\DOMElement $node, ?TextLink $link, ?TextStyle $textStyle, bool $preserveSpace): array
    {
        $blocks = $this->parseContent($node, $link, $textStyle, $preserveSpace);

        // <p><br></p> is how editors write an empty line.
        if ($blocks === [] && $node->getElementsByTagName('br')->length > 0) {
            $blocks[] = (new Paragraph())->addRun(new TextRun("\n"));
        }

        $style = $this->extractParagraphStyle($node);

        foreach ($blocks as $block) {
            if ($style !== null && $block instanceof Paragraph && $block->getStyle() === null) {
                $block->setStyle(clone $style);
            }
        }

        return $blocks;
    }

    /**
     * A heading is a single run of text on a single line. Its images come
     * before or after it, depending on where they sit.
     *
     * @return list<BlockElementInterface>
     */
    private function parseHeading(\DOMElement $node, int $level): array
    {
        $before = [];
        $after  = [];
        $texts  = [];

        foreach ($this->withoutPageBreaks($this->parseContent($node)) as $block) {
            if ($block instanceof Paragraph) {
                $texts[] = str_replace("\n", ' ', $block->getPlainText());
            } elseif ($texts === []) {
                $before[] = $block;
            } else {
                $after[] = $block;
            }
        }

        if ($texts === []) {
            return $before;
        }

        return [...$before, (new Section())->addHeading(implode(' ', $texts), $level), ...$after];
    }

    /**
     * HTML white-space processing: blanks and line feeds of the source
     * collapse to one space, which is not rendered at the beginning of a line
     * nor after another space.
     *
     * @param list<LineRun> $line
     */
    private function appendText(array &$line, string $text, ?TextLink $link, ?TextStyle $style, bool $preserveSpace): void
    {
        $last = count($line) - 1;

        if ($preserveSpace) {
            $text = str_replace(["\r\n", "\r"], "\n", $text);

            // Highlighted code is a <span> per token: one run is enough for
            // tokens that look the same. There can be 100 000 of them, so the
            // text is extended where it is, never copied.
            if ($last >= 0 && $line[$last]['style'] === $style && $line[$last]['link'] === $link) {
                $line[$last]['text'] .= $text;

                return;
            }
        } else {
            $text = $this->collapseWhiteSpace($text);

            if ($last < 0 || in_array(substr($line[$last]['text'], -1), [' ', "\n"], true)) {
                $text = ltrim($text, ' ');
            }
        }

        if ($text !== '') {
            $line[] = ['text' => $text, 'style' => $style, 'link' => $link];
        }
    }

    /**
     * @param list<LineRun> $line
     */
    private function appendLineBreak(array &$line, ?TextLink $link): void
    {
        $this->trimLineEnd($line, ' ');

        $line[] = ['text' => "\n", 'style' => null, 'link' => $link];
    }

    /**
     * Turns the runs read so far into a paragraph. Blanks and line breaks at
     * its edges are spacing between blocks, not content.
     *
     * @param list<BlockElementInterface> $blocks
     * @param list<LineRun>               $line
     */
    private function closeLine(array &$blocks, array &$line): void
    {
        $this->trimLineEnd($line, " \t\n");

        $paragraph = new Paragraph();

        foreach ($line as ['text' => $text, 'style' => $style, 'link' => $link]) {
            if ($paragraph->getRuns() === []) {
                $text = ltrim($text, "\n");
            }

            // The runs of an element are read with the same style; each one
            // gets its own, so that editing a run leaves the others alone.
            if ($text !== '') {
                $paragraph->addRun(new TextRun($text, $style === null ? null : clone $style, $link));
            }
        }

        if ($paragraph->getRuns() !== []) {
            $blocks[] = $paragraph;
        }

        $line = [];
    }

    /**
     * @param list<LineRun> $line
     */
    private function trimLineEnd(array &$line, string $characters): void
    {
        while (($last = array_pop($line)) !== null) {
            $last['text'] = rtrim($last['text'], $characters);

            if ($last['text'] !== '') {
                $line[] = $last;

                return;
            }
        }
    }

    private function collapseWhiteSpace(string $text): string
    {
        return preg_replace('/[' . self::WHITE_SPACE . ']+/', ' ', $text) ?? $text;
    }

    private function preservesSpace(\DOMElement $node, string $tag, bool $inherited): bool
    {
        $value = strtolower($this->parseCssProperties($node->getAttribute('style'))['white-space'] ?? '');

        return match ($value) {
            'pre', 'pre-wrap', 'break-spaces' => true,
            'normal', 'nowrap', 'pre-line'    => false,
            default                           => $tag === 'pre' || $inherited,
        };
    }

    /**
     * Style of the text of an inline element: what it inherits, what its tag
     * means, then its own CSS, which has the last word — Google Docs wraps
     * whole documents in <b style="font-weight:normal">.
     */
    private function inlineStyle(\DOMElement $node, string $tag, ?TextStyle $inherited): ?TextStyle
    {
        $style = match ($tag) {
            'strong', 'b' => $this->derive($inherited)->setBold(),
            'em', 'i'     => $this->derive($inherited)->setItalic(),
            'u'           => $this->derive($inherited)->setUnderline(),
            default       => $inherited,
        };

        return $this->extractTextStyle($node, $style);
    }

    private function derive(?TextStyle $style): TextStyle
    {
        return $style === null ? TextStyle::make() : clone $style;
    }

    /**
     * A bare fragment href ("#intro") becomes an internal anchor, anything
     * else an external URL — TextLink::getHref() recomposes both.
     */
    private function extractLink(\DOMElement $node): ?TextLink
    {
        $href = trim($node->getAttribute('href'));

        if ($href === '') {
            return null;
        }

        $title = $node->getAttribute('title');

        if (str_starts_with($href, '#')) {
            return TextLink::make('', ltrim($href, '#'), $title);
        }

        return TextLink::make($href, '', $title);
    }

    /**
     * The list, after what its markup puts ahead of the first item (an
     * introduction in a <p>…), which has neither bullet nor number.
     *
     * @return list<BlockElementInterface>
     */
    private function parseList(\DOMElement $node): array
    {
        $isOrdered = strtolower($node->nodeName) === 'ol';

        $start = $isOrdered ? filter_var($node->getAttribute('start'), FILTER_VALIDATE_INT) : false;

        $list = new ListBlock(
            $isOrdered ? ListBlock::STYLE_ORDERED : ListBlock::STYLE_BULLET,
            $start === false ? 1 : $start,
        );

        $wrappers = [];
        $this->findItemWrappers($node, $wrappers);

        $before = [];
        $this->fillList($list, $before, $node, $wrappers);

        return $list->isEmpty() ? $before : [...$before, $list];
    }

    /**
     * Reads the items of a list. Authors, and libxml when it repairs a page,
     * leave more than <li> between <ul> and </ul>: elements around the items
     * (<ul><div><li>…), text, paragraphs and images between them. All that is
     * not in an item continues the previous one, as it does on screen.
     *
     * @param list<BlockElementInterface> $before   what comes ahead of the first item
     * @param array<int, \DOMElement>     $wrappers elements around the items, by object id
     */
    private function fillList(
        ListBlock $list,
        array &$before,
        \DOMElement $parent,
        array $wrappers,
        ?TextLink $link = null,
        ?TextStyle $style = null,
        bool $preserveSpace = false,
    ): void {
        $blocks = [];
        $line   = [];

        foreach ($parent->childNodes as $child) {
            $tag      = $child instanceof \DOMElement ? strtolower($child->nodeName) : '';
            $isNested = $tag === 'ul' || $tag === 'ol';

            if (! $child instanceof \DOMElement || ! ($isNested || $tag === 'li' || isset($wrappers[spl_object_id($child)]))) {
                $this->parseNode($child, $blocks, $line, $link, $style, $preserveSpace);

                continue;
            }

            $this->closeLine($blocks, $line);
            $this->continueList($list, $before, $blocks);
            $blocks = [];

            if ($tag === 'li') {
                $list->addItem($this->parseListItem($child, $link, $style, $preserveSpace));
            } elseif ($isNested) {
                // Some editors and Word exports place a nested list as a
                // sibling of the <li> it belongs to rather than inside it.
                $blocks = $this->parseList($child);

                if ($blocks !== [] && $list->isEmpty()) {
                    $list->addText('');
                }
            } else {
                $this->fillList(
                    $list,
                    $before,
                    $child,
                    $wrappers,
                    $tag === 'a' ? $this->extractLink($child) ?? $link : $link,
                    $this->inlineStyle($child, $tag, $style),
                    $this->preservesSpace($child, $tag, $preserveSpace),
                );
            }
        }

        $this->closeLine($blocks, $line);
        $this->continueList($list, $before, $blocks);
    }

    /**
     * Adds blocks found outside the items to the last item.
     *
     * @param list<BlockElementInterface> $before
     * @param list<BlockElementInterface> $blocks
     */
    private function continueList(ListBlock $list, array &$before, array $blocks): void
    {
        $items  = $list->getItems();
        $blocks = $this->withoutPageBreaks($blocks);

        if ($items === []) {
            array_push($before, ...$blocks);

            return;
        }

        foreach ($blocks as $block) {
            $items[count($items) - 1]->addBlock($block);
        }
    }

    /**
     * Collects the elements that stand between a list and its items — not
     * those of a list nested in it, nor of a table. One pass for the whole
     * list: looking below each wrapper in turn would read the innermost
     * elements once per level.
     *
     * @param array<int, \DOMElement> $wrappers by object id, valid as long as the object is held
     *
     * @return bool whether there is an item below $node
     */
    private function findItemWrappers(\DOMElement $node, array &$wrappers): bool
    {
        $holdsItem = false;

        foreach ($node->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if ($tag === 'li') {
                $holdsItem = true;
            } elseif (! in_array($tag, ['ul', 'ol', 'table', ...self::SKIPPED_ELEMENTS], true)
                && $this->findItemWrappers($child, $wrappers)) {
                $wrappers[spl_object_id($child)] = $child;
                $holdsItem = true;
            }
        }

        return $holdsItem;
    }

    /**
     * The first paragraph is the label of the item, wrapped in <p> or not —
     * <li><p>text</p></li> is what rich-text editors emit. The rest (nested
     * lists, other paragraphs, images…) are its child blocks.
     */
    private function parseListItem(\DOMElement $node, ?TextLink $link, ?TextStyle $style, bool $preserveSpace): ListItem
    {
        $item     = new ListItem();
        $hasLabel = false;

        foreach ($this->withoutPageBreaks($this->parseContent($node, $link, $style, $preserveSpace)) as $block) {
            if ($hasLabel || ! $block instanceof Paragraph) {
                $item->addBlock($block);

                continue;
            }

            $hasLabel = true;

            foreach ($block->getRuns() as $run) {
                $item->addRun($run);
            }
        }

        return $item;
    }

    private function parseTable(\DOMElement $node): Table
    {
        $table = new Table();

        $tableStyle = $this->extractTableStyle($node);
        if ($tableStyle) {
            $table->setStyle($tableStyle);
        }

        foreach ($this->ownRows($node) as $tr) {
            $row = new TableRow();
            $isHeader = $this->isHeaderRow($tr);

            foreach ($tr->childNodes as $td) {
                if (! $td instanceof \DOMElement) {
                    continue;
                }

                $tag = strtolower($td->nodeName);

                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }

                $cell = new TableCell();

                $colspanAttr = $td->getAttribute('colspan');
                if ($colspanAttr) {
                    $cell->setColspan((int) $colspanAttr);
                }

                $rowspanAttr = $td->getAttribute('rowspan');
                if ($rowspanAttr) {
                    $cell->setRowspan((int) $rowspanAttr);
                }

                // Headers are rows in the model: the one of a single line is
                // told apart by its bold text.
                $style = $tag === 'th' && ! $isHeader ? TextStyle::make()->setBold() : null;

                foreach ($this->cellBlocks($this->withoutPageBreaks($this->parseContent($td, null, $style))) as $block) {
                    $cell->addElement($block);
                }

                if ($cell->getElements() === []) {
                    $cell->addElement((new Paragraph())->addRun(new TextRun('')));
                }

                $row->addCell($cell);
            }

            if ($isHeader) {
                $row->setHeader();
            }

            $table->addRow($row);
        }

        return $table;
    }

    /**
     * The rows of a table, without those of the tables nested in its cells.
     * They are looked for at any depth above the cells: libxml keeps the
     * <form> or <div> an author has put between <table> and <tr>.
     *
     * @return list<\DOMElement>
     */
    private function ownRows(\DOMElement $parent): array
    {
        $rows = [];

        foreach ($parent->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif ($tag !== 'table') {
                array_push($rows, ...$this->ownRows($child));
            }
        }

        return $rows;
    }

    /**
     * A row of <thead>, or one made of <th> only: a <th> next to a <td> heads
     * its line, not the columns. A blank <td> says nothing — it is the corner
     * of the table, or the head of a column of buttons — unless it follows a
     * lone <th>: that is a line whose value is missing.
     */
    private function isHeaderRow(\DOMElement $row): bool
    {
        if ($row->parentNode !== null && strtolower($row->parentNode->nodeName) === 'thead') {
            return true;
        }

        $tags = [];

        foreach ($row->childNodes as $cell) {
            $tag = strtolower($cell->nodeName);

            if ($cell instanceof \DOMElement && $tag === 'td' && ! $this->isBlank($cell)) {
                return false;
            }

            if ($tag === 'th' || $tag === 'td') {
                $tags[] = $tag;
            }
        }

        $heads = count(array_keys($tags, 'th', true));

        return $heads > 1 || $tags === ['th'] || ($heads === 1 && $tags[0] === 'td');
    }

    private function isBlank(\DOMElement $cell): bool
    {
        return preg_match('/[^\s\x{A0}]/u', $cell->textContent) !== 1
            && $cell->getElementsByTagName('img')->length === 0;
    }

    /**
     * Content of a cell, reduced to what every format shows in a cell. The
     * lists and tables found there become paragraphs: TableCell::getPlainText(),
     * which spreadsheets and presentations are written from, only knows the
     * text of paragraphs. The empty lines editors fill a cell with are left out.
     *
     * @param list<BlockElementInterface> $blocks
     *
     * @return list<BlockElementInterface>
     */
    private function cellBlocks(array $blocks, int $depth = 0): array
    {
        $flat = [];

        foreach ($blocks as $block) {
            if ($block instanceof ListBlock) {
                array_push($flat, ...$this->listAsParagraphs($block, $depth));
            } elseif ($block instanceof Table) {
                array_push($flat, ...$this->tableAsParagraphs($block));
            } elseif (! $block instanceof Paragraph || $block->getPlainText() !== "\n") {
                $flat[] = $block;
            }
        }

        return $flat;
    }

    /**
     * One paragraph per item, with its bullet or number.
     *
     * @return list<BlockElementInterface>
     */
    private function listAsParagraphs(ListBlock $list, int $depth): array
    {
        $flat   = [];
        $number = $list->getStart();

        foreach ($list->getItems() as $item) {
            $marker    = $list->isOrdered() ? $number++ . '. ' : '• ';
            $paragraph = (new Paragraph())->addRun(new TextRun(str_repeat('  ', $depth) . $marker));

            foreach ($item->getRuns() as $run) {
                $paragraph->addRun($run);
            }

            $flat[] = $paragraph;
            array_push($flat, ...$this->cellBlocks(array_values($item->getBlocks()), $depth + 1));
        }

        return $flat;
    }

    /**
     * One paragraph per row of text, its cells separated by a bar. A row that
     * has a single filled cell, or something else than text — both usual in
     * the layout tables of e-mails — is replaced by the content of its cells.
     *
     * @return list<BlockElementInterface>
     */
    private function tableAsParagraphs(Table $table): array
    {
        $flat = [];

        foreach ($table->getRows() as $row) {
            $blocks    = [];
            $paragraph = new Paragraph();
            $textOnly  = true;
            $filled    = 0;

            foreach ($row->getCells() as $cell) {
                $separator = ' | ';

                foreach ($cell->getElements() as $element) {
                    if (! $element instanceof Paragraph) {
                        $textOnly = false;

                        if ($element instanceof BlockElementInterface) {
                            $blocks[] = $element;
                        }

                        continue;
                    }

                    if ($element->getPlainText() === '') {
                        continue;
                    }

                    if ($paragraph->getRuns() !== []) {
                        $paragraph->addRun(new TextRun($separator));
                    }

                    foreach ($element->getRuns() as $run) {
                        $paragraph->addRun($run);
                    }

                    $filled   += $separator === ' | ' ? 1 : 0;
                    $separator = ' ';
                    $blocks[]  = $element;
                }
            }

            if ($textOnly && $filled > 1) {
                $flat[] = $paragraph;
            } else {
                array_push($flat, ...$blocks);
            }
        }

        return $flat;
    }

    private function parseImage(\DOMElement $node): ?Image
    {
        $src = $node->getAttribute('src');
        $alt = $node->getAttribute('alt');
        $width = (int) ($node->getAttribute('width') ?: 0);
        $height = (int) ($node->getAttribute('height') ?: 0);

        return $src === '' ? null : new Image($src, $width, $height, $alt);
    }

    /* -------------------------------------------------------------
     | Style Extraction
     |------------------------------------------------------------- */

    private function extractTableStyle(\DOMElement $node): ?TableStyle
    {
        $css = $node->getAttribute('style');

        if (! $css) {
            return null;
        }

        $props = $this->parseCssProperties($css);
        $style = TableStyle::make();
        $hasProps = false;

        if (isset($props['border-color'])) {
            $style->setBorderColor($props['border-color']);
            $hasProps = true;
        }

        if (isset($props['border-width'])) {
            $style->setBorderWidth($this->parsePtValue($props['border-width']));
            $hasProps = true;
        }

        if (isset($props['border-style'])) {
            $bs = \Paperdoc\Enum\BorderStyle::tryFrom($props['border-style']);

            if ($bs) {
                $style->setBorderStyle($bs);
                $hasProps = true;
            }
        }

        return $hasProps ? $style : null;
    }

    private function extractParagraphStyle(\DOMElement $node): ?ParagraphStyle
    {
        $cssStyle = $node->getAttribute('style');

        if (! $cssStyle) {
            return null;
        }

        $style = ParagraphStyle::make();
        $props = $this->parseCssProperties($cssStyle);

        if (isset($props['text-align'])) {
            $alignment = Alignment::tryFrom($props['text-align']);

            if ($alignment) {
                $style->setAlignment($alignment);
            }
        }

        if (isset($props['margin-top'])) {
            $style->setSpaceBefore($this->parsePtValue($props['margin-top']));
        }

        if (isset($props['margin-bottom'])) {
            $style->setSpaceAfter($this->parsePtValue($props['margin-bottom']));
        }

        if (isset($props['line-height'])) {
            $style->setLineSpacing((float) $props['line-height']);
        }

        return $style;
    }

    private function extractTextStyle(\DOMElement $node, ?TextStyle $base = null): ?TextStyle
    {
        $cssStyle = $node->getAttribute('style');

        if (! $cssStyle) {
            return $base;
        }

        $props = $this->parseCssProperties($cssStyle);

        // Tells how the text is read (cf. preservesSpace()), not how it looks:
        // HtmlRenderer puts it around text that has no style.
        unset($props['white-space']);

        if ($props === []) {
            return $base;
        }

        $style = $this->derive($base);

        if (isset($props['font-family'])) {
            $family = explode(',', $props['font-family'])[0];
            $style->setFontFamily(trim($family, " '\""));
        }

        if (isset($props['font-size'])) {
            $style->setFontSize($this->parsePtValue($props['font-size']));
        }

        if (isset($props['color'])) {
            $style->setColor($props['color']);
        }

        $weight = strtolower($props['font-weight'] ?? '');

        if (is_numeric($weight)) {
            $style->setBold((int) $weight >= 600);
        } elseif ($weight === 'bold' || $weight === 'normal') {
            $style->setBold($weight === 'bold');
        }

        $slant = strtolower($props['font-style'] ?? '');

        if ($slant === 'italic' || $slant === 'normal') {
            $style->setItalic($slant === 'italic');
        }

        if (isset($props['text-decoration']) && str_contains($props['text-decoration'], 'underline')) {
            $style->setUnderline();
        }

        return $style;
    }

    /**
     * @return array<string, string>
     */
    private function parseCssProperties(string $css): array
    {
        $props = [];
        $pairs = explode(';', $css);

        foreach ($pairs as $pair) {
            $pair = trim($pair);

            if ($pair === '') {
                continue;
            }

            $parts = explode(':', $pair, 2);

            if (count($parts) === 2) {
                $props[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $props;
    }

    private function parsePtValue(string $value): float
    {
        $value = trim($value);

        if (str_ends_with($value, 'pt')) {
            return (float) rtrim($value, 'pt');
        }

        if (str_ends_with($value, 'px')) {
            return (float) rtrim($value, 'px') * 0.75;
        }

        if (str_ends_with($value, 'em')) {
            return (float) rtrim($value, 'em') * 12;
        }

        return (float) $value;
    }
}
