<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Parsers\MarkdownParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every line of a Markdown file must be consumed by the block that takes
 * it: a block that hands the same line back is parsed again for ever.
 */
class MarkdownParserProgressTest extends TestCase
{
    private const DEADLINE_SECONDS = 10.0;

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_md_progress_' . uniqid() . '.md';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function lonelyMarkers(): iterable
    {
        yield 'single pipe' => ['|', ['|']];
        yield 'double pipe' => ['||', ['||']];
        yield 'pipe surrounded by spaces' => [" |  ", ['|']];
        yield 'pipe between paragraphs' => ["Intro\n\n|\n\nMore\n", ['Intro', '|', 'More']];
        yield 'pipe inside a paragraph' => ["text\n |  \nend", ['text | end']];
        yield 'YAML-like block scalar' => ["description:\n|\n  value\n", ['description: | value']];
        yield 'table cut after a leading pipe' => ["| a | b |\n| --- | --- |\n|", ['TABLE a,b']];
        yield 'empty row inside a table' => ["| a |\n| --- |\n||\n| b |", ['TABLE a;b']];
        // \f is white space for a regular expression but not for trim().
        yield 'heading marker followed by a form feed' => ["#\f", ["#\f"]];
        yield 'bullet followed by a form feed' => ["-\f", ["-\f"]];
        yield 'number followed by a form feed' => ["1.\f", ["1.\f"]];
        yield 'markers alone' => ["#\n\n-\n\n1.\n", ['#', '-', '1.']];
    }

    /** @param list<string> $expected */
    #[DataProvider('lonelyMarkers')]
    public function test_marker_without_content_is_kept_as_text(string $markdown, array $expected): void
    {
        $this->assertSame($expected, $this->parseWithDeadline($markdown));
    }

    /** @return iterable<string, array{string}> */
    public static function costlyInputs(): iterable
    {
        yield 'unmatched asterisks' => [str_repeat('*x ', 32000)];
        yield 'unmatched underscores' => [str_repeat(' _a', 32000)];
        yield 'closers without openers' => [str_repeat('_a ', 20000) . str_repeat('b* ', 20000)];
        yield 'unmatched brackets' => [str_repeat('[', 60000) . str_repeat('[a](b)', 5000)];
        yield 'unfinished links' => [str_repeat('[a](', 30000)];
        yield 'unfinished link titles' => [str_repeat('[a](b "', 20000)];
        yield 'many images' => [str_repeat('![a](b) ', 20000)];
        yield 'unmatched backticks' => [implode(' ', array_map(static fn (int $n): string => str_repeat('`', $n), range(1, 400)))];
        yield 'delimiter row that is not one' => ['| ' . str_repeat('-', 60000) . 'x'];
    }

    #[DataProvider('costlyInputs')]
    public function test_long_paragraph_is_parsed_in_reasonable_time(string $markdown): void
    {
        $this->assertNotSame([], $this->parseWithDeadline($markdown));
    }

    /**
     * Parses in a child process: a parser that loops must fail this test,
     * not hang the whole suite.
     *
     * @return list<string> one entry per element
     */
    private function parseWithDeadline(string $markdown): array
    {
        file_put_contents($this->path, $markdown);

        $code = sprintf(
            'require %s; echo json_encode(%s::describe(%s));',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            self::class,
            var_export($this->path, true),
        );
        $output = tmpfile();
        $this->assertIsResource($output);

        $process = proc_open([PHP_BINARY, '-r', $code], [1 => $output, 2 => $output], $pipes);
        $this->assertIsResource($process);

        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        while (($running = proc_get_status($process)['running']) && microtime(true) < $deadline) {
            usleep(5000);
        }

        if ($running) {
            proc_terminate($process, 9);
        }

        proc_close($process);
        rewind($output);
        $result = (string) stream_get_contents($output);
        fclose($output);

        $this->assertFalse($running, 'the parser did not return');

        $elements = json_decode($result, true);
        $this->assertIsArray($elements, $result);

        return array_values(array_map('strval', $elements));
    }

    /** @return list<string> */
    public static function describe(string $path): array
    {
        $described = [];

        foreach ((new MarkdownParser())->parse($path)->getSections()[0]->getElements() as $element) {
            $described[] = match (true) {
                $element instanceof Paragraph => $element->getPlainText(),
                $element instanceof Table => 'TABLE ' . implode(';', array_map(
                    static fn ($row): string => implode(',', array_map(static fn ($cell): string => $cell->getPlainText(), $row->getCells())),
                    $element->getRows(),
                )),
                default => $element::class,
            };
        }

        return $described;
    }
}
