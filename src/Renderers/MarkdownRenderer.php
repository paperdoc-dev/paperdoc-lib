<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\{DocumentElementInterface, DocumentInterface};
use Paperdoc\Document\{
    Blockquote,
    Bookmark,
    CodeBlock,
    Heading,
    HorizontalRule,
    Image,
    ListBlock,
    ListItem,
    PageBreak,
    Paragraph,
    Section,
    Table,
    TableCell,
    TextRun,
};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Parsers\MarkdownParser;
use Paperdoc\Support\Xml;

/**
 * A piece with a label is a link whose text mixes formats; the label is that text, rendered.
 *
 * @phpstan-type Piece array{text: string, look: string, code: bool, link: ?TextLink, note: ?string, label?: string}
 */
class MarkdownRenderer extends AbstractRenderer
{
    /** An address standing in a text, as far as no character of it needs a backslash wherever it stands. */
    private const BARE_URL = '(?<![\p{L}\p{N}])(?:(?:https?|ftp):\/\/|www\.)[\p{L}\p{N}](?:[^\s<>`\\\\\]]++|\\\\(?=[\p{L}\p{N}])|\](?!\())*+';

    public function getFormat(): string
    {
        return 'md';
    }

    private ?\Paperdoc\Support\TocResolver $tocResolver = null;
    /** @var list<string> */
    private array $sectionFootnotes = [];
    private bool $isMarkdownDocument = false;

    public function render(DocumentInterface $document): string
    {
        $this->tocResolver = new \Paperdoc\Support\TocResolver($document);
        $this->isMarkdownDocument = (new MarkdownParser())->supports($document->getFormat());
        $parts = [];

        $frontMatter = $this->buildFrontMatterData($document);

        if ($frontMatter !== []) {
            $parts[] = $this->renderFrontMatter($frontMatter);
        }

        foreach ($document->getSections() as $section) {
            $parts[] = $this->renderSection($section);
        }

        return implode("\n", $parts);
    }

    /* ------------------------------------------------------------- */

    /**
     * Merges the typed document properties (v1.0.0) and the loose
     * metadata bag into a single frontmatter map. Typed keys win on
     * collision; empty typed fields are omitted entirely.
     *
     * @return array<string, mixed>
     */
    private function buildFrontMatterData(DocumentInterface $document): array
    {
        $data = [];

        $properties = $document instanceof \Paperdoc\Document\Document
            ? $document->getProperties()
            : null;

        if ($properties !== null) {
            if ($document->getTitle() !== '') {
                $data['title'] = $document->getTitle();
            }

            foreach ([
                'author'      => $properties->getAuthor(),
                'subject'     => $properties->getSubject(),
                'description' => $properties->getDescription(),
                'keywords'    => $properties->getKeywords(),
                'language'    => $properties->getLanguage(),
            ] as $key => $value) {
                if ($value !== '') {
                    $data[$key] = $value;
                }
            }

            if ($properties->getCreatedAt() !== null) {
                $data['created'] = $properties->getCreatedAt()->format('Y-m-d\TH:i:sP');
            }
            if ($properties->getModifiedAt() !== null) {
                $data['modified'] = $properties->getModifiedAt()->format('Y-m-d\TH:i:sP');
            }
        }

        foreach ($document->getMetadata() as $key => $value) {
            // Kept for thumbnails: the path of a file of this machine is
            // nothing to tell the readers of the document.
            if ($key !== 'source_file') {
                $data[$key] ??= $value;
            }
        }

        return $data;
    }

    /** @param array<string, mixed> $metadata */
    private function renderFrontMatter(array $metadata): string
    {
        $yaml = "---\n";

        foreach ($metadata as $key => $value) {
            $yaml .= sprintf("%s: %s\n", $key, $this->yamlScalar($value));
        }

        $yaml .= "---\n";

        return $yaml;
    }

    /**
     * Serialises a frontmatter value as a YAML scalar. Plain strings
     * without YAML-sensitive characters are emitted as-is; anything
     * else (colons, quotes, leading/trailing spaces, non-strings) is
     * JSON-encoded — JSON scalars are valid YAML.
     */
    private function yamlScalar(mixed $value): string
    {
        if (! is_string($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $isPlainSafe = $value !== ''
            && ! preg_match('/[:#\[\]{}&*!|>\'"%@`\r\n\t]/', $value)
            && $value === trim($value);

        if ($isPlainSafe) {
            return $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function renderSection(Section $section): string
    {
        $this->sectionFootnotes = [];
        $md = '';

        foreach ($section->getElements() as $element) {
            $md .= $this->renderBlock($element);
        }

        $md .= $this->renderFootnotesBlock();

        return $md;
    }

    /** @param bool $nested whether the element belongs to a list item or a quotation */
    private function renderBlock(DocumentElementInterface $element, bool $nested = false): string
    {
        return match (true) {
            $element instanceof Heading        => $this->renderHeading($element) . "\n\n",
            $element instanceof Paragraph      => $this->renderParagraph($element, $nested) . "\n\n",
            $element instanceof ListBlock      => $this->renderList($element, '') . "\n",
            $element instanceof Blockquote     => $this->renderBlockquote($element) . "\n",
            $element instanceof CodeBlock      => $this->renderCodeBlock($element) . "\n\n",
            $element instanceof Bookmark       => $this->renderBookmark($element) . "\n\n",
            $element instanceof Table          => $this->renderTable($element) . "\n",
            $element instanceof Image          => $this->renderImage($element) . "\n\n",
            // Markdown's CommonMark thematic-break: a line of dashes
            // surrounded by blank lines. The visual width / colour
            // properties of HorizontalRule are lost in MD (the format
            // has no notion of those) — we keep the semantic break.
            $element instanceof HorizontalRule => "---\n\n",
            $element instanceof \Paperdoc\Document\TableOfContents => $this->renderTableOfContents($element),
            $element instanceof PageBreak      => "---\n\n",
            default                            => '',
        };
    }

    private function renderHeading(Heading $heading): string
    {
        $level = max(1, min(6, $heading->getLevel()));
        $content = $this->renderHeadingText($heading->getRuns());

        if ($heading->hasId()) {
            $content = rtrim($content) . ' {#' . $heading->getId() . '}';
        }

        return str_repeat('#', $level) . ' ' . $content;
    }

    /**
     * A heading holds on one line, and hashes at its end would be taken
     * for the optional closing sequence ("## Title ##").
     *
     * @param TextRun[] $runs
     */
    private function renderHeadingText(array $runs): string
    {
        $content = $this->singleLine($this->renderRuns($runs, true));

        return preg_replace('/(?<!\S)#+$/D', '\\\\$0', $content) ?? $content;
    }

    private function singleLine(string $text): string
    {
        return trim(preg_replace('/(?<!\s)\s*[\r\n]\s*/', ' ', $text) ?? $text);
    }

    private function renderList(ListBlock $list, string $indent): string
    {
        $md = '';
        $counter = $list->getStart();

        foreach ($list->getItems() as $item) {
            $marker = $list->isOrdered() ? ($counter . '. ') : '- ';
            // What belongs to an item is indented to the column its text
            // starts at, i.e. by the width of the marker.
            $childIndent = $indent . str_repeat(' ', strlen($marker));
            $label = $this->escapeBlockStart($this->renderRuns($item->getRuns(), isPart: $item->hasChildren()), true);
            $md .= $indent . $marker . $this->indentLines($label, $childIndent, false) . "\n";

            foreach ($item->getBlocks() as $child) {
                if ($child instanceof ListBlock) {
                    $md .= $this->renderList($child, $childIndent);
                } else {
                    $block = rtrim($this->renderBlock($child, true));
                    $md .= $block === '' ? '' : $this->indentLines($block, $childIndent) . "\n";
                }
            }

            if ($list->isOrdered()) {
                $counter++;
            }
        }

        return $md;
    }

    private function indentLines(string $text, string $indent, bool $firstLine = true): string
    {
        $text = preg_replace('/\n(?=[^\n])/', "\n" . $indent, $text) ?? $text;

        return ($firstLine ? $indent : '') . $text;
    }

    private function renderBlockquote(Blockquote $quote): string
    {
        $inner = '';

        foreach ($quote->getElements() as $child) {
            $inner .= $this->renderBlock($child, true);
        }

        $inner = rtrim($inner);

        if ($inner === '') {
            return '';
        }

        $lines = explode("\n", $inner);
        $md = '';

        foreach ($lines as $line) {
            $md .= '> ' . $line . "\n";
        }

        return $md;
    }

    private function renderCodeBlock(CodeBlock $code): string
    {
        return $this->fence($code->getCode(), $code->getLanguage());
    }

    private function fence(string $code, string $language = ''): string
    {
        $fence = $this->backticksAround($code, 3);
        $language = $this->singleLine(str_replace('`', '', $language));

        return $fence . $language . "\n" . $code . "\n" . $fence;
    }

    /**
     * Backticks that can delimit a code: more of them than anywhere in it,
     * or the first "```" it quotes would close it.
     */
    private function backticksAround(string $code, int $minimum): string
    {
        $size = $minimum;

        foreach (preg_split('/[^`]+/', $code) ?: [] as $run) {
            $size = max($size, strlen($run) + 1);
        }

        return str_repeat('`', $size);
    }

    private function codeSpan(string $code): string
    {
        $code = preg_replace('/\s*\n\s*/', ' ', $code) ?? $code;
        $ticks = $this->backticksAround($code, 1);
        // One space on each side is dropped by readers.
        $padding = preg_match('/^`|`$|^ .*[^ ].* $/D', $code) === 1 ? ' ' : '';

        return $ticks . $padding . $code . $padding . $ticks;
    }

    /** Whether a run is code as MarkdownParser stores it: Courier in one of its two colours. */
    private function isCode(TextRun $run, string $color): bool
    {
        $style = $run->getStyle();

        return $style !== null && $style->getFontFamily() === 'Courier' && $style->getColor() === $color;
    }

    private function renderBookmark(Bookmark $bookmark): string
    {
        return sprintf('<a id="%s"></a>', htmlspecialchars($bookmark->getId()));
    }

    private function renderParagraph(Paragraph $paragraph, bool $nested): string
    {
        $headingLevel = $paragraph->getStyle()?->getHeadingLevel();

        if ($headingLevel !== null && $headingLevel >= 1 && $headingLevel <= 6) {
            return str_repeat('#', $headingLevel) . ' ' . $this->renderHeadingText($paragraph->getRuns());
        }

        $runs = $paragraph->getRuns();
        $code = array_filter($runs, fn (TextRun $run): bool => $this->isCode($run, MarkdownParser::CODE_BLOCK_COLOR));

        if ($code !== [] && count($code) === count($runs)) {
            return $this->fence($paragraph->getPlainText());
        }

        // The paragraphs of a list item follow each other without a blank line.
        return $this->escapeBlockStart($this->renderRuns($runs, isPart: $nested), $nested);
    }

    /** A blank line would end the paragraph, and the emphasis or the link with it. */
    private function withoutBlankLines(string $text): string
    {
        return preg_replace('/\n\s*\n/', "\n", $text) ?? $text;
    }

    /**
     * @param TextRun[] $runs
     * @param bool      $isPart whether other text may be written in the same paragraph
     */
    private function renderRuns(array $runs, bool $stripBold = false, bool $isPart = false): string
    {
        $pieces = $this->linkPieces($this->pieces($runs, $stripBold));

        return $this->renderPieces($this->linkAmbiguousUrls($this->spans($pieces), $isPart));
    }

    /**
     * @param list<Piece> $pieces
     * @param bool        $isLabel whether the text stands between the brackets of a link
     */
    private function renderPieces(array $pieces, bool $isLabel = false): string
    {
        $md = '';
        $spans = $this->spans($this->hugText($this->spans($pieces)));
        $closedBy = '';

        foreach ($spans as $s => $span) {
            $look = $span[0]['look'];
            $content = '';

            foreach ($span as $p => $piece) {
                $this->append($content, $this->renderPiece(
                    $piece,
                    ! $isLabel && $look === '' && $s === 0 && $p === 0,
                    ! $isLabel && $look === '' && ! isset($spans[$s + 1]) && ! isset($span[$p + 1]),
                    $isLabel,
                ));
            }

            if ($look !== '' || $isLabel) {
                $content = $this->withoutBlankLines($content);
            }

            $size = (str_contains($look, 'B') ? 2 : 0) + (str_contains($look, 'I') ? 1 : 0);
            $strike = str_contains($look, 'S') ? '~~' : '';
            // The other delimiter keeps two styles that touch apart: "**a**_b_ c".
            // An underscore cannot close before a letter, though: "**a***b*c".
            $beforeWord = isset($spans[$s + 1]) && $this->isWord($spans[$s + 1][0], true);
            $character = $closedBy === '*' && ! $beforeWord ? '_' : '*';
            $delimiter = str_repeat($character, $size);

            $this->append($md, $delimiter . $strike . $content . $strike . $delimiter);

            $note = $span[count($span) - 1]['note'];
            $closedBy = $size > 0 && $note === null ? $character : '';

            if ($note !== null) {
                $this->append($md, $this->registerFootnoteMarker($note));
            }
        }

        return $md;
    }

    /**
     * The runs reduced to what Markdown can express.
     *
     * @param  TextRun[] $runs
     * @return list<Piece>
     */
    private function pieces(array $runs, bool $stripBold): array
    {
        $pieces = [];

        foreach ($runs as $run) {
            // "\r\n" and "\r" end a line as well as "\n" does.
            $text = str_replace(["\r\n", "\r"], "\n", $run->getText());

            if ($text === '') {
                continue;
            }

            if (! mb_check_encoding($text, 'UTF-8')) {
                $text = Xml::clean($text);
            }

            $style = $run->getStyle();
            $code = $this->isCode($run, MarkdownParser::CODE_SPAN_COLOR) || $this->isCode($run, MarkdownParser::CODE_BLOCK_COLOR);
            $look = ($style?->isBold() === true && ! $stripBold ? 'B' : '')
                . ($style?->isItalic() === true ? 'I' : '')
                . ($style?->isStrikethrough() === true ? 'S' : '');

            $pieces[] = ['text' => $text, 'look' => $look, 'code' => $code, 'link' => $run->getLink(), 'note' => $run->getFootnote()?->getText()];
        }

        return $pieces;
    }

    /**
     * One piece per link, however many runs its text is cut into: each of
     * them would be a link of its own. A footnote marker ends the link.
     *
     * @param  list<Piece> $pieces
     * @return list<Piece>
     */
    private function linkPieces(array $pieces): array
    {
        $result = [];
        $link = [];

        foreach ($pieces as $p => $piece) {
            if ($piece['link'] === null) {
                $result[] = $piece;

                continue;
            }

            $link[] = $piece;

            if ($piece['note'] !== null || ($pieces[$p + 1]['link'] ?? null) != $piece['link']) {
                array_push($result, ...$this->linkPiece($link));
                $link = [];
            }
        }

        return $result;
    }

    /**
     * @param  non-empty-list<Piece> $pieces the text of one link
     * @return list<Piece> the link, and the white space at its ends, which stays out of it
     */
    private function linkPiece(array $pieces): array
    {
        $link = $pieces[0]['link'];
        $first = 0;
        $last = count($pieces) - 1;
        $end = ['text' => '', 'look' => '', 'code' => false, 'link' => null, 'note' => $pieces[$last]['note']];

        foreach ($pieces as $p => $piece) {
            $pieces[$p]['link'] = $pieces[$p]['note'] = null;
        }

        while ($first <= $last && $this->isBlank($pieces[$first])) {
            $first++;
        }

        while ($last > $first && $this->isBlank($pieces[$last])) {
            $last--;
        }

        $before = array_slice($pieces, 0, $first);
        $after = [...array_slice($pieces, $last + 1), $end];
        $pieces = array_slice($pieces, $first, $last - $first + 1);

        $look = $pieces[0]['look'] ?? '';
        [$pieces, $edge] = $this->takeEdge($pieces, true, false);
        $before[] = ['look' => $look] + $edge;
        $look = $pieces[count($pieces) - 1]['look'] ?? '';
        [$pieces, $edge] = $this->takeEdge($pieces, false, false);
        array_unshift($after, ['look' => $look] + $edge);

        if ($pieces === []) {
            return [...$before, ...$after];
        }

        $look = $pieces[0]['look'];
        $isMixed = false;

        foreach ($pieces as $piece) {
            $isMixed = $isMixed || $piece['look'] !== $pieces[0]['look'] || $piece['code'] !== $pieces[0]['code'];
            $look = implode('', array_intersect(str_split($look), str_split($piece['look'])));
        }

        $whole = ['text' => implode('', array_column($pieces, 'text')), 'look' => $look, 'code' => ! $isMixed && $pieces[0]['code'], 'link' => $link, 'note' => null];

        if ($isMixed) {
            // What all of it looks like goes around the link, the rest inside.
            foreach ($pieces as $p => $piece) {
                $pieces[$p]['look'] = str_replace(str_split($look), '', $piece['look']);
            }

            $whole['label'] = $this->renderPieces($pieces, true);
        }

        return [...$before, $whole, ...$after];
    }

    /**
     * Readers that make links of bare addresses would take a backslash for
     * a part of the address, or for its end; the others would pair the "_",
     * "*" and "~" of an unescaped one. An address that cannot stand as it is
     * becomes a link.
     *
     * @param  list<non-empty-list<Piece>> $spans
     * @param  bool                        $isPart whether other text, not known here, may be written in the same paragraph
     * @return list<Piece>
     */
    private function linkAmbiguousUrls(array $spans, bool $isPart): array
    {
        $pieces = [];
        $used = $isPart ? '*_~' : '';   // delimiters written in the paragraph, outside of its addresses
        $open = '';   // delimiters the addresses met so far may have opened

        foreach ($spans as $s => $span) {
            $look = $span[0]['look'];

            if (strpbrk($look, 'BI') !== false) {
                // "_" is for emphasis that touches another one (see renderPieces()).
                $used .= strpbrk($spans[$s - 1][0]['look'] ?? '', 'BI') !== false ? '*_' : '*';
            }

            // escapeInline() leaves the "~" of "~5" alone: a single one strikes text too in GFM.
            $used .= str_contains($look, 'S') || preg_match('/(?<!\S)~/', implode(' ', array_column($span, 'text'))) === 1 ? '~' : '';
        }

        foreach ($spans as $s => $span) {
            foreach ($span as $p => $piece) {
                $text = $piece['text'];
                $next = $piece['note'] === null ? ($span[$p + 1] ?? $spans[$s + 1][0] ?? null) : $piece;
                // Before another piece, a delimiter or a full stop may follow.
                $end = $next === null ? ' ' : ($this->startsApart($next) ? '.' : '');
                // hugText() may then move the punctuation at the end of the text, and of its last address, behind a delimiter.
                $isCut = $piece['look'] !== '' && $next !== null && $this->isWord($next, true);
                $from = 0;

                if (! $piece['code'] && $piece['link'] === null) {
                    preg_match_all('/' . self::BARE_URL . '/iu', $text, $urls, PREG_OFFSET_CAPTURE);

                    foreach ($urls[0] as [$url, $at]) {
                        $rest = mb_substr(substr($text, $at + strlen($url), 4), 0, 1);

                        if ($isCut && preg_match('/\G[\s\p{Z}\p{P}\p{S}]*[\p{P}\p{S}]$/uD', $text, $m, 0, $at + strlen($url)) === 1) {
                            $rest = $end;
                        }

                        if ($this->canStandBare($url, $rest === '' ? $end : $rest, $used, $open)) {
                            continue;
                        }

                        $url = $this->withoutPunctuation($url);
                        $link = TextLink::make((stripos($url, 'www.') === 0 ? 'http://' : '') . $url);
                        $pieces[] = ['text' => substr($text, $from, $at - $from), 'note' => null] + $piece;
                        $pieces[] = ['text' => $url, 'link' => $link, 'note' => null] + $piece;
                        $from = $at + strlen($url);
                    }
                }

                $pieces[] = ['text' => substr($text, $from)] + $piece;
            }
        }

        return $pieces;
    }

    /**
     * Whether an address can be written without a backslash.
     *
     * @param string $rest the character after it, '' when something else is glued to it
     * @param string $used delimiters its own could pair with, whichever comes first
     * @param string $open delimiters its own could close; completed when the answer is yes
     */
    private function canStandBare(string $url, string $rest, string $used, string &$open): bool
    {
        if ($rest === '' || str_contains('`\\]<', $rest) || preg_match('/&#?[A-Za-z0-9]+;/', $url) === 1) {
            return false;
        }

        $opened = $open;
        preg_match_all('/(?<=(.))([*_~])\2*(?=(.))/su', $url . $rest, $delimiters, PREG_SET_ORDER);

        foreach ($delimiters as [, $before, $delimiter, $after]) {
            $afterWord = $this->isWordCharacter($before);
            $beforeWord = $this->isWordCharacter($after);
            $opens = preg_match('/[^\S\n]/u', $after) !== 1 && (! $afterWord || ($beforeWord && $delimiter !== '_'));
            $closes = ! $beforeWord || ($afterWord && $delimiter !== '_');

            if (($closes && str_contains($opened, $delimiter)) || (($opens || $closes) && str_contains($used, $delimiter))) {
                return false;
            }

            $opened .= $opens && ! str_contains($opened, $delimiter) ? $delimiter : '';
        }

        $open = $opened;

        return true;
    }

    /**
     * Whether an address right before a piece ends where that piece starts,
     * whatever emphasis lies in between: GFM goes on to the next space, then
     * leaves out the delimiters and the punctuation at the end.
     *
     * @param Piece $piece
     */
    private function startsApart(array $piece): bool
    {
        return ! $piece['code'] && $piece['link'] === null && $piece['note'] === null && preg_match('/^[?!.,:\'")]*\s/', $piece['text']) === 1;
    }

    /** An address without the punctuation of the sentence around it, as GFM delimits it. */
    private function withoutPunctuation(string $url): string
    {
        $end = strlen($url);
        $unmatched = substr_count($url, ')') - substr_count($url, '(');

        while (str_contains('?!.,:*_~\'"', $url[$end - 1]) || ($url[$end - 1] === ')' && $unmatched-- > 0)) {
            $end--;
        }

        return substr($url, 0, $end);
    }

    /**
     * Pieces cut into spans that share the same emphasis, whatever the
     * number of runs a word processor split them into: "**Para****graph**"
     * would show its asterisks. A footnote marker ends its span.
     *
     * @param  list<Piece> $pieces
     * @return list<non-empty-list<Piece>>
     */
    private function spans(array $pieces): array
    {
        $spans = [];
        $span = [];

        foreach ($pieces as $piece) {
            $last = array_pop($span);

            if ($last !== null && ($last['note'] !== null || ($piece['text'] !== '' && $last['look'] !== $piece['look']))) {
                $spans[] = [...$span, $last];
                $span = [];
                $last = null;
            }

            if ($last === null) {
                $span = $piece['text'] !== '' || $piece['note'] !== null ? [$piece] : [];
            } elseif ($piece['text'] === '') {
                $last['note'] = $piece['note'];
                $span[] = $last;
            } elseif ($last['code'] === $piece['code'] && $last['link'] == $piece['link']) {
                $piece['text'] = $last['text'] . $piece['text'];
                $span[] = $piece;
            } else {
                $span[] = $last;
                $span[] = $piece;
            }
        }

        if ($span !== []) {
            $spans[] = $span;
        }

        return $spans;
    }

    /**
     * Moves out of every span the text its delimiters cannot stand next to:
     * they mean nothing beside a space, nor between punctuation and a
     * letter. Where no delimiter works, the emphasis is given up rather
     * than the text.
     *
     * @param  list<non-empty-list<Piece>> $spans
     * @return list<Piece>
     */
    private function hugText(array $spans): array
    {
        $pieces = [];
        $touchesStar = false;

        foreach ($spans as $s => $span) {
            $look = $span[0]['look'];

            if ($look === '') {
                array_push($pieces, ...$span);
                $touchesStar = false;

                continue;
            }

            $previous = $spans[$s - 1] ?? [];
            $afterWord = $previous !== [] && $this->isWord($previous[count($previous) - 1], false);
            $beforeWord = isset($spans[$s + 1]) && $span[count($span) - 1]['note'] === null && $this->isWord($spans[$s + 1][0], true);

            [$span, $lead] = $this->takeEdge($span, true, $afterWord);
            [$span, $trail] = $this->takeEdge($span, false, $beforeWord);
            $afterWord = $afterWord && $lead['text'] === '';
            $beforeWord = $beforeWord && $trail['text'] === '';

            if ($span !== []) {
                if (($afterWord && ! $this->isWord($span[0], true)) || ($beforeWord && ! $this->isWord($span[count($span) - 1], false))) {
                    $look = '';   // a link or code glued to a letter
                } elseif ($afterWord || $beforeWord) {
                    // "a**~~b~~**c" and "**a.***b*c" do not close either.
                    $look = str_contains($look, 'S') ? 'S' : ($touchesStar && $beforeWord && ! $afterWord && $lead['text'] === '' ? '' : $look);
                }

                $touchesStar = $trail['text'] === '' && $trail['note'] === null && $look !== '' && $look !== 'S';
            } else {
                $touchesStar = false;
            }

            $pieces[] = $lead;

            foreach ($span as $piece) {
                $piece['look'] = $look;
                $pieces[] = $piece;
            }

            $pieces[] = $trail;
        }

        return $pieces;
    }

    /** @param Piece $piece */
    private function renderPiece(array $piece, bool $isFirst, bool $isLast, bool $isLabel): string
    {
        $link = $piece['link'];
        $text = $piece['label'] ?? ($piece['code'] ? $this->codeSpan($piece['text']) : $this->escapeInline($piece['text'], $isFirst, $isLast, $isLabel || $link !== null));

        if ($link === null) {
            return $text;
        }

        return $this->formatMarkdownLink($this->withoutBlankLines($text), $link->getHref(), $link->getTitle());
    }

    /**
     * Whether a piece starts (or ends) with a letter once rendered.
     *
     * @param Piece $piece
     */
    private function isWord(array $piece, bool $start): bool
    {
        return ! $piece['code'] && $piece['link'] === null && ($start || $piece['note'] === null)
            && preg_match($start ? '/^[^\s\p{Z}\p{P}\p{S}]/u' : '/[^\s\p{Z}\p{P}\p{S}]$/uD', $piece['text']) === 1;
    }

    /** @param Piece $piece */
    private function isBlank(array $piece): bool
    {
        return ! $piece['code'] && preg_match('/[^\s\p{Z}]/u', $piece['text']) !== 1;
    }

    private function isWordCharacter(string $character): bool
    {
        return preg_match('/^[^\s\p{Z}\p{P}\p{S}]$/uD', $character) === 1;
    }

    /**
     * Cuts off the start or the end of a span what may have to leave it. A
     * footnote marker follows the last text.
     *
     * @param  list<Piece> $span
     * @return array{list<Piece>, Piece} the rest of the span, and the text taken from it
     */
    private function takeEdge(array $span, bool $start, bool $nextToWord): array
    {
        $edge = ['text' => '', 'look' => '', 'code' => false, 'link' => null, 'note' => null];
        $piece = $start ? array_shift($span) : array_pop($span);

        if ($piece === null) {
            return [[], $edge];
        }

        if (! $piece['code'] && $piece['link'] === null) {
            $edge['text'] = $this->edge($piece['text'], $start, $nextToWord);
            $piece['text'] = substr($piece['text'], $start ? strlen($edge['text']) : 0, strlen($piece['text']) - strlen($edge['text']));
        }

        if (! $start || $piece['text'] === '') {
            $edge['note'] = $piece['note'];
            $piece['note'] = null;
        }

        if ($piece['text'] !== '') {
            $span = $start ? [$piece, ...$span] : [...$span, $piece];
        }

        return [$span, $edge];
    }

    /**
     * The white space a text starts or ends with or, on demand and failing
     * that, its punctuation.
     */
    private function edge(string $text, bool $start, bool $punctuation): string
    {
        foreach ($punctuation ? ['\s\p{Z}', '\s\p{Z}\p{P}\p{S}'] : ['\s\p{Z}'] as $class) {
            if (preg_match($start ? "/^[{$class}]+/u" : "/(?<![{$class}])[{$class}]+\$/uD", $text, $m) === 1) {
                return $m[0];
            }
        }

        return '';
    }

    /**
     * Appends inline content, making sure the two sides do not mean
     * something together: "![…]" is an image, "](" a link.
     */
    private function append(string &$md, string $content): void
    {
        if (str_ends_with($md, '!') && str_starts_with($content, '[')) {
            $md = substr($md, 0, -1) . '\\!';
        } elseif (str_ends_with($md, ']') && str_starts_with($content, '(')) {
            $content = '\\' . $content;
        }

        $md .= $content;
    }

    /**
     * Escapes the characters a CommonMark reader would take for markup
     * where they stand, and only those: "2 * 3", "snake_case" and "C:\dir"
     * stay readable. The addresses are those linkAmbiguousUrls() left bare.
     *
     * @param bool $isFirst whether the text starts its paragraph (otherwise anything may precede it)
     * @param bool $isLast  whether the text ends its paragraph
     * @param bool $isLabel whether the text stands between the brackets of a link or an image
     */
    private function escapeInline(string $text, bool $isFirst = false, bool $isLast = false, bool $isLabel = false): string
    {
        if ($text === '') {
            return '';
        }

        // The line break stands for the start or the end of the paragraph
        // in the assertions below; the edge of the string for "unknown".
        $text = ($isFirst ? "\n" : '') . $text . ($isLast ? "\n" : '');
        $word = '\p{L}\p{N}';
        $pattern = '/' . ($isLabel ? '' : '(?<url>' . self::BARE_URL . ')|') . '`'
            . '|\\\\(?=[!-\/:-@\[-`{-~\n]|$)'
            . '|(?<![\s*])\*+|(?<!\*)\*+(?![\s*])'
            . "|(?<![\\s{$word}_])_+|(?<!_)_+(?![\\s{$word}_])|(?<=[{$word}])_+(?=\\s)|(?<=\\s)_+(?=[{$word}])"
            . '|(?<!\s)~|~(?=~|$)'
            . '|<(?=[A-Za-z\/!?]|$)'
            . '|&(?=#?[A-Za-z0-9]+;)'
            . ($isLabel ? '|[\[\]]' : '|\](?=\()')
            . '/iuD';
        $text = preg_replace_callback(
            $pattern,
            static fn (array $m): string => ($m['url'] ?? '') !== '' ? $m[0] : '\\' . implode('\\', str_split($m[0])),
            $text,
        ) ?? $text;

        return substr($text, $isFirst ? 1 : 0, $isLast ? -1 : null);
    }

    /**
     * Keeps a paragraph a paragraph, whatever its lines start with.
     *
     * Two things MarkdownParser stores as the text of a paragraph are left
     * alone, or a Markdown file would lose them on its way back: "1. " at
     * the start of an item, and "[1]: url", the definition of a link, in a
     * document that is Markdown.
     *
     * @param bool $nested whether the content belongs to a list item or a quotation, which MarkdownParser never makes
     */
    private function escapeBlockStart(string $content, bool $nested): string
    {
        // Four spaces at the start of a paragraph make it an indented code
        // block, and a list item that starts with a blank line is empty.
        $content = preg_replace(['/\A\s+/', '/(\n[ \t]*\n)[ \t]+/'], ['', '$1'], $content) ?? $content;

        $pattern = '/^([ \t]*+)(?='
            . '#{1,6}(?:\s|$)|>|\|'                       // heading, quotation, table row
            . '|[-+*](?:\s|$)'                            // bullet
            . '|([*_])(?:[ \t]*+\2){2,}+[ \t]*$'           // thematic break
            . '|(?=[|: \t]*-)[-|:][-|: \t]*$'             // the same, heading underline, table delimiter row
            . ')|(?<=\n)([ \t]*+)(?==+[ \t]*$)/m';        // heading underline

        $numbering = $nested ? '.)' : ')';
        $content = preg_replace([$pattern, "/^([ \t]*\\d{1,9})(?=[{$numbering}](?:\\s|\$))/m"], ['$1$3\\\\', '$1\\\\'], $content) ?? $content;

        if (! $nested && $this->isMarkdownDocument) {
            return $content;
        }

        // Readers do not show a link definition, and make a link of every "[1]".
        $definition = '\[(?:[^\[\]\\\\]|\\\\.){1,999}+\]:[ \t]*\n?[ \t]*(?:<[^\n]*>|\S+)(?:[ \t]*$|\s+["\'(])';

        return preg_replace("/(\A|\n[ \t]*\n)(?={$definition})/m", '$1\\\\', $content) ?? $content;
    }

    /**
     * @phpstan-impure
     */
    private function registerFootnoteMarker(string $text): string
    {
        $this->sectionFootnotes[] = $text;

        return '[^' . count($this->sectionFootnotes) . ']';
    }

    private function renderFootnotesBlock(): string
    {
        $footnotes = $this->sectionFootnotes;
        if ($footnotes === []) {
            return '';
        }

        $md = '';

        foreach ($footnotes as $i => $text) {
            $md .= sprintf("[^%d]: %s\n", $i + 1, $this->renderRuns([new TextRun($this->singleLine($text))]));
        }

        return $md . "\n";
    }

    private function renderTableOfContents(\Paperdoc\Document\TableOfContents $toc): string
    {
        $entries = $this->tocResolver?->entries($toc->getMaxLevel()) ?? [];

        if ($entries === []) {
            return '';
        }

        $md = $toc->getTitle() !== '' ? '## ' . $this->renderHeadingText([new TextRun($toc->getTitle())]) . "\n\n" : '';

        foreach ($entries as $entry) {
            $anchor = $entry['generated'] ? $this->githubSlug($entry['text']) : $entry['anchor'];
            $md .= str_repeat('  ', $entry['level'] - 1)
                . '- ' . $this->formatMarkdownLink($this->escapeInline($this->singleLine($entry['text']), isLabel: true), '#' . $anchor) . "\n";
        }

        return $md . "\n";
    }

    private function githubSlug(string $text): string
    {
        $slug = mb_strtolower(trim($text));
        $slug = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $slug) ?? '';

        return preg_replace('/\s+/', '-', $slug) ?? '';
    }

    /**
     * Build a safe `[label](url "title")` inline link.
     *
     * @param string $label Markdown, already escaped
     */
    private function formatMarkdownLink(string $label, string $href, string $title = ''): string
    {
        $href = $this->linkDestination($href);

        if ($title !== '') {
            $title = preg_replace('/["\\\\]|&(?=#?[A-Za-z0-9]+;)/', '\\\\$0', $this->singleLine($title)) ?? '';

            return sprintf('[%s](%s "%s")', $label, $href, $title);
        }

        return sprintf('[%s](%s)', $label, $href);
    }

    /**
     * The destination of a link or an image. With white space or
     * parentheses in it, it is wrapped in angle brackets.
     */
    private function linkDestination(string $url): string
    {
        $url = preg_replace('/\\\\(?=[!-\/:-@\[-`{-~]|$)|&(?=#?[A-Za-z0-9]+;)/D', '\\\\$0', $url) ?? $url;

        if ($url === '' || preg_match('/[\s()<>]/', $url) === 1) {
            return '<' . strtr($url, ['<' => '%3C', '>' => '%3E', "\n" => '%0A', "\r" => '%0D']) . '>';
        }

        return $url;
    }

    private function renderTable(Table $table): string
    {
        $rows = $table->getRows();

        if ($rows === []) {
            return '';
        }

        $colCount = $table->getColumnCount();
        $md = '';
        $headerRendered = false;

        foreach ($rows as $row) {
            $cells = $row->getCells();
            $line = '|';

            for ($c = 0; $c < $colCount; $c++) {
                $cellText = isset($cells[$c]) ? $this->cellToText($cells[$c]) : '';
                $line .= ' ' . $cellText . ' |';
            }

            $md .= $line . "\n";

            if (! $headerRendered) {
                $md .= '|' . str_repeat(' --- |', $colCount) . "\n";
                $headerRendered = true;
            }
        }

        return $md;
    }

    private function cellToText(TableCell $cell): string
    {
        $parts = [];

        foreach ($cell->getElements() as $el) {
            $piece = $this->cellElementToInline($el, count($cell->getElements()) > 1);
            if ($piece !== '') {
                $parts[] = $piece;
            }
        }

        // Pipe tables are single-line: a line break is written "<br>". A
        // delimiter or a backslash alone beside it keeps a space, or "*<br>"
        // would open an emphasis, "<br>*" close one, and "\<br>" be text.
        $text = preg_replace(
            ['/((?<!\S)[*_~]+|\\\\(?=[^\S\n]))[^\S\n]*\n/', '/[^\S\n]*\n[^\S\n]*/', '/<br>(?=[*_~]+(?!\S))/'],
            ['$1 <br>', '<br>', '<br> '],
            trim(implode(' ', $parts)),
        ) ?? '';

        // Escape pipes so the cell never breaks the column separator.
        return str_replace('|', '\\|', $text);
    }

    /**
     * Render any block element so it remains valid inside a single
     * Markdown table cell. Multi-line blocks (lists, blockquotes,
     * code blocks) are flattened to a one-line representation.
     *
     * @param bool $isPart whether the cell holds something else
     */
    private function cellElementToInline(DocumentElementInterface $element, bool $isPart): string
    {
        if ($element instanceof Paragraph) {
            return $this->renderRuns($element->getRuns(), isPart: $isPart);
        }

        if ($element instanceof Heading) {
            return $this->renderRuns($element->getRuns(), isPart: $isPart);
        }

        if ($element instanceof Image) {
            return rtrim($this->renderImage($element));
        }

        if ($element instanceof CodeBlock) {
            $code = preg_replace('/\s+/', ' ', trim($element->getCode())) ?? '';
            return $code === '' ? '' : $this->codeSpan($code);
        }

        if ($element instanceof ListBlock) {
            $items = [];
            foreach ($element->getItems() as $item) {
                $items[] = $this->renderRuns($item->getRuns(), isPart: true);
            }
            return implode(', ', array_filter($items, fn (string $s) => $s !== ''));
        }

        if ($element instanceof Blockquote) {
            $parts = [];
            foreach ($element->getElements() as $child) {
                $parts[] = $this->cellElementToInline($child, true);
            }
            return implode(' ', array_filter($parts, fn (string $s) => $s !== ''));
        }

        // Bookmarks and other invisible / structural elements have no
        // meaningful inline representation in a pipe table cell.
        return '';
    }

    private function renderImage(Image $image): string
    {
        $alt = $this->escapeInline($this->singleLine($image->getAlt()), isLabel: true);
        $src = $image->hasData()
            ? ($image->getDataUri() ?? $image->getSrc())
            : $image->getSrc();

        return sprintf('![%s](%s)', $alt, $this->linkDestination($src));
    }
}
