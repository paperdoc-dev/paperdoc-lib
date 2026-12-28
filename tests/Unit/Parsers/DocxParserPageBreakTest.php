<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Paragraph;
use Paperdoc\Enum\Alignment;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a page break ends up relative to what the paragraph that carries
 * it holds, and what becomes of the marks Word leaves where its own pages
 * started.
 */
class DocxParserPageBreakTest extends TestCase
{
    use BuildsDocxPackages;

    private const BREAK = '<w:r><w:br w:type="page"/></w:r>';

    private const HINT = '<w:r><w:lastRenderedPageBreak/></w:r>';

    private const NUMBERED = '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>';

    public function test_break_after_the_text_follows_the_paragraph(): void
    {
        $document = $this->parseBody($this->p($this->r('Signature') . self::BREAK) . $this->p($this->r('Appendix')));

        $this->assertSame(['Signature', '<page break>', 'Appendix'], $this->outline($document));
    }

    public function test_break_before_the_text_precedes_the_paragraph(): void
    {
        $document = $this->parseBody($this->p($this->r('Intro')) . $this->p(self::BREAK . $this->r('Appendix')));

        $this->assertSame(['Intro', '<page break>', 'Appendix'], $this->outline($document));
    }

    public function test_break_on_its_own_and_consecutive_breaks_are_kept(): void
    {
        $document = $this->parseBody($this->p(self::BREAK) . $this->p($this->r('a') . self::BREAK . self::BREAK . $this->r('b')));

        $this->assertSame(['<page break>', 'a', '<page break>', '<page break>', 'b'], $this->outline($document));
    }

    public function test_break_inside_the_text_cuts_the_paragraph_and_both_parts_keep_its_style(): void
    {
        $document = $this->parseBody($this->p(
            $this->r('one ') . '<w:r><w:t>two</w:t><w:br w:type="page"/><w:t>three</w:t></w:r>' . $this->r(' four'),
            '<w:jc w:val="center"/>',
        ));

        $this->assertSame(['one two', '<page break>', 'three four'], $this->outline($document));

        [$before, , $after] = $document->getSections()[0]->getElements();

        $this->assertInstanceOf(Paragraph::class, $before);
        $this->assertInstanceOf(Paragraph::class, $after);
        $this->assertSame(Alignment::CENTER, $before->getStyle()?->getAlignment());
        $this->assertSame(Alignment::CENTER, $after->getStyle()?->getAlignment());
        $this->assertNotSame($before->getStyle(), $after->getStyle());
    }

    public function test_break_carried_by_a_heading_is_kept_on_its_side_of_the_text(): void
    {
        $style = '<w:pStyle w:val="Heading1"/>';

        $document = $this->parseBody(
            $this->p(self::BREAK . $this->r('Chapter 1'), $style) . $this->p($this->r('Chapter 2') . self::BREAK, $style),
        );

        $this->assertSame(['<page break>', 'H1 Chapter 1', 'H1 Chapter 2', '<page break>'], $this->outline($document));
    }

    public function test_break_after_the_last_item_follows_the_list(): void
    {
        $numPr = '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>';

        $document = $this->parseBody(
            $this->p($this->r('one'), $numPr) . $this->p($this->r('two') . self::BREAK, $numPr) . $this->p($this->r('next page')),
        );

        $this->assertSame(['- one | - two', '<page break>', 'next page'], $this->outline($document));
    }

    public function test_break_before_the_first_item_precedes_the_list(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('Intro')) . $this->p(self::BREAK . $this->r('one'), self::NUMBERED) . $this->p($this->r('two'), self::NUMBERED),
        );

        $this->assertSame(['Intro', '<page break>', '- one | - two'], $this->outline($document));
    }

    /** An item is not cut in two, but its words must not run together either. */
    public function test_words_on_either_side_of_a_break_inside_an_item_stay_apart(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('one') . self::BREAK . $this->r('two'), self::NUMBERED)
            . $this->p('<w:r><w:t>A</w:t><w:br w:type="page"/><w:tab/><w:t>B</w:t></w:r>', self::NUMBERED),
        );

        $this->assertSame(["- one\ntwo | - A\nB", '<page break>', '<page break>'], $this->outline($document));
    }

    /* -------------------------------------------------------------
     | Pictures and text boxes
     |------------------------------------------------------------- */

    /**
     * T is a run of text, P a picture, B a text box, | a page break.
     *
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function mixedParagraphs(): iterable
    {
        $picture = '<image media/image1.png>';
        $break = '<page break>';
        $heading = '<w:pStyle w:val="Heading1"/>';

        yield 'picture after the break' => ['T|P', '', ['text', $break, $picture]];
        yield 'picture before the break' => ['TP|T', '', [$picture, 'text', $break, 'text']];
        yield 'text box before the break' => ['TB|T', '', ['text', 'box', $break, 'text']];
        yield 'text box after the break' => ['T|BT', '', ['text', $break, 'text', 'box']];
        yield 'one on each side' => ['P|P|TB', '', [$picture, $break, $picture, $break, 'text', 'box']];
        yield 'heading, then a picture' => ['T|P', $heading, ['H1 text', $break, $picture]];
        yield 'picture, then a heading' => ['P|TB', $heading, [$picture, $break, 'H1 text', 'box']];
        yield 'item, then a picture' => ['TB|P', self::NUMBERED, ['- text', 'box', $break, $picture]];
        yield 'picture, then an item' => ['P|T', self::NUMBERED, [$picture, $break, '- text']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('mixedParagraphs')]
    public function test_everything_stays_on_its_side_of_the_break(string $content, string $properties, array $expected): void
    {
        $runs = strtr($content, [
            'T' => $this->r('text'),
            'P' => $this->picture('rId1'),
            'B' => $this->textBox($this->p($this->r('box'))),
            '|' => self::BREAK,
        ]);

        $document = $this->parseBody($this->p($runs, $properties), [
            'word/_rels/document.xml.rels' => $this->imageRelationships(['rId1' => 'media/image1.png']),
            'word/media/image1.png' => 'PICTURE',
        ]);

        $this->assertSame($expected, $this->outline($document));
    }

    /* -------------------------------------------------------------
     | Marks of the last layout (w:lastRenderedPageBreak)
     |------------------------------------------------------------- */

    /**
     * What Word saves around an explicit break: the page it starts carries
     * the mark as well.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function marksNextToABreak(): iterable
    {
        $p = static fn (string $runs, string $properties = ''): string => "<w:p><w:pPr>{$properties}</w:pPr>{$runs}</w:p>";
        $t = static fn (string $text): string => "<w:r><w:t>{$text}</w:t></w:r>";

        yield 'in the next paragraph' => [$p($t('a') . self::BREAK) . $p(self::HINT . $t('b')), ['a', '<page break>', 'b']];
        yield 'in the same paragraph' => [$p($t('a') . self::BREAK . self::HINT . $t('b')), ['a', '<page break>', 'b']];
        yield 'after a break on its own' => [$p($t('a')) . $p(self::BREAK) . $p(self::HINT . $t('b')), ['a', '<page break>', 'b']];
        yield 'in the next item' => [$p($t('a') . self::BREAK) . $p(self::HINT . $t('b'), self::NUMBERED), ['a', '<page break>', '- b']];
        yield 'after some text of the new page' => [$p($t('a') . self::BREAK . $t('b') . self::HINT . $t('c')), ['a', '<page break>', 'bc']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('marksNextToABreak')]
    public function test_mark_of_a_page_that_a_break_already_starts_adds_no_blank_page(string $body, array $expected): void
    {
        $this->assertSame($expected, $this->outline($this->parseBody($body)));
    }

    public function test_mark_on_its_own_is_a_break_before_the_paragraph_it_is_in(): void
    {
        $document = $this->parseBody(
            $this->p($this->r('a')) . $this->p(self::HINT . $this->r('b')) . $this->p($this->r('c') . self::HINT . $this->r('d')),
        );

        $this->assertSame(['a', '<page break>', 'b', '<page break>', 'cd'], $this->outline($document));
    }

    public function test_paragraph_or_list_that_spans_several_pages_adds_no_blank_page(): void
    {
        $spanning = $this->r('x') . self::HINT . $this->r('y') . self::HINT . $this->r('z');

        $document = $this->parseBody(
            $this->p($this->r('a')) . $this->p($spanning)
            . $this->p($this->r('one'), self::NUMBERED)
            . $this->p(self::HINT . $this->r('two'), self::NUMBERED)
            . $this->p($this->r('thr') . self::HINT . $this->r('ee'), self::NUMBERED),
        );

        $this->assertSame(['a', '<page break>', 'xyz', '- one | - two | - three', '<page break>'], $this->outline($document));
    }

    public function test_break_that_follows_a_mark_is_kept(): void
    {
        $document = $this->parseBody($this->p($this->r('a')) . $this->p(self::HINT . self::BREAK) . $this->p($this->r('b')));

        $this->assertSame(['a', '<page break>', '<page break>', 'b'], $this->outline($document));
    }
}
