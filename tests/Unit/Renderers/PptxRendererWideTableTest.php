<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Section, Table};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Tests\Support\InspectsPptxPackages;

/**
 * Tables with narrow columns, and content of a size out of all proportion:
 * the place given to a block has to stay one a reader can use, for the
 * block itself and for what follows it.
 */
class PptxRendererWideTableTest extends TestCase
{
    use InspectsPptxPackages;

    private const SLIDE_HEIGHT = 6858000;

    /**
     * @return iterable<string, array{int}>
     */
    public static function columnCounts(): iterable
    {
        // The default insets of a cell are as wide as a column from 45 on.
        foreach ([30, 44, 45, 60, 100] as $columns) {
            yield "{$columns} columns" => [$columns];
        }
    }

    #[DataProvider('columnCounts')]
    public function test_a_table_with_many_columns_stays_on_the_slide_with_its_neighbours(int $columns): void
    {
        $table = new Table();
        $table->addRowFromArray(array_map(static fn (int $c): string => "Column {$c}", range(1, $columns)));
        for ($r = 1; $r <= 3; $r++) {
            $table->addRowFromArray(array_fill(0, $columns, (string) (1000 + $r)));
        }
        $section = Section::make('one');
        $section->addHeading('Quarterly figures', 1);
        $section->addElement($table);
        $section->addText('After');

        $xpath = $this->slideXPath($section);
        [[$headingY, $headingHeight], [$tableY, $tableHeight], [$afterY, $afterHeight]] = $this->boxes($xpath);

        $this->assertGreaterThanOrEqual($headingY + $headingHeight, $tableY);
        $this->assertGreaterThanOrEqual($tableY + $tableHeight, $afterY);
        $this->assertLessThanOrEqual(self::SLIDE_HEIGHT, $afterY + $afterHeight);
        $this->assertSame($tableHeight, array_sum($this->values($xpath, '//a:tr/@h')));
        // Reduced to a readable size, not to the smallest there is.
        $this->assertGreaterThanOrEqual(700, $xpath->evaluate('number(//a:tc[1]//a:rPr/@sz)'));
    }

    /**
     * The default insets would leave no room for the text.
     */
    public function test_the_insets_of_a_cell_give_way_in_a_narrow_column(): void
    {
        $wide = Section::make('wide');
        $wide->addElement($this->row(array_fill(0, 60, '1')));
        $xpath = $this->slideXPath($wide);

        $column = (int) $this->values($xpath, '//a:gridCol/@w')[0];
        $left = $this->values($xpath, '//a:tcPr/@marL');
        $this->assertCount(60, $left);
        $this->assertSame($left, $this->values($xpath, '//a:tcPr/@marR'));
        $this->assertLessThanOrEqual(intdiv($column, 4), 2 * (int) $left[0]);

        $narrow = Section::make('narrow');
        $narrow->addElement($this->row(['1', '2', '3']));

        $this->assertSame([], $this->values($this->slideXPath($narrow), '//a:tcPr/@*'));
    }

    /**
     * LibreOffice takes a coordinate that does not fit in 32 bits for 0,
     * and draws the shape at the top of the slide.
     */
    public function test_coordinates_fit_in_32_bits_whatever_the_size_of_the_content(): void
    {
        $lines = str_repeat("x\n", 400);
        $section = Section::make('one');
        $section->addText($lines, TextStyle::make()->setFontSize(4000));
        $section->addElement($this->row([str_repeat($lines, 100)]));
        $section->addText('After');

        $xpath = $this->slideXPath($section);
        $boxes = $this->boxes($xpath);

        $this->assertCount(3, $boxes);
        foreach ($boxes as [$y, $height]) {
            $this->assertLessThanOrEqual(0x7FFFFFFF, $y + $height);
            $this->assertGreaterThan(0, $height);
        }
        $this->assertGreaterThan(self::SLIDE_HEIGHT, $boxes[1][0]);
        $this->assertGreaterThan(self::SLIDE_HEIGHT, $boxes[2][0]);
        $this->assertLessThanOrEqual(0x7FFFFFFF, (int) $this->values($xpath, '//a:tr/@h')[0]);
    }

    /**
     * Whatever follows a row that fills the slide starts below it.
     */
    public function test_a_row_higher_than_the_slide_pushes_what_follows_below_it(): void
    {
        $section = Section::make('one');
        $section->addElement($this->row([str_repeat("line\n", 2000)]));
        $section->addText('After');

        $this->assertGreaterThanOrEqual(self::SLIDE_HEIGHT, $this->boxes($this->slideXPath($section))[1][0]);
    }

    /**
     * @param list<string> $cells
     */
    private function row(array $cells): Table
    {
        $table = new Table();
        $table->addRowFromArray($cells);

        return $table;
    }
}
