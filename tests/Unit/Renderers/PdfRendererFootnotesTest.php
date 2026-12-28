<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Blockquote, Document, Footnote, Heading, ListBlock, ListItem, Paragraph, Section, TextRun};
use Paperdoc\Document\Style\{PageSetup, ParagraphStyle, TextStyle};
use Paperdoc\Enum\PageSize;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\TestCase;

/**
 * Footnotes: whatever the text around them, a note is printed at the
 * bottom of the column that refers to it, clear of the body.
 */
class PdfRendererFootnotesTest extends TestCase
{
    use ReadsPdfLayout;

    private function noted(string $before, string $note, string $after = ''): Paragraph
    {
        return (new Paragraph())->addRun(new TextRun($before, null, null, new Footnote($note)))->addRun(new TextRun($after));
    }

    /**
     * Checks every page and returns them: a marker and its note are on the
     * same page, and no text of the body reaches the separator above the
     * notes of its column.
     *
     * @return list<array{
     *     texts: list<array{x: float, y: float, font: string, size: float, text: string}>,
     *     rects: list<array{x: float, y: float, w: float, h: float}>,
     *     images: list<array{x: float, y: float, w: float, h: float}>,
     *     lines: list<array{x1: float, y1: float, x2: float, y2: float}>,
     *     links: list<array{x1: float, y1: float, x2: float, y2: float, uri: string}>
     * }>
     */
    private function assertNotesAreClear(Document $document, string $case = ''): array
    {
        $pages = $this->pdfPages((new PdfRenderer())->render($document));

        foreach ($pages as $page) {
            $markers = [];
            $notes   = [];

            foreach ($page['texts'] as $text) {
                if (preg_match('/^\[\d+\]$/', $text['text']) === 1 && $text['y'] > 0) {
                    $markers[] = $text['text'];
                } elseif (preg_match('/^(\[\d+\]) /', $text['text'], $m) === 1) {
                    $notes[] = $m[1];
                }

                $this->assertGreaterThanOrEqual(39.0, $text['y'], "$case: {$text['text']}");
            }

            sort($markers);
            sort($notes);
            $this->assertSame($markers, $notes, $case);

            foreach ($page['lines'] as $separator) {
                foreach ($page['texts'] as $text) {
                    $isBody = $text['size'] > 9.0;

                    if ($isBody && $text['x'] >= $separator['x1'] - 0.01 && $text['x'] < $separator['x1'] + 200) {
                        $this->assertGreaterThan($separator['y1'] + 2.0, $text['y'], "$case: {$text['text']}");
                    }
                }
            }
        }

        return $pages;
    }

    public function test_the_note_never_meets_the_text_at_the_end_of_a_page(): void
    {
        for ($lines = 40; $lines <= 60; $lines++) {
            $document = Document::make('pdf');
            $section  = $document->openSection();
            $section->addText(implode("\n", array_fill(0, $lines, 'body text')));
            $section->addElement($this->noted('A claim', 'The proof.', ' that ends the page.'));
            $section->addText('More text after it.');

            $this->assertNotesAreClear($document, "$lines lines");
        }
    }

    public function test_the_lines_after_the_reference_make_room_for_the_note(): void
    {
        for ($lines = 30; $lines <= 52; $lines += 2) {
            $document = Document::make('pdf');
            $document->openSection()->addElement(
                $this->noted('A claim', 'The proof.', str_repeat("\nmore text", $lines)),
            );

            $this->assertNotesAreClear($document, "$lines lines");
        }
    }

    public function test_a_long_note_takes_several_lines(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addElement($this->noted('A claim', trim(str_repeat('a long explanation ', 25)), ' in the text.'));
        $section->addElement($this->noted('Another', "Short,\nover two lines."));
        $section->addText(implode("\n", array_fill(0, 60, 'body text')));

        $pages = $this->assertNotesAreClear($document);
        $notes = array_filter($pages[0]['texts'], static fn (array $t): bool => $t['size'] === 9.0 && $t['y'] < 200);

        $this->assertGreaterThan(4, count($notes));
        $this->assertSame(
            '[1] ' . trim(str_repeat('a long explanation ', 25)) . ' [2] Short, over two lines.',
            implode(' ', array_column(array_filter($notes, static fn (array $t): bool => preg_match('/^\[\d+\]$/', $t['text']) !== 1), 'text')),
        );
        // Not one on top of another.
        $ys = array_column($notes, 'y');
        $this->assertSame(count($ys), count(array_unique($ys)));
    }

    public function test_notes_that_do_not_fit_move_their_line_to_the_next_page(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();

        for ($i = 0; $i < 12; $i++) {
            $section->addElement($this->noted("Claim $i", trim(str_repeat('a very long explanation ', 60))));
        }

        $pages = $this->assertNotesAreClear($document);
        $this->assertGreaterThan(1, count($pages));
        $all = implode(' ', array_map(static fn (array $page): string => implode(' ', array_column($page['texts'], 'text')), $pages));
        $this->assertSame(12 * 60, substr_count($all, 'very'));
    }

    public function test_a_note_belongs_to_its_column(): void
    {
        $document = Document::make('pdf');
        $section  = Section::make('columns')->setPageSetup(PageSetup::fromSize(PageSize::A4)->setColumnCount(2)->setColumnGap(18.0));
        $document->addSection($section);

        for ($i = 0; $i < 16; $i++) {
            $section->addElement($this->noted("Claim $i", 'An explanation long enough to be wrapped in a column of this width.'));
            $section->addText(trim(str_repeat('Text of the column. ', 20)));
        }

        $pages = $this->assertNotesAreClear($document);
        $separators = array_column($pages[0]['lines'], 'x1');
        sort($separators);
        $this->assertSame([40.0, 306.64], $separators);
    }

    public function test_a_note_is_kept_wherever_its_run_is(): void
    {
        $noted = static fn (string $text): TextRun => new TextRun($text, null, null, new Footnote("Note of the $text."));

        $heading = Heading::make('A ', 2);
        $heading->addRun($noted('heading'));
        $item = ListItem::make('A ');
        $item->addRun($noted('list item'));
        $quote = new Blockquote();
        $quote->addElement((new Paragraph())->addRun($noted('quotation')));

        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addElement($heading);
        $section->addElement(ListBlock::make()->addItem($item));
        $section->addElement($quote);
        $section->addElement((new Paragraph(ParagraphStyle::make()->setHeadingLevel(3)))->addRun($noted('heading paragraph')));

        $page  = $this->assertNotesAreClear($document)[0];
        $texts = array_column($page['texts'], 'text');

        foreach (['heading', 'list item', 'quotation', 'heading paragraph'] as $i => $where) {
            $this->assertContains(sprintf('[%d] Note of the %s.', $i + 1, $where), $texts);
        }
    }

    public function test_the_first_note_of_a_page_is_where_it_always_was(): void
    {
        $document = Document::make('pdf');
        $document->openSection()->addElement($this->noted('A claim', 'The proof.'));

        $page = $this->assertNotesAreClear($document)[0];
        $note = array_values(array_filter($page['texts'], static fn (array $t): bool => $t['text'] === '[1] The proof.'))[0];

        $this->assertSame([40.0, 51.0, 9.0], [$note['x'], $note['y'], $note['size']]);
        $this->assertSame(70.0, $page['lines'][0]['y1']);
    }

    public function test_a_styled_run_does_not_style_the_marker(): void
    {
        $document = Document::make('pdf');
        $document->openSection()->addElement((new Paragraph())->addRun(
            new TextRun('Title', TextStyle::make()->setFontSize(28.0)->setBold(), null, new Footnote('Note')),
        ));

        $marker = $this->assertNotesAreClear($document)[0]['texts'][1];

        $this->assertSame(['[1]', 'Helvetica', 9.0], [$marker['text'], $marker['font'], $marker['size']]);
    }
}
