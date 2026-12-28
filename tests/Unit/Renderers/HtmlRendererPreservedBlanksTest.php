<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Heading, ListBlock, Paragraph, Section, Table, TextRun, TextZone};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\HtmlRenderer;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * Blanks of the text that HTML would collapse (indentation, aligned columns,
 * tabs) are shown, and found again when the page is parsed.
 */
class HtmlRendererPreservedBlanksTest extends TestCase
{
    use ParsesHtml;

    /**
     * @param list<string|TextRun> $runs
     */
    private function render(array $runs): string
    {
        $paragraph = new Paragraph();

        foreach ($runs as $run) {
            $paragraph->addRun(is_string($run) ? new TextRun($run) : $run);
        }

        $section = Section::make('s');
        $section->addElement($paragraph);

        return (new HtmlRenderer())->render(Document::make('html')->addSection($section));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function texts(): iterable
    {
        $kept = static fn (string $text): string => "<span style=\"white-space:pre-wrap\">{$text}</span>";

        yield 'line indented in a run of its own' => [["{\n", '    return 1;', "\n}"], "{<br>\n" . $kept('    return 1;') . "<br>\n}"];
        yield 'one blank after a line break of the previous run' => [["{\n", ' a'], "{<br>\n" . $kept(' a')];
        yield 'first line indented' => [["    a\nb"], $kept('    a<br>b')];
        yield 'one blank at the start' => [[' a'], $kept(' a')];
        yield 'columns' => [["a    b\nc    d"], $kept('a    b<br>c    d')];
        yield 'tab' => [["a\tb"], $kept("a\tb")];
        yield 'blanks on both sides of a run boundary' => [['a ', ' b'], 'a ' . $kept(' b')];
        yield 'one blank at a time' => [['a ', 'b', ' c d', "\n", 'e '], "a b c d<br>\ne "];
    }

    /**
     * @param list<string> $runs
     */
    #[DataProvider('texts')]
    public function test_only_blanks_that_would_be_lost_are_marked(array $runs, string $expected): void
    {
        $html = $this->render($runs);

        $this->assertStringContainsString("<p>{$expected}</p>", $html);
        $this->assertSame(
            [rtrim(implode('', $runs))],
            $this->describe($this->parseHtml($html)->getSections()[0]->getElements()),
        );
    }

    public function test_mark_adds_to_the_style_of_the_run(): void
    {
        $html = $this->render(["{\n", new TextRun('    return', TextStyle::make()->setBold()), " 1;\n}"]);

        $this->assertStringContainsString('font-weight:bold;white-space:pre-wrap">    return</span> 1;<br>', $html);
    }

    public function test_blanks_are_kept_wherever_there_is_text(): void
    {
        $text = "a  b";
        $zone = new TextZone();
        $zone->addParagraph((new Paragraph())->addRun(new TextRun($text)));
        $list = ListBlock::bullet();
        $list->addText($text);
        $table = Table::make();
        $table->addRowFromArray([$text]);

        $section = Section::make('s');

        foreach ([Heading::make($text, 1), $list, $table, $zone] as $element) {
            $section->addElement($element);
        }

        $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

        $this->assertSame(4, substr_count($html, 'white-space:pre-wrap">a  b</span>'));
    }

    public function test_code_is_stable_through_html(): void
    {
        $source = "<pre><span class=\"k\">function</span> a() {\n<b>    return 1;</b>\n\tx  =  2;\n}</pre>";
        $code   = "function a() {\n    return 1;\n\tx  =  2;\n}";
        $page   = $this->parseHtml("<html><body>{$source}</body></html>");

        for ($i = 0; $i < 3; $i++) {
            $elements = array_values($page->getSections()[0]->getElements());
            $this->assertSame([$code], $this->describe($elements));
            $this->assertInstanceOf(Paragraph::class, $elements[0]);

            foreach ($elements[0]->getRuns() as $run) {
                $this->assertSame($run->getText() === '    return 1;', $run->getStyle() !== null, 'The mark is not a style.');
            }

            $page = $this->parseHtml((new HtmlRenderer())->render($page));
        }
    }
}
