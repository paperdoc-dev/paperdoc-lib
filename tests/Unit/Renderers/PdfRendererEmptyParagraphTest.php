<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Document, Heading, Paragraph, Section, TextRun};
use Paperdoc\Document\Style\{PageSetup, ParagraphStyle};
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\TestCase;

/**
 * A paragraph without runs has no line at all, unlike one whose text is
 * empty.
 */
class PdfRendererEmptyParagraphTest extends TestCase
{
    use ReadsPdfLayout;

    /**
     * @return array<string, float>
     */
    private function baselines(Section $section): array
    {
        $document = Document::make('pdf');
        $document->addSection($section);
        $pages = $this->pdfPages((new PdfRenderer())->render($document));

        $this->assertCount(1, $pages);

        return array_column($pages[0]['texts'], 'y', 'text');
    }

    public function test_a_paragraph_without_runs_only_takes_its_spacing(): void
    {
        $distances = [];

        foreach (['no paragraph' => null, 'no runs' => [], 'empty text' => [new TextRun('')]] as $name => $runs) {
            $section = Section::make();
            $section->addText('above');

            if ($runs !== null) {
                $paragraph = new Paragraph(ParagraphStyle::make()->setSpaceBefore(10.0)->setSpaceAfter(0.0));
                array_map($paragraph->addRun(...), $runs);
                $section->addElement($paragraph);
            }

            $section->addText('below');

            $y                = $this->baselines($section);
            $distances[$name] = $y['above'] - $y['below'];
        }

        $this->assertGreaterThanOrEqual($distances['no paragraph'], $distances['no runs']);
        $this->assertGreaterThan($distances['no runs'], $distances['empty text']);
    }

    public function test_a_heading_without_runs_on_a_label(): void
    {
        $section = Section::make()->setPageSetup(PageSetup::custom(200.0, 60.0)->setPadding(10.0));
        $section->addElement(new Heading(1));
        $section->addText('Label');

        $this->assertSame(['Label'], array_keys($this->baselines($section)));
    }
}
