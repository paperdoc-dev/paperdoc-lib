<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Pdf\PdfEngine;
use PHPUnit\Framework\TestCase;

class PdfEnginePageTest extends TestCase
{
    /* -------------------------------------------------------------
     | At least one page
     |------------------------------------------------------------- */

    public function test_a_document_without_content_has_one_blank_page(): void
    {
        $engine = new PdfEngine(300, 400);
        $engine->newPage();

        $pdf = $engine->output();

        $this->assertMatchesRegularExpression('/\/Kids \[\d+ 0 R\] \/Count 1 /', $pdf);
        $this->assertStringContainsString('/MediaBox [0 0 300.00 400.00]', $pdf);
        $this->assertSame('', trim(PdfEngineFixtures::pageContent($pdf)));
        $this->assertStringContainsString('/Count 1 ', $engine->output(), 'a second output() adds no page');
    }

    public function test_a_bookmark_in_a_document_without_content_has_a_target(): void
    {
        $engine = new PdfEngine();
        $engine->addOutlineEntry(1, 'Chapter');

        $objects = PdfEngineFixtures::objects($engine->output());
        $page = PdfEngineFixtures::find($objects, '/^<< \/Type \/Page /');
        $entry = $objects[PdfEngineFixtures::find($objects, '/\/Title /')];

        $this->assertStringContainsString("/Dest [{$page} 0 R ", $entry);
    }

    public function test_no_blank_page_is_added_to_a_document_with_content(): void
    {
        $engine = new PdfEngine();
        $engine->writeText('body');
        $engine->newPage();

        $this->assertStringContainsString('/Count 1 ', $engine->output());
    }

    /**
     * The blank page only makes that one file readable: the document
     * itself still has nothing on its first page.
     */
    public function test_the_blank_page_is_not_left_in_front_of_later_content(): void
    {
        $engine = new PdfEngine();
        $empty = $engine->output();

        $this->assertSame(1, $engine->getCurrentPageNumber());

        $engine->addOutlineEntry(1, 'Chapter');
        $engine->writeText('body');
        $pdf = $engine->output();

        $untouched = new PdfEngine();
        $untouched->addOutlineEntry(1, 'Chapter');
        $untouched->writeText('body');

        $this->assertStringContainsString('/Count 1 ', $empty);
        $this->assertMatchesRegularExpression('/\/Type \/Pages \/Kids \[\d+ 0 R\] \/Count 1 /', $pdf);
        $this->assertSame($this->withoutDates($untouched->output()), $this->withoutDates($pdf));
    }

    /**
     * An embedded font keeps its object numbers from one output to the
     * next, even when its first use drew nothing.
     */
    public function test_the_objects_of_a_font_survive_an_output_without_content(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'paperdoc_font_');
        file_put_contents($file, PdfEngineFixtures::fontFor('body'));

        try {
            $engine = new PdfEngine();
            $engine->registerTrueTypeFont('Body', $file);
            $engine->writeWrappedTextAt('body', 'Body', 12, 0, 0, 100, maxHeight: 0.0);
            $this->assertStringContainsString('/Count 1 ', $engine->output());

            $engine->writeText('body', 'Body');
            $engine->drawImageData(PdfEngineFixtures::jpeg(PdfEngineFixtures::JPEG_RGB), 0, 0, 10, 10);
            $objects = PdfEngineFixtures::objects($engine->output());
        } finally {
            unlink($file);
        }

        foreach (['Type0', 'CIDFontType2', 'Image'] as $subtype) {
            $this->assertCount(1, array_filter(
                $objects,
                static fn (string $object): bool => str_contains(PdfEngineFixtures::dictionary($object), "/Subtype /{$subtype} "),
            ), $subtype);
        }

        $this->assertStringContainsString('/FontFile2 ', implode($objects));
    }

    /* -------------------------------------------------------------
     | save()
     |------------------------------------------------------------- */

    public function test_save_writes_the_file(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'paperdoc_save_');

        try {
            $engine = new PdfEngine();
            $engine->writeText('body');
            $engine->save($file);
            $this->assertStringStartsWith('%PDF-1.4', (string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function test_save_reports_a_file_that_cannot_be_written(): void
    {
        $engine = new PdfEngine();
        $engine->writeText('body');

        foreach ([sys_get_temp_dir(), __FILE__ . '/file.pdf'] as $target) {
            try {
                $engine->save($target);
                $this->fail("save() returned normally for {$target}");
            } catch (RendererException $e) {
                $this->assertStringContainsString($target, $e->getMessage());
            }
        }
    }

    /* -------------------------------------------------------------
     | Translating a part of the page
     |------------------------------------------------------------- */

    public function test_links_anchors_and_bookmarks_follow_the_content_they_belong_to(): void
    {
        $engine = new PdfEngine();
        $this->linkedText($engine, 'https://before.example/', 'before', 700.0);
        $engine->registerAnchor('again', 650.0);

        $mark = $engine->getMarkState();
        $this->linkedText($engine, 'https://after.example/', 'after', 600.0);
        $engine->registerAnchor('again', 600.0);
        $engine->beginLink(null, 'again');
        $engine->writeWrappedTextAt('jump', 'Helvetica', 10, 40, 200, 100);
        $engine->endLink();

        $before = $this->positions($engine);
        $engine->translateSince($mark, -250.0);
        $after = $this->positions($engine);

        $this->assertSame($before['https://before.example/'], $after['https://before.example/']);
        $this->assertSame(700.0, $after['before']);
        $this->assertEqualsWithDelta($before['https://after.example/'] - 250.0, $after['https://after.example/'], 0.011);
        $this->assertSame(350.0, $after['after']);
        $this->assertSame(350.0, $after['jump target'], 'an anchor registered again belongs to its last place');
    }

    public function test_a_mark_does_nothing_on_another_page(): void
    {
        $engine = new PdfEngine();
        $mark = $engine->getMarkState();
        $this->linkedText($engine, 'https://one.example/', 'one', 700.0);
        $engine->newPage();
        $this->linkedText($engine, 'https://two.example/', 'two', 600.0);

        $before = $this->positions($engine);
        $engine->translateSince($mark, -100.0);

        $this->assertSame($before, $this->positions($engine));
    }

    /* -------------------------------------------------------------
     | Columns
     |------------------------------------------------------------- */

    public function test_a_full_width_block_starts_below_every_column(): void
    {
        $engine = new PdfEngine();
        $engine->setColumns(2);
        $engine->moveCursorY(-300.0);
        $lowest = $engine->getCursorY();
        $engine->advanceColumnOrPage();
        $engine->moveCursorY(-50.0);

        $engine->closeColumns();
        $this->assertSame($lowest, $engine->getCursorY());
        $this->assertSame($engine->getLeftMargin(), $engine->getColumnOriginX());

        // The block itself, then the columns start again under it.
        $engine->moveCursorY(-100.0);
        $engine->closeColumns();
        $engine->moveCursorY(-20.0);
        $engine->advanceColumnOrPage();
        $this->assertSame($lowest - 100.0, $engine->getCursorY());
        $this->assertGreaterThan($engine->getLeftMargin(), $engine->getColumnOriginX());
    }

    /**
     * The lowest column can be any of them, not only the last one left.
     */
    public function test_a_full_width_block_starts_below_the_first_of_three_columns(): void
    {
        foreach ([[300.0, 50.0, 120.0], [50.0, 300.0, 120.0], [50.0, 120.0, 300.0]] as $heights) {
            $engine = new PdfEngine();
            $engine->setColumns(3);
            $top = $engine->getCursorY();

            foreach ($heights as $column => $height) {
                if ($column > 0) {
                    $engine->advanceColumnOrPage();
                }

                $engine->moveCursorY(-$height);
            }

            $engine->closeColumns();

            $this->assertSame($top - 300.0, $engine->getCursorY());
        }
    }

    public function test_columns_of_a_former_page_do_not_count(): void
    {
        $engine = new PdfEngine();
        $engine->setColumns(2);
        $engine->moveCursorY(-500.0);
        $engine->advanceColumnOrPage();
        $engine->advanceColumnOrPage();
        $top = $engine->getCursorY();

        $engine->closeColumns();

        $this->assertSame($top, $engine->getCursorY());
    }

    public function test_closing_columns_does_nothing_in_a_single_column(): void
    {
        $engine = new PdfEngine();
        $engine->moveCursorY(-100.0);
        $y = $engine->getCursorY();

        $engine->closeColumns();

        $this->assertSame($y, $engine->getCursorY());
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    private function linkedText(PdfEngine $engine, string $uri, string $anchor, float $y): void
    {
        $engine->registerAnchor($anchor, $y);
        $engine->addOutlineEntry(1, $anchor, $y);
        $engine->beginLink($uri);
        $engine->writeWrappedTextAt('link', 'Helvetica', 10, 40, 842.0 - $y, 100);
        $engine->endLink();
    }

    /**
     * Bottom of the link rectangles by URI, target of the bookmarks by
     * title, and target of the internal link as "jump target".
     *
     * @return array<string, float>
     */
    private function positions(PdfEngine $engine): array
    {
        // output() ends the page; the engine under test goes on with it.
        $pdf = (clone $engine)->output();
        $positions = [];

        foreach (PdfEngineFixtures::objects($pdf) as $object) {
            if (preg_match('~/Rect \[\S+ (\S+) .*/URI \((.*?)\)~', $object, $m) === 1) {
                $positions[$m[2]] = (float) $m[1];
            } elseif (preg_match('~/Subtype /Link .*/XYZ null (\S+) null~', $object, $m) === 1) {
                $positions['jump target'] = (float) $m[1];
            } elseif (preg_match('~/Title \((.*?)\).*/XYZ null (\S+) null~', $object, $m) === 1) {
                $positions[$m[1]] = (float) $m[2];
            }
        }

        return $positions;
    }

    private function withoutDates(string $pdf): string
    {
        return (string) preg_replace('/\/(?:Creation|Mod)Date \([^)]*\)/', '', $pdf);
    }
}
