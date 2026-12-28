<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, PageBreak, Section, Table};
use Paperdoc\Document\Style\RunningElement;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\ReadsPdfLayout;

/**
 * The pages a document produces: how many, which ones are blank, and the
 * total the running elements announce.
 */
class PdfRendererPagesTest extends TestCase
{
    use ReadsPdfLayout;

    /**
     * @return list<list<string>> the lines of each page
     */
    private function linesPerPage(Document $document): array
    {
        return array_map(
            fn (array $page): array => $this->pdfLines($page),
            $this->pdfPages((new PdfRenderer())->render($document)),
        );
    }

    private function longText(): string
    {
        return str_repeat('Lorem ipsum dolor sit amet consectetur adipiscing elit. ', 260);
    }

    /* ---------------------------------------------------------------
     | Blank pages
     |--------------------------------------------------------------- */

    /**
     * @return iterable<string, array{\Closure(): Document}>
     */
    public static function documentsWithoutContent(): iterable
    {
        yield 'no section' => [static fn (): Document => Document::make('pdf')];
        yield 'an empty section' => [static fn (): Document => Document::make('pdf')->addSection(Section::make('s'))];
        yield 'an empty table' => [static function (): Document {
            $document = Document::make('pdf');
            $document->openSection()->addElement(new Table());

            return $document;
        }];
    }

    /**
     * @param \Closure(): Document $document
     */
    #[DataProvider('documentsWithoutContent')]
    public function test_a_document_without_content_has_one_blank_page(\Closure $document): void
    {
        $this->assertSame([[]], $this->linesPerPage($document()));
    }

    public function test_consecutive_page_breaks_leave_a_blank_page(): void
    {
        $document = Document::make('pdf');
        $section = $document->openSection();
        $section->addText('A');
        $section->addElement(new PageBreak());
        $section->addElement(new PageBreak());
        $section->addText('B');

        $this->assertSame([['A'], [], ['B']], $this->linesPerPage($document));
    }

    public function test_an_empty_section_keeps_its_page(): void
    {
        $document = Document::make('pdf');
        $document->openSection()->addText('A');
        $document->addSection(Section::make('empty'));
        $document->openSection()->addText('C');
        $document->addSection(Section::make('empty too'));

        $this->assertSame([['A'], [], ['C'], []], $this->linesPerPage($document));
    }

    public function test_a_trailing_page_break_does_not_add_a_page(): void
    {
        $document = Document::make('pdf');
        $section = $document->openSection();
        $section->addText('A');
        $section->addElement(new PageBreak());

        $this->assertSame([['A']], $this->linesPerPage($document));
    }

    /* ---------------------------------------------------------------
     | {pages}
     |--------------------------------------------------------------- */

    public function test_total_pages_counts_the_pages_text_overflows_onto(): void
    {
        $document = Document::make('pdf');
        $document->setFooter(RunningElement::make('Page {page} / {pages}'));
        $document->openSection()->addText($this->longText());

        $pages = $this->linesPerPage($document);

        $this->assertGreaterThanOrEqual(3, count($pages));

        foreach ($pages as $i => $lines) {
            $this->assertSame(sprintf('Page %d / %d', $i + 1, count($pages)), end($lines));
        }
    }

    public function test_total_pages_set_on_a_section_only(): void
    {
        $document = Document::make('pdf');
        $document->openSection()->addText($this->longText());
        $document->openSection()->setHeader(RunningElement::make('of {pages}'))->addText('Last.');

        $pages = $this->linesPerPage($document);

        $this->assertSame(['of ' . count($pages), 'Last.'], end($pages));
    }

    public function test_footnotes_are_numbered_once_when_the_layout_runs_twice(): void
    {
        $document = Document::make('pdf');
        $document->setFooter(RunningElement::make('{page}/{pages}'));
        $section = $document->openSection();
        $section->addText($this->longText());
        $section->addElement((new \Paperdoc\Document\Paragraph())->addRun(
            \Paperdoc\Document\TextRun::make('End', null, null, \Paperdoc\Document\Footnote::make('The note')),
        ));

        $pages = $this->linesPerPage($document);
        $text = implode("\n", array_merge(...$pages));

        $this->assertStringContainsString('[1] The note', $text);
        $this->assertStringNotContainsString('[2]', $text);
    }

    public function test_a_renderer_can_be_used_again(): void
    {
        $document = Document::make('pdf');
        $document->setFooter(RunningElement::make('{page}/{pages}'));
        $document->openSection()->addText($this->longText());
        $short = Document::make('pdf');
        $short->setFooter(RunningElement::make('{page}/{pages}'));
        $short->openSection()->addText('Short.');

        $renderer = new PdfRenderer();
        $renderer->render($document);

        $this->assertSame(['Short.', '1/1'], $this->pdfLines($this->pdfPages($renderer->render($short))[0]));
    }
}
