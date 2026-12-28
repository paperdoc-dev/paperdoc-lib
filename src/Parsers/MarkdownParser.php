<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{ParagraphStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Support\{Cast, Xml};

/**
 * Parser Markdown natif — aucune dépendance tierce.
 *
 * Supporte :
 *  - Headings (# à ######, et underline === / ---)
 *  - Paragraphes avec inline : **bold**, *italic*, ~~strikethrough~~, `code`,
 *    échappements (\*) et entités (&copy;)
 *  - Images : ![alt](src)
 *  - Tableaux GFM : | col | col |
 *  - Listes à puces (-, *, +) et numérotées (1.)
 *  - Blockquotes (>)
 *  - Liens : [text](url "title"), [text](<url>), <https://url>
 *  - Règles horizontales (---, ***, ___)
 *  - HTML : commentaires (ignorés), ancre seule sur sa ligne
 *    (<a id="x"></a>) et <br> dans une cellule de tableau ; toute autre
 *    balise reste du texte
 *  - Front-matter YAML (title, author)
 *
 * @phpstan-type InlineDelimiter array{node: int, char: string, size: int, opens: bool, closes: bool}
 */
class MarkdownParser extends AbstractParser implements ParserInterface
{
    // A marker needs content after it (\S): the dispatcher and the block
    // that handles the line must agree on what they recognise.
    private const ATX_HEADING = '/^(#{1,6})\s+(\S.*)$/';
    private const THEMATIC_BREAK = '/^([-*_])\1{2,}$/';
    private const LIST_ITEM = '/^(?:(\d+)\.|[-*+])\s+(\S.*)$/';

    /** What MarkdownRenderer writes for a Bookmark, and the older way to write it. */
    private const ANCHOR = '/^<a\s+(?:id|name)\s*=\s*(?|"([^"<>]+)"|\'([^\'<>]+)\')\s*>\s*<\/a>$/i';

    /** Backslash escape or character reference. */
    private const ESCAPE = '(?:\\\\[!-\/:-@\[-`{-~]|&(?:#\d{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});)';

    /**
     * Code is a run in Courier; its colour tells MarkdownRenderer a code
     * block from a code span.
     *
     * @internal
     */
    public const CODE_BLOCK_COLOR = '#1F2937';

    /** @internal */
    public const CODE_SPAN_COLOR = '#BE185D';

    public function supports(string $extension): bool
    {
        return in_array(strtolower($extension), ['md', 'markdown', 'mkd', 'mdown'], true);
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $raw = $this->toUtf8(Cast::asString(file_get_contents($filename)));
        $document = new Document('md');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        $content = $this->extractFrontMatter($raw, $document);

        $lines = preg_split('/\r?\n/', $content);
        $section = new Section('main');

        $this->parseLines(is_array($lines) ? $lines : [], $section);

        $document->addSection($section);

        return $document;
    }

    /**
     * The content without its byte order mark, always valid UTF-8 (the
     * inline patterns rely on it).
     *
     * A file that is not UTF-8 is read as Windows-1252, like the other
     * parsers do, unless most of its non-ASCII characters are sound UTF-8:
     * that is a UTF-8 file with a damaged byte, whose accents must survive.
     */
    private function toUtf8(string $raw): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (str_starts_with($raw, "\xFF\xFE")) {
            $raw = Cast::asString(mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE'));
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = Cast::asString(mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE'));
        }

        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        $repaired = Xml::clean($raw);
        $damaged = substr_count($repaired, "\u{FFFD}");
        $nonAscii = Cast::asInt(preg_match_all('/[^\x00-\x7F]/u', $repaired));

        if ($nonAscii - $damaged > $damaged) {
            return $repaired;
        }

        return Cast::asString(mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'));
    }

    /* =============================================================
     | Front-matter YAML
     |============================================================= */

    private function extractFrontMatter(string $content, Document $document): string
    {
        if (! str_starts_with(ltrim($content), '---')) {
            return $content;
        }

        $content = ltrim($content);

        if (! preg_match('/\A---\s*\n(.*?)\n---\s*\n/s', $content, $m)) {
            return $content;
        }

        $yaml = $m[1];

        foreach (explode("\n", $yaml) as $line) {
            $line = trim($line);

            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);
            $key = trim($key);
            $value = trim($value, " \t\"'");

            match (strtolower($key)) {
                'title', 'titre' => $document->setTitle($value),
                'author', 'auteur' => $document->setMetadata('author', $value),
                'date' => $document->setMetadata('date', $value),
                'description' => $document->setMetadata('description', $value),
                // Written by DocumentManager, which trusts it: thumbnails are
                // made from the file it names.
                'source_file' => null,
                default => $document->setMetadata($key, $value),
            };
        }

        return substr($content, strlen($m[0]));
    }

    /* =============================================================
     | Line-by-line Parsing
     |============================================================= */

    /**
     * @param string[] $lines
     */
    private function parseLines(array $lines, Section $section): void
    {
        $count = count($lines);
        $i = 0;
        $hasOpenComment = false;   // once a comment runs to the end of the file, the next ones do too

        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($trimmed === '') {
                $i++;

                continue;
            }

            if (preg_match(self::ATX_HEADING, $trimmed, $m)) {
                // "## Title ##": the closing hashes are not part of the text.
                $text = Cast::asString(preg_replace('/(?<!\s)\s+#+$/', '', $m[2]), $m[2]);
                $this->addHeading($text, strlen($m[1]), $section);
                $i++;

                continue;
            }

            // Before the setext test below: a code sample may well start
            // with "---" or "===".
            if ($this->openingFence($trimmed) !== null) {
                $i = $this->parseCodeBlock($lines, $i, $count, $section);

                continue;
            }

            if (! $hasOpenComment && str_starts_with($trimmed, '<!--')) {
                $end = $this->findCommentEnd($lines, $i, $count);

                if ($end !== null) {
                    // What follows the comment on its last line is still to be read.
                    $i = $end[0];
                    $lines[$i] = $end[1];

                    continue;
                }

                $hasOpenComment = true;
            }

            $anchor = $this->anchorId($trimmed);

            if ($anchor !== null) {
                $section->addBookmark($anchor);
                $i++;

                continue;
            }

            if ($i + 1 < $count && ! $this->startsBlock($trimmed)) {
                $nextLine = trim($lines[$i + 1]);

                if (preg_match('/^={3,}\s*$/', $nextLine)) {
                    $this->addHeading($trimmed, 1, $section);
                    $i += 2;

                    continue;
                }

                if (preg_match('/^-{3,}\s*$/', $nextLine)) {
                    $this->addHeading($trimmed, 2, $section);
                    $i += 2;

                    continue;
                }
            }

            if (preg_match(self::THEMATIC_BREAK, $trimmed)) {
                $section->addElement(new \Paperdoc\Document\PageBreak());
                $i++;

                continue;
            }

            if ($this->isTableRow($trimmed)) {
                $i = $this->parseTable($lines, $i, $count, $section);

                continue;
            }

            if (preg_match(self::LIST_ITEM, $trimmed)) {
                $i = $this->parseList($lines, $i, $count, $section);

                continue;
            }

            if (str_starts_with($trimmed, '>')) {
                $i = $this->parseBlockquote($lines, $i, $count, $section);

                continue;
            }

            $i = $this->parseParagraph($lines, $i, $count, $section);
        }
    }

    /**
     * The images of a heading follow it; a heading that is nothing but an
     * image is named after it.
     */
    private function addHeading(string $text, int $level, Section $section): void
    {
        [$title, $images] = $this->parsePlainText($text);

        if ($title === '' && $images !== []) {
            $title = trim($images[0]->getAlt());
        }

        if ($title !== '') {
            $section->addHeading($title, $level);
        }

        foreach ($images as $image) {
            $section->addElement($image);
        }
    }

    /**
     * Whether a (trimmed, non-empty) line opens a block of its own, and
     * therefore ends the paragraph above it.
     */
    private function startsBlock(string $trimmed): bool
    {
        return preg_match(self::ATX_HEADING, $trimmed) === 1
            || preg_match(self::LIST_ITEM, $trimmed) === 1
            || preg_match(self::THEMATIC_BREAK, $trimmed) === 1
            || str_starts_with($trimmed, '>')
            || $this->openingFence($trimmed) !== null
            || str_starts_with($trimmed, '<!--')
            || $this->anchorId($trimmed) !== null
            || $this->isTableRow($trimmed);
    }

    /**
     * Skips the comment a line starts with, and those right behind it.
     *
     * @param  string[] $lines
     * @return array{int, string}|null the line they end on and what it holds after them, null when one is not closed
     */
    private function findCommentEnd(array $lines, int $start, int $count): ?array
    {
        // Two characters further: "<!-->" is a comment too.
        $from = strspn($lines[$start], " \t") + 2;

        for ($i = $start; $i < $count; $i++) {
            while (($end = strpos($lines[$i], '-->', $from)) !== false) {
                $end += 3;
                $next = $end + strspn($lines[$i], " \t", $end);

                if (substr_compare($lines[$i], '<!--', $next, 4) !== 0) {
                    return [$i, substr($lines[$i], $end)];
                }

                $from = $next + 2;
            }

            $from = 0;
        }

        return null;
    }

    private function anchorId(string $trimmed): ?string
    {
        if (preg_match(self::ANCHOR, $trimmed, $m) !== 1) {
            return null;
        }

        $id = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($id) !== '' ? $id : null;
    }

    /**
     * The marker opening a fenced code block ("```", "~~~~"…), null when
     * the line is not one: with backticks after it, "```a```" is a code
     * span.
     */
    private function openingFence(string $trimmed): ?string
    {
        return preg_match('/^(?:`{3,}(?=[^`]*$)|~{3,})/', $trimmed, $m) === 1 ? $m[0] : null;
    }

    /**
     * A line made of pipes only has no cell: it is text, not a table.
     */
    private function isTableRow(string $trimmed): bool
    {
        return str_starts_with($trimmed, '|') && $this->parseTableRow($trimmed) !== [];
    }

    /* =============================================================
     | Paragraph (multi-line)
     |============================================================= */

    /**
     * The first line always belongs to the paragraph: parseLines() comes
     * here when no other block wants it, and a line nobody consumes would
     * be parsed again for ever.
     *
     * @param string[] $lines
     */
    private function parseParagraph(array $lines, int $start, int $count, Section $section): int
    {
        $buffer = '';
        $i = $start;

        while ($i < $count) {
            $trimmed = trim($lines[$i]);

            if ($trimmed === '') {
                break;
            }

            if ($i > $start && $this->startsBlock($trimmed)) {
                break;
            }

            $buffer .= ($buffer !== '' ? ' ' : '') . $trimmed;
            $i++;
        }

        if ($buffer !== '') {
            $this->addInlineContent($buffer, new Paragraph(), $section);
        }

        return $i;
    }

    /* =============================================================
     | Table (GFM)
     |============================================================= */

    /**
     * @param string[] $lines
     */
    private function parseTable(array $lines, int $start, int $count, Section $section): int
    {
        $table = new Table();
        $i = $start;
        $isFirstRow = true;
        $alignment = [];
        // Only the line under the header can be the delimiter row: further
        // down, dashes are what the cells hold. (A table may also lack its
        // header, which GFM does not allow.)
        $delimiterRow = isset($lines[$start + 1]) && $this->isDelimiterRow($lines[$start + 1]) ? $start + 1 : null;

        if ($delimiterRow === null && $this->isDelimiterRow($lines[$start])) {
            $delimiterRow = $start;
        }

        while ($i < $count) {
            $trimmed = trim($lines[$i]);

            if ($trimmed === '' || ($i > $start && (! str_contains($trimmed, '|') || str_starts_with($trimmed, '<!--')))) {
                break;
            }

            if ($i === $delimiterRow) {
                $alignment = $this->parseTableAlignment($trimmed);
                $i++;

                continue;
            }

            $cells = $this->parseTableRow($trimmed);

            if ($cells === []) {
                $i++;

                continue;
            }

            $row = new TableRow();

            if ($isFirstRow) {
                $row->setHeader();
            }

            foreach ($cells as $cellText) {
                $cell = new TableCell();
                $this->addInlineContent(trim($cellText), new Paragraph(), $cell);

                if ($cell->getElements() === []) {
                    $cell->addElement((new Paragraph())->addRun(new TextRun('')));
                }

                $row->addCell($cell);
            }

            $table->addRow($row);
            $isFirstRow = false;
            $i++;
        }

        if (count($table->getRows()) > 0) {
            $section->addElement($table);
        }

        return $i;
    }

    private function isDelimiterRow(string $line): bool
    {
        return preg_match('/^\|?\s*[-:][-|\s:]*$/', trim($line)) === 1;
    }

    /**
     * @return string[]
     */
    private function parseTableRow(string $line): array
    {
        $line = trim($line);

        if (str_starts_with($line, '|')) {
            $line = substr($line, 1);
        }

        // Un « \| » final est un pipe échappé appartenant à la cellule,
        // pas le délimiteur de fin de ligne.
        if (str_ends_with($line, '|') && ! str_ends_with($line, '\\|')) {
            $line = substr($line, 0, -1);
        }

        if ($line === '') {
            return [];
        }

        // MarkdownRenderer échappe les pipes contenus dans les cellules ;
        // découper sur tous les « | » scinderait la cellule en deux et
        // décalerait toute la ligne par rapport à l'en-tête.
        $cells = preg_split('/(?<!\\\\)\|/', $line) ?: [];

        return array_map(
            static fn (string $cell): string => str_replace('\\|', '|', $cell),
            $cells,
        );
    }

    /**
     * @return Alignment[]
     */
    private function parseTableAlignment(string $line): array
    {
        $cols = $this->parseTableRow($line);
        $alignments = [];

        foreach ($cols as $col) {
            $col = trim($col);

            if (str_starts_with($col, ':') && str_ends_with($col, ':')) {
                $alignments[] = Alignment::CENTER;
            } elseif (str_ends_with($col, ':')) {
                $alignments[] = Alignment::RIGHT;
            } else {
                $alignments[] = Alignment::LEFT;
            }
        }

        return $alignments;
    }

    /* =============================================================
     | List (bulleted & numbered)
     |============================================================= */

    /**
     * @param string[] $lines
     */
    private function parseList(array $lines, int $start, int $count, Section $section): int
    {
        $i = $start;

        while ($i < $count) {
            $trimmed = trim($lines[$i]);

            if ($trimmed === '') {
                break;
            }

            if (! preg_match(self::LIST_ITEM, $trimmed, $m)) {
                break;
            }

            $text = ($m[1] !== '' ? $m[1] . '. ' : '• ') . $m[2];
            $p = new Paragraph(ParagraphStyle::make()->setSpaceBefore(2)->setSpaceAfter(2));
            $this->addInlineContent($text, $p, $section);
            $i++;
        }

        return $i;
    }

    /* =============================================================
     | Blockquote
     |============================================================= */

    /**
     * @param string[] $lines
     */
    private function parseBlockquote(array $lines, int $start, int $count, Section $section): int
    {
        $buffer = '';
        $i = $start;

        while ($i < $count) {
            $trimmed = trim($lines[$i]);

            if (! str_starts_with($trimmed, '>') && $trimmed !== '') {
                break;
            }

            if ($trimmed === '') {
                break;
            }

            $text = preg_replace('/^>\s?/', '', $trimmed);
            $buffer .= ($buffer !== '' ? ' ' : '') . $text;
            $i++;
        }

        if ($buffer !== '') {
            [$quote, $images] = $this->parsePlainText($buffer);

            if ($quote !== '') {
                $p = new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::LEFT)->setSpaceBefore(6)->setSpaceAfter(6));
                $style = TextStyle::make()->setItalic()->setColor('#6B7280');
                $p->addRun(new TextRun('« ' . $quote . ' »', $style));
                $section->addElement($p);
            }

            foreach ($images as $image) {
                $section->addElement($image);
            }
        }

        return $i;
    }

    /* =============================================================
     | Code Block (fenced)
     |============================================================= */

    /**
     * @param string[] $lines
     */
    private function parseCodeBlock(array $lines, int $start, int $count, Section $section): int
    {
        $fence = $this->openingFence(trim($lines[$start])) ?? '```';
        $i = $start + 1;
        $buffer = '';

        while ($i < $count) {
            // Closed by the same character, at least as many times, alone
            // on its line: "````" can hold "```" lines.
            $trimmed = trim($lines[$i]);

            if (str_starts_with($trimmed, $fence) && trim($trimmed, $fence[0]) === '') {
                $i++;

                break;
            }

            $buffer .= ($buffer !== '' ? "\n" : '') . $lines[$i];
            $i++;
        }

        if ($buffer !== '') {
            $p = new Paragraph(ParagraphStyle::make()->setSpaceBefore(6)->setSpaceAfter(6));
            $style = TextStyle::make()->setFontFamily('Courier')->setFontSize(10)->setColor(self::CODE_BLOCK_COLOR);
            $p->addRun(new TextRun($buffer, $style));
            $section->addElement($p);
        }

        return $i;
    }

    /* =============================================================
     | Inline Content Parsing
     |============================================================= */

    /**
     * Adds a text to a section or a cell. Its runs go to the paragraph; a
     * Paragraph holds no image, so images become elements of their own:
     * before the paragraph as long as no text was met, after it otherwise
     * (a sentence is not cut in two around an icon).
     */
    private function addInlineContent(string $text, Paragraph $paragraph, Section|TableCell $target): void
    {
        $plain = '';
        $images = [];

        foreach ($this->parseInline($text, $target instanceof TableCell) as $item) {
            if ($item instanceof TextRun) {
                $plain .= $item->getText();
                $paragraph->addRun($item);
            } elseif (trim($plain) === '') {
                $target->addElement($item);
            } else {
                $images[] = $item;
            }
        }

        if (trim($plain) !== '') {
            $target->addElement($paragraph);
        }

        foreach ($images as $image) {
            $target->addElement($image);
        }
    }

    /**
     * Headings and quotations are stored as plain text.
     *
     * @return array{string, list<Image>} the text without its formatting, and the images it held
     */
    private function parsePlainText(string $text): array
    {
        $plain = '';
        $images = [];

        foreach ($this->parseInline($text) as $item) {
            if ($item instanceof TextRun) {
                $plain .= $item->getText();
            } else {
                $images[] = $item;
            }
        }

        return [trim($plain), $images];
    }

    /**
     * Inline structure of a text, following CommonMark ("Appendix: a
     * parsing strategy"): the text is cut into nodes in one pass, brackets
     * and emphasis delimiters being put aside with what they may open or
     * close, then paired. No text can make it go back over what was read.
     *
     * "<br>" is the only way to break a line in a cell, and MarkdownRenderer
     * writes it there. Anywhere else a line break is written as a mere new
     * line, which means a space: "<br>" stays, so that the break is not lost.
     *
     * @return list<TextRun|Image>
     */
    private function parseInline(string $text, bool $isCell = false): array
    {
        $nodes = [];
        $delimiters = [];
        $brackets = [];
        $linksEndAt = 0;       // brackets below this depth hold a link already
        $unclosedTicks = [];   // lengths of backtick runs known to have no counterpart
        $commentsEndAt = strrpos($text, '-->');
        $plain = '';
        $length = strlen($text);

        for ($i = 0; $i < $length; $i += $size) {
            $size = strcspn($text, '\\&`*_~[]!<', $i);

            if ($size > 0) {
                $plain .= substr($text, $i, $size);

                continue;
            }

            if (preg_match('/\G' . self::ESCAPE . '/', $text, $m, 0, $i) === 1) {
                $plain .= $this->unescape($m[0]);
                $size = strlen($m[0]);

                continue;
            }

            if ($commentsEndAt !== false && $i + 2 <= $commentsEndAt && substr_compare($text, '<!--', $i, 4) === 0) {
                $size = (int) strpos($text, '-->', $i + 2) + 3 - $i;

                // Of the spaces around the comment, one is enough.
                if ($plain === '' ? $nodes === [] : str_ends_with($plain, ' ')) {
                    $size += strspn($text, ' ', $i + $size);
                }

                $plain = $i + $size < $length ? $plain : rtrim($plain, ' ');

                continue;
            }

            if ($isCell && $text[$i] === '<' && preg_match('/\G(?:<br\s*\/?>\s*)++/i', $text, $m, 0, $i) === 1) {
                $size = strlen($m[0]);
                $plain = rtrim($plain, ' ');

                // At either end of the text, there is no line to break.
                if (($plain !== '' || $nodes !== []) && $i + $size < $length) {
                    $plain .= str_repeat("\n", substr_count($m[0], '>'));
                }

                continue;
            }

            if ($plain !== '') {
                $nodes[] = new TextRun($plain);
                $plain = '';
            }

            $char = $text[$i];
            $size = 1;

            if ($char === '`') {
                $ticks = strspn($text, '`', $i);
                $size = $ticks;
                $end = isset($unclosedTicks[$ticks]) ? null : $this->findBackticks($text, $ticks, $i + $ticks);

                if ($end !== null) {
                    $code = substr($text, $i + $ticks, $end - $i - $ticks);
                    // The padding that lets code start or end with a
                    // backtick ("`` `a` ``") is not part of it.
                    $code = preg_replace('/^ (.*[^ ].*) $/sD', '$1', $code) ?? $code;
                    $nodes[] = new TextRun($code, TextStyle::make()->setFontFamily('Courier')->setColor(self::CODE_SPAN_COLOR));
                    $size = $end + $ticks - $i;

                    continue;
                }

                $unclosedTicks[$ticks] = true;
            } elseif ($char === '<' && preg_match('/\G<([a-z][a-z0-9+.-]{1,31}:[^\s<>]*|([^\s<>@\\\\]+@[a-z0-9.-]+))>/i', $text, $m, 0, $i) === 1) {
                $run = new TextRun($m[1]);
                $this->linkRun($run, TextLink::make((isset($m[2]) ? 'mailto:' : '') . $m[1]));
                $nodes[] = $run;
                $size = strlen($m[0]);

                continue;
            } elseif ($char === '[' || ($char === '!' && ($text[$i + 1] ?? '') === '[')) {
                $brackets[] = ['node' => count($nodes), 'delimiters' => count($delimiters), 'image' => $char === '!'];
                $size = $char === '!' ? 2 : 1;
                $nodes[] = new TextRun(substr($text, $i, $size));

                continue;
            } elseif ($char === ']' && ($bracket = array_pop($brackets)) !== null) {
                $depth = count($brackets);
                $target = $bracket['image'] || $depth >= $linksEndAt ? $this->parseLinkTarget($text, $i + 1) : null;
                $linksEndAt = min($linksEndAt, $depth);

                if ($target !== null && ($target['href'] !== '' || ! $bracket['image'])) {
                    $inner = [];

                    while (count($delimiters) > $bracket['delimiters']) {
                        $inner[] = array_pop($delimiters);
                    }

                    $this->pairDelimiters($nodes, array_reverse($inner));
                    $size = $target['end'] - $i;
                    $label = [];

                    while (count($nodes) > $bracket['node'] + 1) {
                        $label[] = array_pop($nodes);
                    }

                    array_pop($nodes);

                    if ($bracket['image']) {
                        $alt = array_map(static fn (TextRun|Image $node): string => $node instanceof Image ? $node->getAlt() : $node->getText(), $label);
                        $nodes[] = new Image($target['href'], 0, 0, implode('', array_reverse($alt)));

                        continue;
                    }

                    $link = $target['href'] !== '' ? TextLink::make($target['href'], '', $target['title']) : null;

                    foreach (array_reverse($label) as $node) {
                        if ($link !== null && $node instanceof TextRun && $node->getLink() === null) {
                            $this->linkRun($node, $link);
                        }

                        $nodes[] = $node;
                    }

                    // A link holds no other link.
                    $linksEndAt = $depth;

                    continue;
                }
            } elseif ($char === '*' || $char === '_' || $char === '~') {
                $size = strspn($text, $char, $i);
                [$opens, $closes] = $this->flanking($text, $i, $size);

                // GFM strikes text out with two tildes, not with more.
                if (($opens || $closes) && ($char !== '~' || $size === 2)) {
                    $delimiters[] = ['node' => count($nodes), 'char' => $char, 'size' => $size, 'opens' => $opens, 'closes' => $closes];
                    $nodes[] = new TextRun(substr($text, $i, $size));

                    continue;
                }
            }

            $plain = substr($text, $i, $size);
        }

        if ($plain !== '') {
            $nodes[] = new TextRun($plain);
        }

        $this->pairDelimiters($nodes, $delimiters);

        return $this->mergeRuns($nodes);
    }

    private function linkRun(TextRun $run, TextLink $link): void
    {
        $style = $run->getStyle() ?? TextStyle::make();

        if ($style->getColor() !== self::CODE_SPAN_COLOR) {
            $style->setUnderline()->setColor('#2563EB');
        }

        $run->setLink($link)->setStyle($style);
    }

    /** Backslash escapes and character references replaced by the character they stand for. */
    private function unescape(string $text): string
    {
        return preg_replace_callback(
            '/' . self::ESCAPE . '/',
            static fn (array $m): string => $m[0][0] === '\\'
                ? substr($m[0], 1)
                : html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $text,
        ) ?? $text;
    }

    /** Position of the next run of exactly $size backticks. */
    private function findBackticks(string $text, int $size, int $from): ?int
    {
        while (($at = strpos($text, '`', $from)) !== false) {
            $found = strspn($text, '`', $at);

            if ($found === $size) {
                return $at;
            }

            $from = $at + $found;
        }

        return null;
    }

    /**
     * What a run of delimiters may do, given the characters around it:
     * "2 * 3 * 4" and "snake_case_name" hold no emphasis.
     *
     * @return array{bool, bool} may open, may close
     */
    private function flanking(string $text, int $at, int $size): array
    {
        $before = $this->characterClass(preg_match('/[^\x80-\xBF][\x80-\xBF]*$/D', substr($text, max(0, $at - 4), min(4, $at)), $m) === 1 ? $m[0] : '');
        $after = $this->characterClass(preg_match('/^.[\x80-\xBF]*/s', substr($text, $at + $size, 4), $m) === 1 ? $m[0] : '');

        $left = $after !== 'space' && ($after === 'word' || $before !== 'word');
        $right = $before !== 'space' && ($before === 'word' || $after !== 'word');

        if ($text[$at] === '_') {
            return [$left && (! $right || $before === 'punctuation'), $right && (! $left || $after === 'punctuation')];
        }

        return [$left, $right];
    }

    /** @return 'space'|'punctuation'|'word' */
    private function characterClass(string $char): string
    {
        return match (true) {
            $char === '' || preg_match('/^[\s\p{Z}]$/u', $char) === 1 => 'space',
            preg_match('/^[\p{P}\p{S}]$/u', $char) === 1 => 'punctuation',
            default => 'word',
        };
    }

    /**
     * The "(destination "title")" part of a link or an image.
     *
     * @return array{href: string, title: string, end: int}|null end: position after the closing parenthesis
     */
    private function parseLinkTarget(string $text, int $at): ?array
    {
        if (($text[$at] ?? '') !== '(') {
            return null;
        }

        $start = $at + 1 + strspn($text, " \t\n", $at + 1);

        if (preg_match('/\G<((?:[^<>\\\\\n]|\\\\.)*+)>/', $text, $m, 0, $start) === 1) {
            $href = $m[1];
            $end = $start + strlen($m[0]);
        } else {
            $end = $this->destinationEnd($text, $start, " \t\n");
            $href = $end !== null ? substr($text, $start, $end - $start) : '';
        }

        $rest = '/\G(?:\s+(?|"((?:[^"\\\\]|\\\\.)*+)"|\'((?:[^\'\\\\]|\\\\.)*+)\'|\(((?:[^()\\\\]|\\\\.)*+)\)))?\s*\)/s';

        if ($end !== null && preg_match($rest, $text, $m, 0, $end) === 1) {
            return ['href' => $this->unescape($href), 'title' => $this->unescape($m[1] ?? ''), 'end' => $end + strlen($m[0])];
        }

        // Not CommonMark, but common in the wild and always accepted here:
        // a destination with spaces and no angle brackets.
        $end = $this->destinationEnd($text, $start, '');

        if ($end === null || ($text[$end] ?? '') !== ')') {
            return null;
        }

        $href = rtrim(substr($text, $start, $end - $start));
        $title = '';

        if (preg_match('/^(.*\S)\s+"([^"]*)"$/s', $href, $m) === 1) {
            [, $href, $title] = $m;
        }

        return ['href' => $this->unescape($href), 'title' => $this->unescape($title), 'end' => $end + 1];
    }

    /**
     * Where a destination starting at $from ends: at one of the $stops, or
     * at the parenthesis that closes the link. Null when its own
     * parentheses are not balanced; their depth is limited, as in the
     * reference implementation, so that "((((…" costs nothing.
     */
    private function destinationEnd(string $text, int $from, string $stops): ?int
    {
        $length = strlen($text);
        $depth = 0;
        $i = $from;

        while (($i += strcspn($text, '\\()' . $stops, $i)) < $length) {
            if ($text[$i] === '\\') {
                $i = min($i + 2, $length);
            } elseif ($text[$i] === '(' && $depth < 32) {
                $depth++;
                $i++;
            } elseif ($text[$i] === ')' && $depth > 0) {
                $depth--;
                $i++;
            } else {
                break;
            }
        }

        return $depth === 0 ? $i : null;
    }

    /**
     * Pairs emphasis delimiters and styles the runs they surround
     * ("process emphasis" in CommonMark). What is left of a delimiter
     * once paired stays in the text.
     *
     * @param list<TextRun|Image>   $nodes
     * @param list<InlineDelimiter> $delimiters
     */
    private function pairDelimiters(array $nodes, array $delimiters): void
    {
        if ($delimiters === []) {
            return;
        }

        $openers = [];   // positions in $delimiters, innermost last
        $searched = [];  // kind of closer => no opener up to this position matches it
        $left = [];      // characters each delimiter still has to pair
        $changes = [];   // style => node => how many spans start (> 0) or stop (< 0) there

        foreach ($delimiters as $d => $closer) {
            $left[$d] = $closer['size'];
            $kind = $closer['char'] . ($closer['opens'] ? '+' : '-') . ($closer['size'] % 3);

            while ($closer['closes'] && $left[$d] > 0) {
                $at = count($openers) - 1;

                while ($at >= 0 && $openers[$at] > ($searched[$kind] ?? -1) && ! $this->canPair($delimiters[$openers[$at]], $closer)) {
                    $at--;
                }

                if ($at < 0 || $openers[$at] <= ($searched[$kind] ?? -1)) {
                    $searched[$kind] = $d - 1;

                    break;
                }

                // What was opened in between can no longer be closed.
                while (count($openers) > $at + 1) {
                    array_pop($openers);
                }

                $opener = $openers[$at];
                $used = min($left[$opener], $left[$d], 2);
                $style = $closer['char'] === '~' ? 'strike' : ($used === 2 ? 'bold' : 'italic');
                $start = $delimiters[$opener]['node'] + 1;

                $changes[$style][$start] = ($changes[$style][$start] ?? 0) + 1;
                $changes[$style][$closer['node']] = ($changes[$style][$closer['node']] ?? 0) - 1;
                $left[$d] -= $used;
                $left[$opener] -= $used;

                if ($left[$opener] === 0) {
                    array_pop($openers);
                }
            }

            if ($closer['opens'] && $left[$d] > 0) {
                $openers[] = $d;
            }
        }

        foreach ($delimiters as $d => $delimiter) {
            $node = $nodes[$delimiter['node']];

            if ($node instanceof TextRun) {
                $node->setText(str_repeat($delimiter['char'], $left[$d]));
            }
        }

        $bold = $italic = $strike = 0;

        for ($n = $delimiters[0]['node'], $count = count($nodes); $n < $count; $n++) {
            $bold += $changes['bold'][$n] ?? 0;
            $italic += $changes['italic'][$n] ?? 0;
            $strike += $changes['strike'][$n] ?? 0;
            $node = $nodes[$n];

            if ($node instanceof TextRun && $bold + $italic + $strike > 0) {
                $style = $node->getStyle() ?? TextStyle::make();
                $style->setBold($bold > 0 || $style->isBold());
                $style->setItalic($italic > 0 || $style->isItalic());
                $style->setStrikethrough($strike > 0 || $style->isStrikethrough());
                $node->setStyle($style);
            }
        }
    }

    /**
     * @param InlineDelimiter $opener
     * @param InlineDelimiter $closer
     */
    private function canPair(array $opener, array $closer): bool
    {
        if ($opener['char'] !== $closer['char']) {
            return false;
        }

        // "Rule of 3": in "*foo**bar*", the two asterisks do not close the first one.
        return $closer['char'] === '~'
            || (! $opener['closes'] && ! $closer['opens'])
            || ($opener['size'] + $closer['size']) % 3 !== 0
            || $opener['size'] % 3 === 0;
    }

    /**
     * Joins the neighbouring runs that look the same.
     *
     * @param  list<TextRun|Image> $nodes
     * @return list<TextRun|Image>
     */
    private function mergeRuns(array $nodes): array
    {
        $nodes = array_values(array_filter(
            $nodes,
            static fn (TextRun|Image $node): bool => $node instanceof Image || $node->getText() !== '',
        ));
        $merged = [];
        $text = '';
        $before = '';

        foreach ($nodes as $n => $node) {
            if ($node instanceof Image) {
                $merged[] = $node;

                continue;
            }

            $part = $node->getText();

            // The image leaves the text: of the spaces around it, one is enough.
            if (($nodes[$n - 1] ?? null) instanceof Image && ($before === '' || str_ends_with($before, ' ')) && $node->getStyle() === null) {
                $part = ltrim($part, $before === '' ? " \n" : ' ');
            }

            $text .= $part;
            $next = $nodes[$n + 1] ?? null;

            if ($next instanceof TextRun && $next->getLink() === $node->getLink() && $next->getStyle() == $node->getStyle()) {
                continue;
            }

            if ($text !== '') {
                $merged[] = new TextRun($text, $node->getStyle(), $node->getLink());
                $before = $text;
                $text = '';
            }
        }

        return $merged;
    }
}
