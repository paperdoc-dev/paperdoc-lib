<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Blockquote, Document, Footnote, ListBlock, ListItem, Paragraph, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * GFM readers make a link of a bare address, up to the next space: a
 * backslash in it, or markup glued to it, would become a part of the
 * address or cut it short.
 */
class MarkdownRendererAddressTest extends TestCase
{
    /** @param list<array{0: string, 1?: string, 2?: string}> $runs text, look (letters among BIS, or C for code), link */
    private function render(array $runs): string
    {
        $paragraph = new Paragraph();

        foreach ($runs as $run) {
            $look = $run[1] ?? '';
            $style = $look === '' ? null : TextStyle::make()
                ->setBold(str_contains($look, 'B'))
                ->setItalic(str_contains($look, 'I'))
                ->setStrikethrough(str_contains($look, 'S'));

            if ($look === 'C') {
                $style?->setFontFamily('Courier')->setColor('#BE185D');
            }

            $paragraph->addRun(new TextRun($run[0], $style, isset($run[2]) ? TextLink::make($run[2]) : null));
        }

        $document = Document::make('docx');
        $document->openSection()->addElement($paragraph);

        return rtrim((new MarkdownRenderer())->render($document), "\n");
    }

    /** @return iterable<string, array{string}> */
    public static function plainAddresses(): iterable
    {
        yield 'underscore before a parenthesis' => ['See https://en.wikipedia.org/wiki/Mercury_(planet) for details.'];
        yield 'underscore after a slash' => ['Assets: https://example.com/_next/static/a.js'];
        yield 'tilde after a slash' => ['Home: http://people.example.edu/~smith/'];
        yield 'delimiters that cannot pair' => ['https://example.com/?q=_a&x=b*c'];
        yield 'delimiters inside words' => ['https://example.com/a_b_c?d=e_f_g'];
        yield 'at the end of a sentence' => ['It is at www.example.com/_a.'];
        yield 'in parentheses' => ['The page (http://example.com/_a) is gone'];
        yield 'two addresses' => ['http://example.com/_a and http://example.com/_b'];
        yield 'before a line break' => ["http://example.com/_a\nhttp://example.com/_b"];
        yield 'closing bracket' => ['http://example.com/?a]=1'];
    }

    #[DataProvider('plainAddresses')]
    public function test_address_is_written_as_it_is(string $text): void
    {
        $this->assertSame($text, $this->render([[$text]]));
    }

    /** @return iterable<string, array{list<array{0: string, 1?: string, 2?: string}>, string}> */
    public static function ambiguousAddresses(): iterable
    {
        yield 'delimiters that pair with each other' => [[['https://a.b/_c_/d']], '[https://a.b/\_c\_/d](https://a.b/_c_/d)'];
        yield 'delimiters that pair across two addresses' => [
            [['http://a.b/_c http://a.b/d_/']],
            'http://a.b/_c [http://a.b/d\_/](http://a.b/d_/)',
        ];
        yield 'delimiter that pairs with the emphasis around it' => [
            [['see https://a.b/c*d ', 'B'], ['now']],
            '**see [https://a.b/c\*d](https://a.b/c*d)** now',
        ];
        yield 'delimiter that pairs with a lone tilde' => [
            [['~5 at http://a.b/~smith/']],
            '~5 at [http://a.b/\~smith/](http://a.b/~smith/)',
        ];
        yield 'delimiter that opens before the punctuation of the next run' => [
            [['http://a.b/_'], ['. Then', 'S'], [' http://a.b/c_/']],
            'http://a.b/_~~. Then~~ [http://a.b/c\_/](http://a.b/c_/)',
        ];
        yield 'text that reads as an entity' => [[['https://a.b/?c&copy;=1']], '[https://a.b/?c\&copy;=1](https://a.b/?c\&copy;=1)'];
        yield 'without a scheme' => [[['www.a.b/_c_']], '[www.a.b/\_c](http://www.a.b/_c)\_'];
        yield 'punctuation of the sentence stays out' => [[['(https://a.b/_c_/d).']], '([https://a.b/\_c\_/d](https://a.b/_c_/d)).'];
        yield 'followed by an escaped character' => [[['https://a.b/c`d`']], '[https://a.b/c](https://a.b/c)\`d\`'];
        yield 'followed by text that looks like a tag' => [[['https://a.b/c<d>']], '[https://a.b/c](https://a.b/c)\<d>'];
    }

    /** @param list<array{0: string, 1?: string, 2?: string}> $runs */
    #[DataProvider('ambiguousAddresses')]
    public function test_address_that_would_need_a_backslash_is_written_as_a_link(array $runs, string $expected): void
    {
        $this->assertSame($expected, $this->render($runs));
    }

    /** @return iterable<string, array{list<array{0: string, 1?: string, 2?: string}>, string}> */
    public static function neighbours(): iterable
    {
        yield 'whole address in bold' => [[['at '], ['https://a.b/c', 'B'], [' now']], 'at **https://a.b/c** now'];
        yield 'bold address before a full stop' => [[['https://a.b/c', 'B'], ['. Then']], '**https://a.b/c**. Then'];
        yield 'bold end of an address' => [[['https://a.b/v1/'], ['users', 'B']], '[https://a.b/v1/](https://a.b/v1/)**users**'];
        yield 'code after an address' => [[['https://a.b/'], ['id', 'C']], '[https://a.b/](https://a.b/)`id`'];
        yield 'link after an address' => [[['https://a.b/c'], ['(copy)', '', 'u']], '[https://a.b/c](https://a.b/c)[(copy)](u)'];
        yield 'punctuation that leaves the bold text' => [
            [['see https://a.b/c/ (', 'B'], ['d)']],
            '**see [https://a.b/c/](https://a.b/c/)** (d)',
        ];
    }

    /** @param list<array{0: string, 1?: string, 2?: string}> $runs */
    #[DataProvider('neighbours')]
    public function test_nothing_is_glued_to_a_bare_address(array $runs, string $expected): void
    {
        $this->assertSame($expected, $this->render($runs));
    }

    public function test_address_does_not_pair_with_the_other_texts_of_its_paragraph(): void
    {
        $texts = ['http://a.b/_c', 'http://a.b/d_/'];
        $first = '[http://a.b/\_c](http://a.b/_c)';
        $second = '[http://a.b/d\_/](http://a.b/d_/)';

        $cell = new TableCell();
        $item = ListItem::make($texts[0])->addBlock((new Paragraph())->addRun(new TextRun($texts[1])));
        $quote = new Blockquote();

        foreach ($texts as $text) {
            $cell->addElement((new Paragraph())->addRun(new TextRun($text)));
            $quote->addElement((new Paragraph())->addRun(new TextRun($text)));
        }

        $table = (new Table())->addRow((new TableRow())->addCell($cell));
        $quoteInCell = (new Table())->addRow((new TableRow())->addCell((new TableCell())->addElement($quote)));
        $listInCell = (new Table())->addRow((new TableRow())->addCell(
            (new TableCell())->addElement(ListBlock::bullet()->addItem(ListItem::make($texts[0]))->addItem(ListItem::make($texts[1]))),
        ));

        $document = Document::make('docx');
        $section = $document->openSection();

        foreach ([$table, $quoteInCell, $listInCell, ListBlock::bullet()->addItem($item)] as $element) {
            $section->addElement($element);
        }

        $this->assertSame(
            "| {$first} {$second} |\n| --- |\n\n| {$first} {$second} |\n| --- |\n\n| {$first}, {$second} |\n| --- |\n\n- {$first}\n  {$second}",
            rtrim((new MarkdownRenderer())->render($document), "\n"),
        );
    }

    public function test_address_alone_in_its_cell_or_item_is_written_as_it_is(): void
    {
        $table = new Table();
        $table->addRowFromArray(['http://a.b/_c', 'http://a.b/_d']);

        $document = Document::make('docx');
        $document->openSection()->addElement($table);
        $document->openSection()->addElement(ListBlock::bullet()->addItem(ListItem::make('http://a.b/_c')));

        $markdown = (new MarkdownRenderer())->render($document);

        $this->assertStringContainsString('| http://a.b/_c | http://a.b/_d |', $markdown);
        $this->assertStringContainsString('- http://a.b/_c', $markdown);
    }

    public function test_footnote_marker_is_not_read_as_a_part_of_the_address(): void
    {
        $document = Document::make('docx');
        $document->openSection()->addElement((new Paragraph())->addRun(new TextRun('https://a.b/c', footnote: new Footnote('A note'))));

        $this->assertSame("[https://a.b/c](https://a.b/c)[^1]\n\n[^1]: A note\n\n", (new MarkdownRenderer())->render($document));
    }

    /* ------------------------- Links whose text mixes formats ------------------------- */

    /** @return iterable<string, array{list<array{0: string, 1?: string, 2?: string}>, string}> */
    public static function mixedLinks(): iterable
    {
        yield 'bold word' => [[['Read ', '', 'u'], ['this', 'B', 'u'], [' page', '', 'u']], '[Read **this** page](u)'];
        yield 'code' => [[['1. '], ['Overriding ', '', 'u'], ['clone()', 'C', 'u']], '1. [Overriding `clone()`](u)'];
        yield 'what all of it looks like goes around' => [[['a ', 'B', 'u'], ['b', 'BI', 'u']], '**[a *b*](u)**'];
        yield 'starting inside a bold text' => [[['See ', 'B'], ['the ', 'B', 'u'], ['doc', '', 'u'], [' now']], '**See** [**the** doc](u) now'];
        yield 'space at the end' => [[['a', '', 'u'], [' b ', 'I', 'u'], ['c']], '[a *b*](u) c'];
        yield 'brackets, and bold that cannot start before one' => [[['[a', '', 'u'], ['] b', 'B', 'u']], '[\[a\] **b**](u)'];
        yield 'another link' => [[['a', '', 'u'], ['b', 'B', 'v']], '[a](u)**[b](v)**'];
        yield 'same link further on' => [[['a', '', 'u'], [' and '], ['b', 'B', 'u']], '[a](u) and **[b](u)**'];
    }

    /** @param list<array{0: string, 1?: string, 2?: string}> $runs */
    #[DataProvider('mixedLinks')]
    public function test_link_whose_text_mixes_formats_is_one_link(array $runs, string $expected): void
    {
        $this->assertSame($expected, $this->render($runs));
    }
}
