<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Document, Footnote, ListBlock, ListItem, Paragraph, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Long documents: what the layout holds in memory does not grow with every
 * word or every cell, nor its duration faster than the content.
 */
class PdfRendererLongContentTest extends TestCase
{
    use ReadsPdfLayout;

    private static function words(int $bytes): string
    {
        return str_repeat('lorem ipsum dolor ', intdiv($bytes, 18));
    }

    private static function tableOf(string ...$cells): Table
    {
        $table = new Table();
        $table->addRowFromArray(array_values($cells));

        return $table;
    }

    /**
     * Elements, with the memory their layout may take beyond their own. One
     * array per word or per cell takes several times more.
     *
     * @return array<string, array{\Closure(): (Paragraph|ListBlock|Table), int}>
     */
    public static function longElements(): array
    {
        return [
            'paragraph of two runs' => [
                static fn (): Paragraph => (new Paragraph())
                    ->addRun(new TextRun('Bold ', TextStyle::make()->setBold()))
                    ->addRun(new TextRun(self::words(300_000))),
                8_000_000,
            ],
            'list item' => [
                static fn (): ListBlock => ListBlock::make()->addItem(ListItem::make(self::words(300_000))),
                8_000_000,
            ],
            'cell' => [
                static fn (): Table => self::tableOf(self::words(300_000), 'b'),
                20_000_000,
            ],
            'many cells' => [
                static function (): Table {
                    $table = new Table();

                    for ($i = 0; $i < 4_000; $i++) {
                        $table->addRowFromArray(array_fill(0, 8, "v$i"));
                    }

                    return $table;
                },
                8_000_000,
            ],
            'many rows under one rowspan' => [
                static function (): Table {
                    $table = new Table();

                    for ($i = 0; $i < 4_000; $i++) {
                        $row = new TableRow();

                        if ($i === 0) {
                            $row->addCell((new TableCell())->setRowspan(4_000));
                        }

                        $table->addRow($row->addCell((new TableCell())->addElement((new Paragraph())->addRun(new TextRun("v$i")))));
                    }

                    return $table;
                },
                8_000_000,
            ],
        ];
    }

    /**
     * @param \Closure(): (Paragraph|ListBlock|Table) $element
     */
    #[DataProvider('longElements')]
    public function test_the_layout_is_not_held_in_memory(\Closure $element, int $limit): void
    {
        $document = Document::make('pdf');
        $document->openSection()->addElement($element());

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf    = (new PdfRenderer())->render($document);

        $this->assertLessThan($limit, memory_get_peak_usage() - $before);
        $this->assertGreaterThan(50, substr_count($pdf, '/Type /Page '));
    }

    public function test_the_time_a_tall_cell_takes_grows_with_its_text(): void
    {
        // CPU time: other programs do not count.
        $clock = static function (): float {
            $usage = getrusage();
            [$seconds, $micros] = [$usage['ru_utime.tv_sec'] ?? null, $usage['ru_utime.tv_usec'] ?? null];

            return is_int($seconds) && is_int($micros) ? $seconds + $micros / 1e6 : hrtime(true) / 1e9;
        };

        $duration = static function (int $bytes) use ($clock): float {
            $document = Document::make('pdf');
            $document->openSection()->addElement(self::tableOf(self::words($bytes)));

            $start = $clock();
            (new PdfRenderer())->render($document);

            return $clock() - $start;
        };

        $duration(20_000);
        $short = max($duration(150_000), $duration(150_000));

        // Eight times the text. Reading what is left on every page took 20
        // times longer or more.
        $this->assertLessThan(15 * $short, $duration(1_200_000));
    }

    /**
     * A page of a tall cell keeps room for the notes of its own lines only.
     */
    public function test_the_notes_of_the_next_pages_take_no_room(): void
    {
        $cell = new TableCell();

        for ($i = 1; $i <= 300; $i++) {
            $note = $i > 100 ? new Footnote("Note of line $i") : null;
            $cell->addElement((new Paragraph())->addRun(new TextRun("Line $i", null, null, $note)));
        }

        $document = Document::make('pdf');
        $document->openSection()->addElement((new Table())->addRow((new TableRow())->addCell($cell)));

        $pages   = $this->pdfPages((new PdfRenderer())->render($document));
        $markers = [];

        $this->assertCount(54, $pages[0]['texts']);

        foreach ($pages as $page) {
            $onPage = [];

            foreach ($page['texts'] as $text) {
                if (preg_match('/^\[(\d+)\]$/', $text['text'], $m) === 1) {
                    $onPage[]  = "[$m[1]] Note of line " . ((int) $m[1] + 100);
                    $markers[] = (int) $m[1];
                }
            }

            foreach ($onPage as $note) {
                $this->assertContains($note, array_column($page['texts'], 'text'));
            }
        }

        $this->assertSame(range(1, 200), $markers);
    }
}
