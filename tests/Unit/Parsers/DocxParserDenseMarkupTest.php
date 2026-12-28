<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Exceptions\ParserException;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Files of a few kilobytes that hold a lot of markup: the time they take
 * follows their size, however the markup is nested, and running out of
 * memory is an exception rather than a fatal error.
 */
class DocxParserDenseMarkupTest extends TestCase
{
    use BuildsDocxPackages;

    /* -------------------------------------------------------------
     | Time
     |------------------------------------------------------------- */

    /**
     * The same content under one level and under many. Read once, it costs
     * about the same; searched again at every level, 20 to 100 times more.
     *
     * @return iterable<string, array{string, string, string, int, string, string}>
     */
    public static function nestedMarkup(): iterable
    {
        $choice = ['<mc:AlternateContent><mc:Choice Requires="x">', '</mc:Choice></mc:AlternateContent>'];

        yield 'alternate contents around text' => ['<w:p><w:r>', ...$choice, 100, '<w:t>a</w:t>', '</w:r></w:p>'];
        yield 'alternate contents without text' => ['<w:p><w:r>', ...$choice, 100, '<w:x/>', '</w:r></w:p>'];
        yield 'drawings in the text boxes of one another' => [
            '',
            '<w:p><w:r><w:drawing><w:txbxContent>',
            '</w:txbxContent></w:drawing></w:r></w:p>',
            50,
            '<w:p><w:r><w:drawing><a:blip/></w:drawing></w:r></w:p>',
            '',
        ];
    }

    #[DataProvider('nestedMarkup')]
    public function test_nesting_does_not_multiply_the_time_taken(
        string $before,
        string $open,
        string $close,
        int $depth,
        string $content,
        string $after,
    ): void {
        $nested = static fn (int $levels): string => $before . str_repeat($open, $levels)
            . str_repeat($content, 10_000) . str_repeat($close, $levels) . $after;

        $this->assertLessThan(8 * $this->fastestParse($nested(1)), $this->fastestParse($nested($depth)));
    }

    public function test_time_taken_by_text_boxes_follows_their_number(): void
    {
        $boxes = fn (int $count): string => '<w:p><w:r><w:pict>'
            . str_repeat('<w:txbxContent>' . $this->p($this->r('a')) . '</w:txbxContent>', $count)
            . '</w:pict></w:r></w:p>';

        // Ten times as many: about 10 times longer, 60 when each box costs
        // as much as there are boxes before it.
        $this->assertLessThan(30 * $this->fastestParse($boxes(2_000)), $this->fastestParse($boxes(20_000)));
    }

    /** The branch read is the same however deep the text that decides is. */
    public function test_deeply_nested_alternate_contents_are_read_once(): void
    {
        $open = '<mc:AlternateContent><mc:Choice Requires="x">';
        $close = '</mc:Choice><mc:Fallback><w:t>OLD</w:t></mc:Fallback></mc:AlternateContent>';

        $document = $this->parseBody(
            $this->p('<w:r>' . str_repeat($open, 60) . '<w:t>TEXT</w:t>' . str_repeat($close, 60) . '</w:r>')
            . $this->p('<w:r>' . str_repeat($open, 60) . '<w:x/>' . str_repeat($close, 60) . '</w:r>'),
        );

        $this->assertSame(['TEXT', 'OLD'], $this->outline($document));
    }

    /* -------------------------------------------------------------
     | Memory
     |------------------------------------------------------------- */

    /**
     * Each needs well over the 48 MB it is given, from markup small enough
     * (6 MB at most) to be let in.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function denseMarkup(): iterable
    {
        yield 'paragraphs' => ['<w:p><w:r><w:t>a</w:t></w:r></w:p>', 160_000, '%s'];
        yield 'empty cells' => ['<w:tc/>', 150_000, '<w:tbl><w:tr>%s</w:tr></w:tbl>'];
        yield 'empty rows' => ['<w:tr/>', 600_000, '<w:tbl>%s</w:tbl>'];
        yield 'runs of one paragraph' => ['<w:r><w:t>a</w:t></w:r>', 280_000, '<w:p>%s</w:p>'];
    }

    #[DataProvider('denseMarkup')]
    public function test_document_that_does_not_fit_in_memory_is_refused(string $markup, int $times, string $around): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('memory_limit');

        $this->withMemoryLeft(48, fn (): mixed => $this->parseBody(sprintf($around, str_repeat($markup, $times))));
    }

    public function test_styles_that_do_not_fit_in_memory_are_refused(): void
    {
        $styles = '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">';

        for ($i = 0; $i < 130_000; $i++) {
            $styles .= "<w:style w:type=\"paragraph\" w:styleId=\"s{$i}\"/>";
        }

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('memory_limit');

        $this->withMemoryLeft(48, fn (): mixed => $this->parseBody('<w:p/>', ['word/styles.xml' => $styles . '</w:styles>']));
    }

    public function test_small_document_is_read_even_when_little_memory_is_left(): void
    {
        $body = str_repeat($this->p($this->r('text')), 1_000);

        $document = $this->withMemoryLeft(4, fn (): mixed => $this->parseBody($body));

        $this->assertCount(1_000, $this->outline($document));
    }

    /**
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    private function withMemoryLeft(int $megabytes, \Closure $callback): mixed
    {
        // What the previous tests have released is not memory in use.
        gc_mem_caches();

        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + $megabytes * 1024 * 1024));

        try {
            return $callback();
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Milliseconds, the best of three tries: the others measure what else the machine is doing. */
    private function fastestParse(string $body): float
    {
        $best = INF;

        for ($try = 0; $try < 3; $try++) {
            $start = hrtime(true);
            $this->parseBody($body);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    }
}
