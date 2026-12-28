<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Document, Footnote, PageBreak, Paragraph, Section, Table, TextRun, TextZone};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{PageSetup, RunningElement, TextStyle};
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\{InflatesPdfStreams, ReadsPdfLayout};
use PHPUnit\Framework\TestCase;

/**
 * Text zones: placed regardless of the text of the page, they still share
 * its footnotes, and keep the look they were given.
 */
class PdfRendererTextZoneTest extends TestCase
{
    use InflatesPdfStreams;
    use ReadsPdfLayout;

    private function zone(Paragraph $paragraph, float $height = 60.0): TextZone
    {
        return TextZone::at(400, 60, 150, $height)->addParagraph($paragraph);
    }

    private function noted(string $text, string $note): Paragraph
    {
        return (new Paragraph())->addRun(new TextRun($text, null, null, new Footnote($note)));
    }

    /**
     * @param  \Closure(Section): mixed $fill
     * @return list<list<string>> texts of each page
     */
    private function texts(\Closure $fill): array
    {
        $document = Document::make('pdf');
        $fill($document->openSection());

        return array_map(
            static fn (array $page): array => array_column($page['texts'], 'text'),
            $this->pdfPages((new PdfRenderer())->render($document)),
        );
    }

    /* ---------------------------------------------------------------
     | Footnotes
     |--------------------------------------------------------------- */

    public function test_a_note_is_not_printed_over_a_full_page(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => "Body line $i", range(1, 55)));

        $pages = $this->texts(function (Section $section) use ($body): void {
            $section->addText($body);
            $section->addElement($this->zone($this->noted('Side box', 'Note of the side box')));
        });

        $this->assertCount(2, $pages);
        $this->assertContains('Body line 55', $pages[0]);
        $this->assertContains('[1]', $pages[0]);
        $this->assertSame(['[1] Note of the side box'], $pages[1]);
    }

    public function test_a_note_stays_on_the_page_when_there_is_room(): void
    {
        $pages = $this->texts(function (Section $section): void {
            $section->addText('Body');
            $section->addElement($this->zone($this->noted('Side box', 'Note of the side box')));
        });

        $this->assertSame([['Body', 'Side box', '[1]', '[1] Note of the side box']], $pages);
    }

    public function test_a_postponed_note_shares_the_next_page(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => "Body line $i", range(1, 55)));

        $pages = $this->texts(function (Section $section) use ($body): void {
            $section->addText($body);
            $section->addElement($this->zone($this->noted('Side box', 'Note of the side box')));
            $section->addElement($this->noted('Next page', 'Note of the text'));
        });

        $this->assertCount(2, $pages);
        $this->assertSame(['Next page', '[2]', '[1] Note of the side box', '[2] Note of the text'], $pages[1]);

        // A page break that would leave nothing behind it.
        $pages = $this->texts(function (Section $section) use ($body): void {
            $section->addText($body);
            $section->addElement($this->zone($this->noted('Side box', 'Note of the side box')));
            $section->addElement(new PageBreak());
        });

        $this->assertSame(['[1] Note of the side box'], $pages[1] ?? null);
    }

    public function test_postponed_notes_are_all_printed(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => "Body line $i", range(1, 55)));
        $note = rtrim(str_repeat('some words of a long note ', 60));

        $document = Document::make('pdf')->setFooter(RunningElement::make('{page}/{pages}'));
        $section  = $document->openSection();
        $section->addText($body);

        for ($i = 1; $i <= 6; $i++) {
            $section->addElement($this->zone($this->noted("Box $i", "Note $i $note end $i")));
        }

        $pages = $this->pdfPages((new PdfRenderer())->render($document));
        $all   = implode("\n", array_merge(...array_map(
            static fn (array $page): array => array_column($page['texts'], 'text'),
            $pages,
        )));

        for ($i = 1; $i <= 6; $i++) {
            $this->assertStringContainsString("[$i] Note $i ", $all);
            $this->assertStringContainsString("end $i", $all);
        }

        $this->assertStringContainsString('1/' . count($pages), $all);
    }

    /**
     * A page only gives so much of its height to the notes: the first one
     * takes all of it here.
     */
    public function test_a_long_note_does_not_hide_the_next_one_of_the_zone(): void
    {
        $long      = rtrim(str_repeat('some words of a long note ', 100));
        $paragraph = $this->noted('One', $long)->addRun(new TextRun(' two', null, null, new Footnote('Short note')));

        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->setPageSetup(PageSetup::custom(300.0, 200.0)->setPadding(20.0));
        $section->addElement(TextZone::at(20, 20, 200, 40)->addParagraph($paragraph));

        $pages = $this->pdfPages((new PdfRenderer())->render($document));

        $this->assertCount(2, $pages);
        $this->assertContains('[2] Short note', array_column($pages[1]['texts'], 'text'));
    }

    /**
     * The notes a page opens with may leave no room for the row, the rule or
     * the line it was opened for.
     */
    public function test_what_follows_is_clear_of_the_postponed_notes(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => "Body line $i", range(1, 55)));
        $note = rtrim(str_repeat('some words of a long note ', 200));

        $table = new Table();
        $table->addRowFromArray([implode("\n", array_map(static fn (int $i): string => "Cell line $i", range(1, 30)))]);

        $text = (new Paragraph())
            ->addRun(new TextRun('Text ', TextStyle::make()->setBold()))
            ->addRun(new TextRun(rtrim(str_repeat("line\n", 30))));

        foreach ([$table, $text] as $next) {
            $document = Document::make('pdf');
            $section  = $document->openSection();
            $section->addText($body);
            $section->addElement($this->zone($this->noted('Side box', $note)));
            $section->addElement($next);

            $pages = $this->pdfPages((new PdfRenderer())->render($document));
            $notes = 0;

            foreach ($pages as $page) {
                $separator = $page['lines'][0]['y1'] ?? 0.0;

                foreach ($page['texts'] as $drawn) {
                    $isNote = $drawn['size'] === 9.0 && $drawn['y'] < $separator;
                    $notes += $isNote ? 1 : 0;
                    $this->assertTrue($isNote || $drawn['y'] > $separator + 2.0, $drawn['text']);
                }
            }

            $this->assertGreaterThan(30, $notes);
        }
    }

    public function test_the_notes_of_the_text_cut_off_take_no_number(): void
    {
        $cut = (new Paragraph())
            ->addRun(new TextRun("one\ntwo\nthree "))
            ->addRun(new TextRun('cut', null, null, new Footnote('Never printed')));

        foreach ([TextZone::OVERFLOW_CLIP, TextZone::OVERFLOW_ELLIPSIS] as $overflow) {
            $pages = $this->texts(function (Section $section) use ($cut, $overflow): void {
                $section->addElement($this->zone($cut, 34.0)->setPadding(0)->setOverflow($overflow));
                $section->addElement($this->noted('Body', 'Note of the text'));
            });

            $this->assertCount(1, $pages);
            $this->assertSame(['Body', '[1]', '[1] Note of the text'], array_slice($pages[0], -3), $overflow);
        }
    }

    /* ---------------------------------------------------------------
     | Links
     |--------------------------------------------------------------- */

    /**
     * The button of a cover is not turned into underlined blue text.
     */
    public function test_a_link_keeps_the_style_of_its_run(): void
    {
        $link = TextLink::make('https://example.org');
        $bold = TextStyle::make()->setBold();

        foreach ([[new TextRun('Click me', null, $link)], [new TextRun('Click ', null, $link), new TextRun('me', $bold, $link)]] as $runs) {
            $paragraph = new Paragraph();

            foreach ($runs as $run) {
                $paragraph->addRun($run);
            }

            $document = Document::make('pdf');
            $document->openSection()->addElement($this->zone($paragraph));

            $pdf  = (new PdfRenderer())->render($document);
            $page = $this->pdfPages($pdf)[0];

            $this->assertCount(count($runs), $page['links']);
            $this->assertSame([], $page['lines']);
            $this->assertStringNotContainsString('0.02 0.39 0.76', $this->inflatePdf($pdf));
        }
    }
}
