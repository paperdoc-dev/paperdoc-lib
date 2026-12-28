<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Table;
use Paperdoc\Factory\DocumentHydrator;

/**
 * Column widths are shares of their sum: renderers divide by it.
 */
class TableColumnWidthsTest extends TestCase
{
    /** @return iterable<string, array{array<int|float>}> */
    public static function unusableWidths(): iterable
    {
        yield 'integers equal to zero' => [[0, 0]];
        yield 'floats equal to zero' => [[0.0, 0.0]];
        yield 'negative widths' => [[-1, -2.5]];
        yield 'infinite width' => [[INF, 1.0]];
        yield 'not a number' => [[NAN, 1.0]];
        yield 'not a number, after a usable width' => [[1.0, NAN]];
    }

    /** @param array<int|float> $widths */
    #[DataProvider('unusableWidths')]
    public function test_widths_that_share_nothing_are_the_same_as_no_widths(array $widths): void
    {
        $table = Table::make()->setColumnWidths([30.0, 70.0])->setColumnWidths($widths);

        $this->assertSame([], $table->getColumnWidths());
    }

    public function test_a_negative_width_cannot_cancel_the_others(): void
    {
        $this->assertSame([0.0, 1, 2.5], Table::make()->setColumnWidths([-1, 1, 2.5])->getColumnWidths());
    }

    public function test_usable_widths_are_kept_as_they_are(): void
    {
        $this->assertSame([30, 0.5, 40], Table::make()->setColumnWidths([30, 0.5, 40])->getColumnWidths());
        $this->assertSame([], Table::make()->setColumnWidths([])->getColumnWidths());
    }

    /** @return iterable<string, array{array<mixed>, array<int|float>}> */
    public static function widthsThatAreNotNumbers(): iterable
    {
        yield 'percentages' => [['30%', '70%'], [30.0, 70.0]];
        yield 'numbers in strings' => [['30', '69.5'], [30.0, 69.5]];
        yield 'null' => [[30, null], [30, 0.0]];
        yield 'words, booleans and arrays' => [[40, 'auto', true, [50]], [40, 0.0, 0.0, 0.0]];
        yield 'nothing but words' => [['auto', 'auto'], []];
    }

    /**
     * The method is documented for numbers, but never checked them: callers
     * that pass anything else have always been given a document.
     *
     * @param array<mixed> $widths
     * @param array<int|float> $expected
     */
    #[DataProvider('widthsThatAreNotNumbers')]
    public function test_widths_that_are_not_numbers_do_not_break_the_call(array $widths, array $expected): void
    {
        $table = Table::make();
        (new \ReflectionMethod($table, 'setColumnWidths'))->invoke($table, $widths);

        $this->assertSame($expected, $table->getColumnWidths());
    }

    public function test_widths_of_a_json_payload(): void
    {
        $this->assertSame([], DocumentHydrator::tableFromArray(['columnWidths' => [0, 0]])->getColumnWidths());
        $this->assertSame([30.0, 70.0], DocumentHydrator::tableFromArray(['columnWidths' => [30, '70']])->getColumnWidths());
    }
}
