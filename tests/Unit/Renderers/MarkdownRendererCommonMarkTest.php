<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Contracts\DocumentElementInterface;
use Paperdoc\Document\{CodeBlock, Document, Footnote, Heading, Image, ListBlock, Paragraph, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Parsers\MarkdownParser;
use Paperdoc\Renderers\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the renderer writes must mean, for a CommonMark reader, what the
 * document says: text stays text, emphasis is emphasis, blocks keep their
 * content.
 */
class MarkdownRendererCommonMarkTest extends TestCase
{
    private function render(DocumentElementInterface ...$elements): string
    {
        $document = Document::make('md');
        $section = $document->openSection();

        foreach ($elements as $element) {
            $section->addElement($element);
        }

        return rtrim((new MarkdownRenderer())->render($document), "\n");
    }

    /**
     * @param list<array{0: string, 1?: string, 2?: string}> $runs text, look (letters among BIS), link
     */
    private static function paragraph(array $runs): Paragraph
    {
        $paragraph = new Paragraph();

        foreach ($runs as $run) {
            $look = $run[1] ?? '';
            $style = $look === '' ? null : TextStyle::make()
                ->setBold(str_contains($look, 'B'))
                ->setItalic(str_contains($look, 'I'))
                ->setStrikethrough(str_contains($look, 'S'));
            $paragraph->addRun(new TextRun($run[0], $style, isset($run[2]) ? TextLink::make($run[2]) : null));
        }

        return $paragraph;
    }

    private function parse(string $markdown): Document
    {
        $path = sys_get_temp_dir() . '/paperdoc_md_commonmark_' . uniqid() . '.md';
        file_put_contents($path, $markdown);

        try {
            $document = (new MarkdownParser())->parse($path);
        } finally {
            unlink($path);
        }

        $this->assertInstanceOf(Document::class, $document);

        return $document;
    }

    /* ------------------------- Emphasis ------------------------- */

    /** @return iterable<string, array{list<array{0: string, 1?: string, 2?: string}>, string}> */
    public static function emphasis(): iterable
    {
        yield 'trailing space inside the run' => [[['Hello ', 'B'], ['world']], '**Hello** world'];
        yield 'spaces on both sides' => [[['This is'], [' really ', 'I'], ['important.']], 'This is *really* important.'];
        yield 'word split over two runs' => [[['Para', 'B'], ['graph', 'B'], [' end']], '**Paragraph** end'];
        yield 'styled space' => [[['a'], [' ', 'B'], ['b']], 'a b'];
        yield 'space between two styled words' => [[['a', 'B'], [' ', 'B'], ['b', 'B']], '**a b**'];
        yield 'non-breaking space at the edge' => [[["Note\u{A0}", 'B'], [': x']], "**Note**\u{A0}: x"];
        yield 'strikethrough' => [[['old ', 'S'], ['new']], '~~old~~ new'];
        yield 'bold strikethrough' => [[['a', 'BS'], [' b']], '**~~a~~** b'];
        yield 'link inside a bold sentence' => [[['See (', 'B'], ['doc', 'B', 'u'], [') now', 'B']], '**See ([doc](u)) now**'];
        yield 'space inside a link' => [[['click here ', 'B', 'u'], ['now']], '**[click here](u)** now'];
        yield 'link split over two runs' => [[['Paper', '', 'u'], ['doc', '', 'u']], '[Paperdoc](u)'];
        // Delimiters cannot stand between punctuation and a letter.
        yield 'punctuation before a letter' => [[['Note:', 'B'], ['keep']], '**Note**:keep'];
        yield 'punctuation and space before a letter' => [[['Note: ', 'B'], ['keep']], '**Note:** keep'];
        yield 'punctuation after a letter' => [[['a'], ['(b)', 'B'], ['c']], 'a(**b**)c'];
        yield 'two styles in one word' => [[['a', 'B'], ['b', 'I'], [' c']], '**a**_b_ c'];
        yield 'two styles inside one word' => [[['a', 'B'], ['b', 'I'], ['c']], '**a***b*c'];
        yield 'bold after a literal star' => [[['x*'], ['b', 'B'], ['c']], 'x\***b**c'];
        yield 'blank line inside a bold run' => [[["a\n\nb", 'B']], "**a\nb**"];
    }

    /** @param list<array{0: string, 1?: string, 2?: string}> $runs */
    #[DataProvider('emphasis')]
    public function test_emphasis_delimiters_hug_the_text(array $runs, string $expected): void
    {
        $this->assertSame($expected, $this->render(self::paragraph($runs)));
    }

    public function test_footnote_marker_stays_next_to_its_text(): void
    {
        $paragraph = new Paragraph();
        $paragraph->addRun(new TextRun('Great!', TextStyle::make()->setBold(), null, Footnote::make('A *note*')));
        $paragraph->addRun(new TextRun('(see)', TextStyle::make()->setBold()));

        $this->assertSame("**Great!**[^1]**(see)**\n\n[^1]: A \\*note\\*", $this->render($paragraph));
    }

    /* -------------------------- Escapes ------------------------- */

    /** @return iterable<string, array{string, string}> */
    public static function literalText(): iterable
    {
        yield 'heading marker' => ['# not a heading', '\# not a heading'];
        yield 'bullet' => ['- not an item', '\- not an item'];
        yield 'plus sign' => ['+ 3 °C', '\+ 3 °C'];
        yield 'asterisk bullet' => ['* required', '\* required'];
        yield 'number and parenthesis' => ["1) not an item\n2) nor this", "1\\) not an item\n2\\) nor this"];
        yield 'quotation mark' => ['> not a quote', '\> not a quote'];
        yield 'thematic break' => ['---', '\---'];
        yield 'underscores alone' => ['____', '\____'];
        yield 'setext underline' => ["Total\n=====", "Total\n\\====="];
        yield 'second line' => ["a\n- b", "a\n\\- b"];
        yield 'fence' => ['```', '\`\`\`'];
        yield 'table row' => ['| a |', '\| a |'];
        yield 'table delimiter row' => ["a | b\n--- | ---", "a | b\n\\--- | ---"];
        yield 'indented text' => ['    four spaces', 'four spaces'];
        yield 'stars' => ['Literal *stars* here', 'Literal \*stars\* here'];
        yield 'underscores' => ['Literal _words_ here', 'Literal \_words\_ here'];
        yield 'strikethrough' => ['a ~~b~~ c', 'a \~\~b\~\~ c'];
        yield 'code' => ['a `b` c', 'a \`b\` c'];
        yield 'link' => ['A [bracket](not-a-link) here', 'A [bracket\](not-a-link) here'];
        yield 'image' => ['![a](b)', '![a\](b)'];
        yield 'raw HTML' => ['<script>alert(1)</script>', '\<script>alert(1)\</script>'];
        yield 'character reference' => ['Write &copy; or &#169;', 'Write \&copy; or \&#169;'];
        yield 'backslash before punctuation' => ['a \* b', 'a \\\\\* b'];

        // Nothing to escape: the text must stay readable.
        yield 'identifier' => ['snake_case_name and __A__B', 'snake_case_name and \_\_A__B'];
        yield 'arithmetic' => ['2 * 3 < 7 & 8', '2 * 3 < 7 & 8'];
        yield 'path' => ['C:\Users\me', 'C:\Users\me'];
        yield 'reference' => ['See [1], #12 and ~5 items - ok', 'See [1], #12 and ~5 items - ok'];
        yield 'blank to fill in' => ['Name: ____', 'Name: ____'];
    }

    #[DataProvider('literalText')]
    public function test_text_stays_text(string $text, string $expected): void
    {
        $this->assertSame($expected, $this->render(self::paragraph([[$text]])));
    }

    /** Headings, items, cells and quotations escape the same way. */
    public function test_text_stays_text_in_every_block(): void
    {
        $list = ListBlock::bullet();
        $list->addText('# a *b*');
        $table = (new Table())->addRow((new TableRow())->addCell(
            (new TableCell())->addElement(self::paragraph([['a *b* | c']])),
        ));

        $list->addText('1. a');

        $this->assertSame("- \\# a \\*b\\*\n- 1\\. a", $this->render($list));
        $this->assertSame("| a \\*b\\* \\| c |\n| --- |", $this->render($table));
        $this->assertSame('## a \*b\* \#', $this->render(Heading::make('a *b* #', 2)));
    }

    public function test_heading_stays_on_one_line(): void
    {
        $heading = (new Paragraph(\Paperdoc\Document\Style\ParagraphStyle::make()->setHeadingLevel(3)))
            ->addRun(new TextRun("Line one\nLine two"));

        $this->assertSame('## Line one Line two', $this->render(Heading::make("Line one\nLine two", 2)));
        $this->assertSame('### Line one Line two', $this->render($heading));
    }

    public function test_invalid_utf8_is_replaced(): void
    {
        $this->assertSame("caf\u{FFFD} \\*x\\*", $this->render(self::paragraph([["caf\xE9 *x*"]])));
    }

    /* --------------------------- Blocks ------------------------- */

    /** @return iterable<string, array{string}> */
    public static function codeWithFences(): iterable
    {
        yield 'three backticks' => ["Use:\n```js\nalert(1)\n```\nThat is all."];
        yield 'four backticks' => ["````\nfour\n````"];
        yield 'tildes' => ["~~~\ntilde\n~~~"];
        yield 'markup' => ["# a *b*\n\n    \$x[0] = '\\\\';"];
    }

    #[DataProvider('codeWithFences')]
    public function test_code_block_is_recovered_verbatim(string $code): void
    {
        $elements = $this->parse($this->render(CodeBlock::make($code, 'markdown'), self::paragraph([['After.']])))
            ->getSections()[0]->getElements();

        $this->assertCount(2, $elements);
        $this->assertInstanceOf(Paragraph::class, $elements[0]);
        $this->assertSame($code, $elements[0]->getPlainText());
        $this->assertInstanceOf(Paragraph::class, $elements[1]);
        $this->assertSame('After.', $elements[1]->getPlainText());
    }

    public function test_code_language_cannot_break_the_fence(): void
    {
        $this->assertSame("```a b\nx\n```", $this->render(CodeBlock::make('x', "`a\nb`")));
    }

    public function test_children_are_indented_to_the_content_of_their_item(): void
    {
        $list = ListBlock::ordered(9);
        $list->addText('nine')->addList(ListBlock::bullet()->addItem(\Paperdoc\Document\ListItem::make('under nine')));
        $under = ListBlock::bullet();
        $under->addText('under ten')->addList(ListBlock::ordered()->addItem(\Paperdoc\Document\ListItem::make('deeper')));
        $list->addText('ten')->addList($under);

        $this->assertSame(
            "9. nine\n   - under nine\n10. ten\n    - under ten\n      1. deeper",
            $this->render($list),
        );
    }

    public function test_nested_code_keeps_its_blank_lines(): void
    {
        $list = ListBlock::ordered();
        $list->addText("Run\nthis:")->addBlock(CodeBlock::make("one()\n\ntwo()", 'php'));

        $this->assertSame("1. Run\n   this:\n   ```php\n   one()\n\n   two()\n   ```", $this->render($list));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function images(): iterable
    {
        yield 'ordinary' => ['img/a.png', 'Logo', '![Logo](img/a.png)'];
        yield 'space' => ['reports/Q3 results.png', 'Chart', '![Chart](<reports/Q3 results.png>)'];
        yield 'parentheses' => ['img/photo (1).png', 'Photo', '![Photo](<img/photo (1).png>)'];
        yield 'unbalanced parenthesis' => ['img/a)b.png', 'Odd', '![Odd](<img/a)b.png>)'];
        yield 'brackets in the alternative text' => ['ok.png', 'see ] *here*', '![see \] \*here\*](ok.png)'];
        yield 'line break in the alternative text' => ['ok.png', "a\nb", '![a b](ok.png)'];
    }

    #[DataProvider('images')]
    public function test_image_is_an_image_whatever_its_path(string $src, string $alt, string $expected): void
    {
        $markdown = $this->render(Image::make($src, 0, 0, $alt));
        $this->assertSame($expected, $markdown);

        $image = $this->parse($markdown)->getSections()[0]->getElements()[0];
        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($src, $image->getSrc());
        $this->assertSame(str_replace("\n", ' ', $alt), $image->getAlt());
    }

    /* ----------------------- Round trips ------------------------ */

    /** @return iterable<string, array{string}> */
    public static function hostileText(): iterable
    {
        yield 'every ASCII punctuation' => ['!"#$%&\'()*+,-./:;<=>?@[\]^_`{|}~'];
        yield 'delimiters everywhere' => ['*a* **b** _c_ __d__ ~~e~~ `f` ***g*** x*y*z'];
        yield 'links' => ['[a](b "c") ![d](e) <https://f.g> <h@i.j> [k][l] ](m)'];
        yield 'references' => ['&amp; &copy; &#38; & &; \&amp;'];
        yield 'backslashes' => ['\ \\\\ \* C:\dir\*.txt ends with \\'];
        yield 'non-Latin' => ['été_à_côté « *cité* » 汉字_汉字_ 🙂_x_'];
        yield 'hashes' => ['## a ##'];
    }

    /** Text -> Markdown -> text, and the second pass writes the same file. */
    #[DataProvider('hostileText')]
    public function test_text_survives_a_round_trip(string $text): void
    {
        $markdown = $this->render(self::paragraph([[$text]]));
        $document = $this->parse($markdown);
        $elements = $document->getSections()[0]->getElements();

        $this->assertCount(1, $elements);
        $this->assertInstanceOf(Paragraph::class, $elements[0]);
        $this->assertSame($text, $elements[0]->getPlainText());
        $this->assertSame($markdown, $this->render($elements[0]));
        $this->assertSame($text, $this->parse($this->render(Heading::make($text, 2)))->getSections()[0]->getElements()[0]->getPlainText());
    }

    public function test_markdown_to_markdown_keeps_formatting(): void
    {
        $markdown = <<<'MD'
            # Title

            A **bold [link](https://e.org/a_(b) "T")**, *it* and ~~gone~~ with `a*b*` and `` `x` ``.

            ```
            $a[0] * $b; // *x* <b>

            # not a heading
            ```

            ```
            one line
            ```

            ![Chart](<reports/Q3 results.png>)

            | a | b |
            | --- | --- |
            | `x \| y` | ![i](i.png) |
            MD;

        $expected = str_replace('(https://e.org/a_(b) "T")', '(<https://e.org/a_(b)> "T")', $markdown);
        $first = $this->render(...$this->parse($markdown)->getSections()[0]->getElements());

        $this->assertSame($expected, $first);
        $this->assertSame($first, $this->render(...$this->parse($first)->getSections()[0]->getElements()));
    }
}
