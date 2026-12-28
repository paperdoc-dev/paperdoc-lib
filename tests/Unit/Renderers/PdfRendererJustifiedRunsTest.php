<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Document\{Document, Footnote, Paragraph, TextRun};
use Paperdoc\Document\Style\{PageSetup, ParagraphStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\Pdf\PdfEngine;
use Paperdoc\Tests\Support\{InflatesPdfStreams, ReadsPdfLayout};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A justified paragraph looks the same whether it is one run, spread by the
 * engine, or several, spread by the renderer.
 */
class PdfRendererJustifiedRunsTest extends TestCase
{
    use InflatesPdfStreams;
    use ReadsPdfLayout;

    private const TEXT = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore '
        . 'et dolore magna aliqua. Ut enim ad minim veniam, quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea '
        . 'commodo consequat. Duis aute irure dolor in reprehenderit in voluptate velit esse cillum dolore eu fugiat nulla. ';

    private const MARGIN = 40.0;
    private const GAP = 18.0;

    /**
     * How far from the right edge of its column each line ends, letter and
     * word spacing included.
     *
     * @param  list<TextRun> $runs
     * @return array<string, float> by column and baseline
     */
    private function distances(array $runs, int $columns): array
    {
        $paragraph = new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::JUSTIFY));
        array_map($paragraph->addRun(...), $runs);

        $document = Document::make('pdf');
        $document->openSection()
            ->setPageSetup(PageSetup::custom(595.0, 842.0)->setPadding(self::MARGIN)->setColumnCount($columns)->setColumnGap(self::GAP))
            ->addElement($paragraph);

        $pdf    = (new PdfRenderer())->render($document);
        $texts  = $this->pdfPages($pdf)[0]['texts'];
        $engine = new PdfEngine();
        $width  = (595.0 - 2 * self::MARGIN - ($columns - 1) * self::GAP) / $columns;
        $ends   = [];

        preg_match_all('/BT\n.*? Tf\n(?:([\d.]+) Tw\n)?(?:([\d.]+) Tc\n)?[\d.]+ [\d.]+ Td\n/s', $this->inflatePdf($pdf), $spacing, PREG_SET_ORDER);
        $this->assertSameSize($texts, $spacing);

        foreach ($texts as $i => $text) {
            $shown  = rtrim($text['text']);
            $column = (int) floor(($text['x'] - self::MARGIN + 0.1) / ($width + self::GAP));
            $right  = self::MARGIN + $column * ($width + self::GAP) + $width;
            $end    = $text['x'] + (float) ($spacing[$i][1] ?? 0) * substr_count($shown, ' ')
                + $engine->measureTextWidth($shown, $text['font'], $text['size'], (float) ($spacing[$i][2] ?? 0));

            $key        = sprintf('%d %.2F', $column, $text['y']);
            $ends[$key] = min($ends[$key] ?? INF, $right - $end);
        }

        return $ends;
    }

    /**
     * @return array<string, array{int}>
     */
    public static function columnCounts(): array
    {
        return ['one column' => [1], 'two columns' => [2], 'three columns' => [3]];
    }

    #[DataProvider('columnCounts')]
    public function test_a_bold_word_does_not_make_the_paragraph_ragged(int $columns): void
    {
        $text    = str_repeat(self::TEXT, 3);
        $isFull  = static fn (float $distance): bool => abs($distance) < 0.6;
        $plain   = $this->distances([new TextRun($text)], $columns);
        $several = $this->distances([
            new TextRun('Lorem', TextStyle::make()->setBold()),
            new TextRun(substr($text, 5)),
        ], $columns);

        $this->assertGreaterThan(0.8 * count($plain), count(array_filter($plain, $isFull)));
        $this->assertSame(count(array_filter($plain, $isFull)), count(array_filter($several, $isFull)));
        $this->assertSame([], array_filter($several, static fn (float $distance): bool => $distance < -0.6));
    }

    /**
     * Underlined text has no space to widen: its letters are spaced, and
     * the line under them follows.
     */
    public function test_decorated_text_is_spread_with_its_underline(): void
    {
        $paragraph = (new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::JUSTIFY)))
            ->addRun(new TextRun(self::TEXT, TextStyle::make()->setUnderline(), null, new Footnote('note')));

        $document = Document::make('pdf');
        $document->openSection()->addElement($paragraph);

        $lines = $this->pdfPages((new PdfRenderer())->render($document))[0]['lines'];

        $this->assertGreaterThan(4, count($lines));

        foreach (array_slice($lines, 0, 3) as $line) {
            $this->assertEqualsWithDelta(595.28 - 40.0, $line['x2'], 0.6);
        }
    }
}
