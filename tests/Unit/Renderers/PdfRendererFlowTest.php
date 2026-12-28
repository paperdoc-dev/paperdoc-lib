<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Blockquote, Bookmark, Document, Heading, HorizontalRule, Image, Paragraph, Section, Table, TableCell, TableOfContents, TableRow, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{PageSetup, ParagraphStyle};
use Paperdoc\Enum\{PageSize, VerticalAlignment};
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Where blocks land on the page: full-width blocks between columns, block
 * images, and the links, destinations and bookmarks that must follow the
 * text they belong to.
 */
class PdfRendererFlowTest extends TestCase
{
    use ReadsPdfLayout;

    private const PAGE_HEIGHT = 841.89;

    private function columns(Document $document, int $count = 2): Section
    {
        $section = Section::make('columns')->setPageSetup(
            PageSetup::fromSize(PageSize::A4)->setColumnCount($count)->setColumnGap(18.0),
        );
        $document->addSection($section);

        return $section;
    }

    private function png(int $width, int $height): string
    {
        $im = imagecreatetruecolor(max(1, $width), max(1, $height));
        $this->assertNotFalse($im);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /**
     * Named destinations and outline entries: [page number, y].
     *
     * @return array<string, array{int, float}>
     */
    private function destinations(string $pdf): array
    {
        preg_match('/\/Type \/Pages \/Kids \[([^\]]*)\]/', $pdf, $kids);
        preg_match_all('/(\d+) 0 R/', $kids[1] ?? '', $refs);
        $pages = array_flip($refs[1]);
        preg_match_all('/\/Title \((.*?)\).*?\/Dest \[(\d+) 0 R \/XYZ \S+ ([\d.]+)/s', $pdf, $m, PREG_SET_ORDER);
        $found = [];

        foreach ($m as [, $title, $page, $y]) {
            $found[$title] = [$pages[$page] + 1, (float) $y];
        }

        return $found;
    }

    /* ---------------------------------------------------------------
     | Columns
     |--------------------------------------------------------------- */

    public function test_a_table_starts_below_every_column(): void
    {
        $document = Document::make('pdf');
        $section  = $this->columns($document);
        $section->addText('Before the rule.');
        $section->addElement(new HorizontalRule());
        $section->addText(trim(str_repeat('Columnar flow text. ', 180)));
        $table = new Table();
        $table->setHeaders(['HEAD-A', 'HEAD-B']);
        $table->addRowFromArray(['CELL-1', 'CELL-2']);
        $section->addElement($table);
        $section->addText(trim(str_repeat('After the table. ', 180)));

        $after = 0;

        foreach ($this->pdfPages((new PdfRenderer())->render($document)) as $page) {
            foreach ($page['texts'] as $text) {
                foreach ($page['rects'] as $rect) {
                    if (str_contains($text['text'], 'flow') || str_contains($text['text'], 'After')) {
                        $this->assertFalse(
                            $text['y'] > $rect['y'] - 8.0 && $text['y'] < $rect['y'] + $rect['h'] + 2.0,
                            "\"{$text['text']}\" is drawn over the table",
                        );
                        $after++;
                    }
                }

                foreach ($page['lines'] as $rule) {
                    $this->assertFalse($text['y'] < $rule['y1'] && $text['y'] + 8.6 > $rule['y1'], $text['text']);
                }
            }
        }

        $this->assertGreaterThan(0, $after);
    }

    public function test_columns_go_on_below_a_full_width_block(): void
    {
        $document = Document::make('pdf');
        $section  = $this->columns($document);
        $section->addElement((new Table())->addRow((new TableRow())->addCell(new TableCell())));
        $section->addText(trim(str_repeat('Columnar flow text. ', 160)));

        $page   = $this->pdfPages((new PdfRenderer())->render($document))[0];
        $bottom = $page['rects'][0]['y'];
        $x      = array_unique(array_column($page['texts'], 'x'));

        $this->assertCount(2, $x);
        $tops = [];

        foreach ($page['texts'] as $text) {
            $this->assertLessThan($bottom, $text['y']);
            $tops[(string) $text['x']] = max($tops[(string) $text['x']] ?? 0.0, $text['y']);
        }

        $this->assertCount(1, array_unique($tops));
    }

    #[RequiresPhpExtension('gd')]
    public function test_an_image_that_fits_a_column_stays_in_it(): void
    {
        $document = Document::make('pdf');
        $section  = $this->columns($document);
        // Fills the first column and starts the second.
        $section->addText(implode("\n", array_fill(0, 60, 'line')));
        $section->addElement(Image::fromData($this->png(100, 50), 'image/png'));
        $section->addText('Next to nothing.');

        $page = $this->pdfPages((new PdfRenderer())->render($document))[0];

        $this->assertSame(306.64, $page['images'][0]['x']);
        $last = $page['texts'][count($page['texts']) - 1];
        $this->assertSame([306.64, 'Next to nothing.'], [$last['x'], $last['text']]);
        $this->assertLessThan($page['images'][0]['y'], $last['y']);
    }

    public function test_a_table_of_contents_is_indented_inside_its_column(): void
    {
        $document = Document::make('pdf');
        $section  = $this->columns($document);
        $section->addText(implode("\n", array_fill(0, 60, 'line')));
        $section->addElement(new TableOfContents());
        $long = trim(str_repeat('a heading of many words ', 6));
        $section->addElement(Heading::make('One', 1));
        $section->addElement(Heading::make($long, 3));

        $texts = array_values(array_filter(
            $this->pdfPages((new PdfRenderer())->render($document))[0]['texts'],
            static fn (array $t): bool => $t['size'] === 11.0,
        ));

        $this->assertGreaterThan(2, count($texts));

        foreach ($texts as $text) {
            $this->assertSame(306.64 + 28.0, $text['x']);
            $this->assertLessThan(555.28, $text['x'] + strlen(trim($text['text'])) * 4.8);
        }
    }

    /* ---------------------------------------------------------------
     | Images
     |--------------------------------------------------------------- */

    #[RequiresPhpExtension('gd')]
    public function test_missing_dimensions_come_from_the_picture(): void
    {
        $bytes    = $this->png(100, 400);
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addElement(Image::fromData($bytes, 'image/png'));
        $section->addElement(Image::fromData($bytes, 'image/png', 50));
        $section->addElement(Image::fromData($bytes, 'image/png', 0, 100));
        $section->addElement(Image::fromData($bytes, 'image/png', 60, 30));

        $sizes = [];

        foreach ($this->pdfPages((new PdfRenderer())->render($document)) as $page) {
            foreach ($page['images'] as $image) {
                $sizes[] = [$image['w'], $image['h']];
            }
        }

        $this->assertSame([[100.0, 400.0], [50.0, 200.0], [25.0, 100.0], [60.0, 30.0]], $sizes);
    }

    #[RequiresPhpExtension('gd')]
    public function test_an_image_is_scaled_to_fit_between_the_margins(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addElement(Image::fromData($this->png(300, 1200), 'image/png'));
        $section->addElement(Image::fromData($this->png(1600, 400), 'image/png'));

        $pages = $this->pdfPages((new PdfRenderer())->render($document));

        $this->assertCount(2, $pages);
        $tall = $pages[0]['images'][0];
        $this->assertEqualsWithDelta(40.0, $tall['y'], 0.02);
        $this->assertEqualsWithDelta(self::PAGE_HEIGHT - 80.0, $tall['h'], 0.02);
        $this->assertEqualsWithDelta(0.25, $tall['w'] / $tall['h'], 0.001);
        $this->assertEqualsWithDelta(515.28, $pages[1]['images'][0]['w'], 0.02);
        $this->assertEqualsWithDelta(515.28 / 4, $pages[1]['images'][0]['h'], 0.02);
    }

    public function test_a_picture_that_cannot_be_embedded_leaves_its_alternative_text(): void
    {
        $render = function (?Image $image): array {
            $document = Document::make('pdf');
            $section  = $document->openSection();
            $section->addText('Before.');

            if ($image !== null) {
                $section->addElement($image);
            }

            $section->addText('After.');

            return $this->pdfPages((new PdfRenderer())->render($document))[0]['texts'];
        };

        $svg  = Image::fromData('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml', 200, 300, 'A drawing');
        $none = Image::fromData('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml', 200, 300);
        // Says it is a PNG, and is not.
        $broken = Image::fromData("\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x0a\0\0\0\x0a\x08\x02\0\0\0junk", 'image/png', 200, 300, 'A photo');

        $this->assertSame(['Before.', 'A drawing', 'After.'], array_column($render($svg), 'text'));
        $this->assertSame(['Before.', 'A photo', 'After.'], array_column($render($broken), 'text'));
        $this->assertSame('Helvetica-Oblique', $render($svg)[1]['font']);
        $this->assertSame($render(null), $render($none));
    }

    /* ---------------------------------------------------------------
     | Links, destinations and bookmarks
     |--------------------------------------------------------------- */

    public function test_links_and_bookmarks_move_with_a_centred_section(): void
    {
        $document = Document::make('pdf');
        $section  = Section::make('cover')->setVerticalAlignment(VerticalAlignment::CENTER);
        $section->addElement(Heading::make('Cover', 1));
        $section->addText('Open', null, TextLink::make('https://example.org/'));
        $document->addSection($section);

        $pdf  = (new PdfRenderer())->render($document);
        $page = $this->pdfPages($pdf)[0];
        preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', $pdf, $streams);
        $content = implode("\n", array_map(static fn (string $s): string => (string) @gzuncompress($s), $streams[1]));
        $this->assertMatchesRegularExpression('/^1 0 0 1 0 -[\d.]+ cm$/m', $content);
        $dy = preg_match('/^1 0 0 1 0 (-[\d.]+) cm$/m', $content, $cm) === 1 ? (float) $cm[1] : 0.0;

        [$heading, $link] = $page['texts'];
        $this->assertLessThan($link['y'] + $dy, $page['links'][0]['y1']);
        $this->assertGreaterThan($link['y'] + $dy, $page['links'][0]['y2']);
        $this->assertLessThan(20.0, $page['links'][0]['y2'] - $page['links'][0]['y1']);
        [, $y] = $this->destinations($pdf)['Cover'];
        $this->assertGreaterThan($heading['y'] + $dy, $y);
        $this->assertLessThan($heading['y'] + $dy + 60.0, $y);
    }

    public function test_a_heading_pushed_to_the_next_page_is_bookmarked_there(): void
    {
        for ($lines = 45; $lines <= 58; $lines++) {
            $document = Document::make('pdf');
            $section  = $document->openSection();
            $section->addElement(Bookmark::make('start'));
            $section->addText(implode("\n", array_fill(0, $lines, 'line')));
            $section->addElement(Heading::make('Chapter', 1));
            $section->addHeading('Section', 2);

            $pdf = (new PdfRenderer())->render($document);

            foreach ($this->pdfPages($pdf) as $number => $page) {
                foreach ($page['texts'] as $text) {
                    if ($text['text'] !== 'line') {
                        $this->assertArrayHasKey($text['text'], $this->destinations($pdf));
                        [$target, $y] = $this->destinations($pdf)[$text['text']];
                        $this->assertSame($number + 1, $target, "$lines lines, {$text['text']}");
                        $this->assertGreaterThan($text['y'], $y);
                    }
                }
            }
        }
    }

    public function test_heading_paragraphs_are_in_the_outline(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addHeading('Introduction', 1);
        $section->addText('Text.');
        $section->addHeading('Details', 2);
        $section->addHeading(' ', 2);
        $quote = new Blockquote();
        $quote->addElement((new Paragraph(ParagraphStyle::make()->setHeadingLevel(3)))->addRun(new TextRun('Quoted')));
        $section->addElement($quote);

        $pdf = (new PdfRenderer())->render($document);

        $this->assertStringContainsString('/Outlines', $pdf);
        $this->assertSame(['Introduction', 'Details', 'Quoted'], array_keys($this->destinations($pdf)));
    }

    public function test_a_table_of_contents_links_to_heading_paragraphs(): void
    {
        $document = Document::make('pdf');
        $section  = $document->openSection();
        $section->addElement(new TableOfContents());
        $section->addPageBreak();
        $section->addHeading('Introduction', 1);
        $section->addText('Text.');

        $pdf   = (new PdfRenderer())->render($document);
        $pages = $this->pdfPages($pdf);

        $this->assertContains('Introduction', array_column($pages[0]['texts'], 'text'));
        preg_match('/\/Kids \[(\d+) 0 R (\d+) 0 R\]/', $pdf, $kids);
        $this->assertMatchesRegularExpression(
            sprintf('/\/Subtype \/Link[^\n]*\/Dest \[%s 0 R \/XYZ/', $kids[2] ?? '-'),
            $pdf,
        );
    }

    /* ---------------------------------------------------------------
     | Locale
     |--------------------------------------------------------------- */

    public function test_numbers_do_not_depend_on_the_locale(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Renderers/PdfRenderer.php');

        // %f and %.2f write a decimal comma under some locales, which is not
        // a number in a content stream. Read from the source, since such a
        // locale may not be installed where the tests run.
        $this->assertDoesNotMatchRegularExpression('/%[\d.]*[fge]/', $source);
    }
}
