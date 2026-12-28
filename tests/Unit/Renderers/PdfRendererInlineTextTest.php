<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{CodeBlock, Document, Footnote, Heading, ListBlock, ListItem, Paragraph, TextRun, TextZone};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{ParagraphStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\DocumentManager;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\TestCase;

/**
 * How the runs of a paragraph share its lines: one baseline, wrapping
 * across runs, line breaks, tabs, indentation, alignment and text
 * direction.
 */
class PdfRendererInlineTextTest extends TestCase
{
    use ReadsPdfLayout;

    private const RIGHT_EDGE = 555.28;

    /**
     * @param list<TextRun|string> $runs
     */
    private function paragraph(array $runs, ?ParagraphStyle $style = null): Paragraph
    {
        $paragraph = new Paragraph($style);

        foreach ($runs as $run) {
            $paragraph->addRun(is_string($run) ? new TextRun($run) : $run);
        }

        return $paragraph;
    }

    /**
     * @return array{
     *     texts: list<array{x: float, y: float, font: string, size: float, text: string}>,
     *     rects: list<array{x: float, y: float, w: float, h: float}>,
     *     images: list<array{x: float, y: float, w: float, h: float}>,
     *     lines: list<array{x1: float, y1: float, x2: float, y2: float}>,
     *     links: list<array{x1: float, y1: float, x2: float, y2: float, uri: string}>
     * }
     */
    private function firstPage(\Paperdoc\Contracts\DocumentElementInterface ...$elements): array
    {
        $document = Document::make('pdf');
        $section = $document->openSection();

        foreach ($elements as $element) {
            $section->addElement($element);
        }

        return $this->pdfPages((new PdfRenderer())->render($document))[0];
    }

    private function bold(string $text): TextRun
    {
        return new TextRun($text, TextStyle::make()->setBold());
    }

    /* ---------------------------------------------------------------
     | Runs
     |--------------------------------------------------------------- */

    public function test_runs_of_a_paragraph_share_a_baseline(): void
    {
        $page = $this->firstPage($this->paragraph(['This is ', $this->bold('very important'), ' text.']));

        $this->assertSame(['This is very important text.'], $this->pdfLines($page));
        $this->assertSame(['Helvetica', 'Helvetica-Bold', 'Helvetica'], array_column($page['texts'], 'font'));

        $xs = array_column($page['texts'], 'x');
        $sorted = $xs;
        sort($sorted);
        $this->assertSame($sorted, $xs);
        $this->assertSame(count($xs), count(array_unique($xs)));
    }

    public function test_the_runs_of_a_heading_share_a_baseline(): void
    {
        $heading = Heading::make('Release ', 2);
        $heading->addRun(new TextRun('1.1.5', TextStyle::make()->setItalic()));

        $page = $this->firstPage($heading);

        $this->assertSame(['Release 1.1.5'], $this->pdfLines($page));
        $this->assertSame([20.0], array_values(array_unique(array_column($page['texts'], 'size'))));
        $this->assertSame(['Helvetica-Bold', 'Helvetica-BoldOblique'], array_column($page['texts'], 'font'));
    }

    public function test_markdown_emphasis_stays_in_the_sentence(): void
    {
        $document = DocumentManager::openString('The **quick** brown *fox* jumps.', 'md');
        $page = $this->pdfPages((new PdfRenderer())->render($document))[0];

        $this->assertSame(['The quick brown fox jumps.'], $this->pdfLines($page));
    }

    public function test_text_wraps_across_runs(): void
    {
        $runs = [];

        for ($i = 0; $i < 20; $i++) {
            $runs[] = "word$i in a sentence ";
            $runs[] = $this->bold("bold$i ");
        }

        $page  = $this->firstPage($this->paragraph($runs));
        $lines = $this->pdfLines($page);

        $this->assertGreaterThan(3, count($lines));
        $this->assertSame(
            trim(preg_replace('/ +/', ' ', implode('', array_map(static fn (int $i): string => "word$i in a sentence bold$i ", range(0, 19)))) ?? ''),
            implode(' ', $lines),
        );

        foreach ($page['texts'] as $text) {
            $this->assertLessThan(self::RIGHT_EDGE, $text['x'] + strlen(rtrim($text['text'])) * 4.5);
        }

        // Only the last line is short.
        foreach (array_slice($lines, 0, -1) as $line) {
            $this->assertGreaterThan(75, strlen($line));
        }
    }

    public function test_a_word_made_of_several_runs_is_not_split(): void
    {
        $filler = rtrim(str_repeat('filler ', 19));
        $page = $this->firstPage($this->paragraph([$filler . ' para', $this->bold('graph'), new TextRun('s', null, null, new Footnote('Note')), ' end']));

        $lines = $this->pdfLines($page);
        $this->assertSame($filler, $lines[0]);
        $this->assertSame('paragraphs[1] end', $lines[1]);
    }

    public function test_a_word_longer_than_a_line_is_cut_after_other_runs(): void
    {
        $url  = 'https://example.org/' . str_repeat('abcdefghij', 12);
        $page = $this->firstPage($this->paragraph(['See ', $this->bold($url), ' please.']));

        $lines = $this->pdfLines($page);
        $this->assertGreaterThan(1, count($lines));
        $this->assertSame("See$url please.", str_replace('See ', 'See', implode('', $lines)));

        foreach ($page['texts'] as $text) {
            $this->assertLessThan(self::RIGHT_EDGE, $text['x']);
        }
    }

    public function test_a_line_with_a_bigger_font_does_not_run_into_the_one_above(): void
    {
        $filler = rtrim(str_repeat('filler ', 19));
        $page = $this->firstPage($this->paragraph([
            $filler . ' ',
            new TextRun('Huge', TextStyle::make()->setFontSize(40.0)),
            ' tail',
        ]));

        $ys = array_values(array_unique(array_column($page['texts'], 'y')));
        $this->assertCount(2, $ys);
        $this->assertGreaterThanOrEqual(40.0 * 0.718, $ys[0] - $ys[1]);
    }

    public function test_links_and_letter_spacing_keep_their_place_in_the_line(): void
    {
        $page = $this->firstPage($this->paragraph([
            'Read ',
            new TextRun('the docs', null, TextLink::make('https://example.org/docs')),
            ' or ',
            new TextRun('spaced', TextStyle::make()->setLetterSpacing(2.0)),
            ' text',
        ]));

        $this->assertSame(['Read the docs or spaced text'], $this->pdfLines($page));
        $this->assertCount(1, $page['links']);
        $link = $page['texts'][1];
        $this->assertSame('the docs', $link['text']);
        $this->assertEqualsWithDelta($link['x'], $page['links'][0]['x1'], 0.01);
        $this->assertLessThan($page['texts'][2]['x'] + 4.0, $page['links'][0]['x2']);
        $this->assertSame('https://example.org/docs', $page['links'][0]['uri']);
    }

    /* ---------------------------------------------------------------
     | Alignment and direction
     |--------------------------------------------------------------- */

    public function test_alignment_applies_to_the_whole_line(): void
    {
        $page = $this->firstPage(
            $this->paragraph(['Left ', $this->bold('bold')]),
            $this->paragraph(['Left ', $this->bold('bold')], ParagraphStyle::make()->setAlignment(Alignment::RIGHT)),
            $this->paragraph(['Left ', $this->bold('bold')], ParagraphStyle::make()->setAlignment(Alignment::CENTER)),
        );

        $x = array_column($page['texts'], 'x');
        // The gap between the two runs never changes, only where they start.
        $this->assertEqualsWithDelta($x[1] - $x[0], $x[3] - $x[2], 0.02);
        $this->assertEqualsWithDelta($x[1] - $x[0], $x[5] - $x[4], 0.02);
        $this->assertGreaterThan(500.0, $x[2]);
        $this->assertEqualsWithDelta(($x[0] + $x[2]) / 2, $x[4], 0.02);
    }

    public function test_justified_lines_of_several_runs_reach_the_right_edge(): void
    {
        $runs = [];

        for ($i = 0; $i < 12; $i++) {
            $runs[] = 'the quick brown fox jumps over ';
            $runs[] = new TextRun("dog$i", null, TextLink::make('https://example.org/' . $i));
            $runs[] = ' and ';
        }

        $page = $this->firstPage($this->paragraph($runs, ParagraphStyle::make()->setAlignment(Alignment::JUSTIFY)));

        $lineEnds = [];

        foreach ($page['links'] as $link) {
            $lineEnds[sprintf('%.2F', $link['y1'])] = $link['x2'];
        }

        // The words of a line are spread: with ragged lines, no text but the
        // first of a line would start further than in the unjustified version.
        $ragged = $this->firstPage($this->paragraph($runs));
        $this->assertSame($this->pdfLines($ragged), $this->pdfLines($page));
        $this->assertGreaterThan($ragged['links'][1]['x1'], $page['links'][1]['x1']);
        $this->assertGreaterThan(3, count($lineEnds));

        foreach ($lineEnds as $end) {
            $this->assertLessThanOrEqual(self::RIGHT_EDGE + 0.01, $end);
        }

        // The last line is not stretched.
        $this->assertEqualsWithDelta(end($ragged['links'])['x2'] ?? 0.0, end($page['links'])['x2'] ?? 1.0, 0.01);
    }

    public function test_the_runs_of_a_right_to_left_line_are_drawn_from_the_right(): void
    {
        $page = $this->firstPage($this->paragraph([
            'שלום ',
            $this->bold('עולם'),
            new TextRun(' PDF 1.4', TextStyle::make()->setItalic()),
        ]));

        $x = array_column($page['texts'], 'x', 'font');
        $this->assertGreaterThan($x['Helvetica-Bold'], $x['Helvetica']);
        $this->assertGreaterThan($x['Helvetica-Oblique'], $x['Helvetica-Bold']);
        // Latin words keep their own order.
        $this->assertStringContainsString('PDF 1.4', implode('', array_column($page['texts'], 'text')));
    }

    /* ---------------------------------------------------------------
     | Line breaks, tabs and indentation
     |--------------------------------------------------------------- */

    public function test_a_line_break_starts_a_new_line(): void
    {
        $page = $this->firstPage(
            $this->paragraph(["Dear customer,\nthank you."]),
            $this->paragraph(["One\r\n", $this->bold('two'), "\rthree", "\n"]),
        );

        $this->assertSame(['Dear customer,', 'thank you.', 'One', 'two', 'three'], $this->pdfLines($page));
        $this->assertSame([40.0], array_values(array_unique(array_column($page['texts'], 'x'))));
    }

    public function test_an_empty_line_takes_the_height_of_a_line(): void
    {
        $page = $this->firstPage($this->paragraph([$this->bold('One'), "\n\ntwo"]));

        $this->assertEqualsWithDelta(2 * 12.0 * 1.15, $page['texts'][0]['y'] - $page['texts'][1]['y'], 0.02);
    }

    public function test_code_keeps_its_indentation(): void
    {
        $page = $this->firstPage(CodeBlock::make("if x:\n    return 1\n\n\treturn 2"));

        $texts = array_values(array_filter($page['texts'], static fn (array $text): bool => trim($text['text']) !== ''));
        $this->assertSame(['if x:', '    return 1', '    return 2'], array_column($texts, 'text'));
        $this->assertSame(['Courier'], array_values(array_unique(array_column($texts, 'font'))));
        // The blank line is still there.
        $this->assertEqualsWithDelta(2 * ($texts[0]['y'] - $texts[1]['y']), $texts[1]['y'] - $texts[2]['y'], 0.02);
    }

    public function test_a_tab_is_drawn_as_spaces(): void
    {
        $page = $this->firstPage($this->paragraph(["a\tb"]), $this->paragraph(["\tindented"]));

        $this->assertSame(['a    b', '    indented'], array_column($page['texts'], 'text'));
    }

    public function test_one_leading_space_is_not_an_indentation(): void
    {
        $page = $this->firstPage($this->paragraph([' text ', $this->bold('bold')]));

        $this->assertSame('text ', $page['texts'][0]['text']);
        $this->assertSame(40.0, $page['texts'][0]['x']);
    }

    /* ---------------------------------------------------------------
     | Indents
     |--------------------------------------------------------------- */

    public function test_nested_list_items_wrap_inside_the_margin(): void
    {
        $text  = rtrim(str_repeat('some words of an item ', 12));
        $list  = ListBlock::make();
        $outer = ListItem::make($text);
        $inner = ListBlock::make();
        $deep  = ListBlock::make(ListBlock::STYLE_ORDERED);
        $deep->addItem(ListItem::make($text));
        $nested = ListItem::make($text);
        $nested->addList($deep);
        $inner->addItem($nested);
        $outer->addList($inner);
        $list->addItem($outer);

        $texts = $this->firstPage($list)['texts'];

        foreach ($texts as $text) {
            $this->assertLessThan(self::RIGHT_EDGE, $text['x'] + strlen(rtrim($text['text'])) * 5.2, $text['text']);
        }

        // Lines after the first are aligned with the text of the item.
        $this->assertSame(40.0, $texts[0]['x']);
        $this->assertGreaterThan(44.0, $texts[1]['x']);
        $this->assertLessThan(50.0, $texts[1]['x']);
    }

    public function test_list_items_keep_the_styles_of_their_runs(): void
    {
        $item = ListItem::make('Plain ');
        $item->addRun($this->bold('bold'));
        $list = ListBlock::make();
        $list->addItem($item);

        $page = $this->firstPage($list);

        $this->assertSame(['• Plain bold'], $this->pdfLines($page));
        $this->assertSame(['Helvetica', 'Helvetica-Bold'], array_column($page['texts'], 'font'));
    }

    /* ---------------------------------------------------------------
     | Text zones
     |--------------------------------------------------------------- */

    public function test_runs_of_a_text_zone_share_their_lines(): void
    {
        $zone = TextZone::at(100, 100, 200, 100)->setPadding(10);
        $zone->addParagraph($this->paragraph(['Zone with ', $this->bold('bold'), ' text']));

        $page = $this->firstPage($zone);

        $this->assertSame(['Zone with bold text'], $this->pdfLines($page));
        $this->assertSame(110.0, $page['texts'][0]['x']);
        $this->assertEqualsWithDelta(841.89 - 110 - 12, $page['texts'][0]['y'], 0.01);
    }

    public function test_a_text_zone_cuts_several_runs_with_an_ellipsis(): void
    {
        $zone = TextZone::at(100, 100, 120, 40)->setPadding(5)->setOverflow(TextZone::OVERFLOW_ELLIPSIS);
        $zone->addParagraph($this->paragraph(['Zone with ', $this->bold('bold'), ' text ' . str_repeat('and more ', 20)]));
        $zone->addParagraph($this->paragraph(['Never ', $this->bold('shown')]));

        $page  = $this->firstPage($zone);
        $lines = $this->pdfLines($page);

        $this->assertCount(2, $lines);
        $this->assertStringEndsWith('…', $lines[1]);

        foreach ($page['texts'] as $text) {
            $this->assertGreaterThanOrEqual(841.89 - 140, $text['y'], $text['text']);
        }
    }
}
