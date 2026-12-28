<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * A line of text is read in one go, however many pieces it comes in, and its
 * runs do not depend on each other.
 */
class HtmlParserLongLineTest extends TestCase
{
    use ParsesHtml;

    private const COUNT = 60000;

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function longLines(): iterable
    {
        yield 'highlighted code' => ['<pre>', '<span class="k">return</span> bar = baz;', '</pre>'];
        yield 'line breaks ahead of the text' => ['<p>', '<br>', 'text</p>'];
    }

    /**
     * Four times the input takes about four times as long, against sixteen
     * when each piece costs a copy of the line. The best of three runs and a
     * bound half-way leave room for a busy machine.
     */
    #[DataProvider('longLines')]
    public function test_time_grows_with_the_size(string $start, string $piece, string $end): void
    {
        $measure = function (int $count) use ($start, $piece, $end): float {
            $html = $start . str_repeat($piece, $count) . $end;
            $best = INF;

            for ($i = 0; $i < 3; $i++) {
                $from = hrtime(true);
                $this->parseHtml($html);
                $best = min($best, (hrtime(true) - $from) / 1e9);
            }

            return $best;
        };

        $reference = max($measure(intdiv(self::COUNT, 4)), 0.02);

        $this->assertLessThan(10 * $reference, $measure(self::COUNT));
    }

    public function test_pieces_of_code_make_one_run(): void
    {
        $this->assertSame(
            [str_repeat("a = b;\n", 999) . 'a = b;'],
            $this->runsOf('<pre>' . str_repeat("<span class=\"k\">a</span> = <span>b</span>;\n", 1000) . '</pre>'),
        );
    }

    public function test_line_breaks_ahead_of_the_text_are_dropped(): void
    {
        $this->assertSame(['a', "\n", 'b'], $this->runsOf('<p><br> <br><b> </b><br>a<br>b<br><br></p>'));
        $this->assertSame(["    a\n\nb"], $this->runsOf("<pre>\n\n\n    a\n\nb\n\n</pre>"));
    }

    public function test_changing_the_style_of_a_run_leaves_the_others_alone(): void
    {
        $elements = $this->elementsOf(
            '<p><b>a <i>b</i> c</b></p><ul><li><u>e<br>f</u></li></ul>'
            . '<table><tr><th><p>g</p><p>h</p></th><td>i</td></tr></table>',
        );

        $runs = $elements[0]->getRuns();
        $runs[0]->getStyle()?->setColor('#FF0000');
        $this->assertSame(['a {b,#FF0000}', 'b{b,i}', ' c{b}'], $this->describeRuns($runs));

        $runs = $elements[1]->getItems()[0]->getRuns();
        $runs[0]->getStyle()?->setColor('#FF0000');
        $this->assertSame(['e{u,#FF0000}', "\n", 'f{u}'], $this->describeRuns($runs));

        [$first, $second] = $elements[2]->getRows()[0]->getCells()[0]->getElements();
        $first->getRuns()[0]->getStyle()?->setColor('#FF0000');
        $this->assertSame(['g{b,#FF0000}'], $this->describeRuns($first->getRuns()));
        $this->assertSame(['h{b}'], $this->describeRuns($second->getRuns()));
    }
}
