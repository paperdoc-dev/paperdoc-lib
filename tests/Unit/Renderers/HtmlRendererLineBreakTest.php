<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Heading, Paragraph, Section, Table, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\HtmlRenderer;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * "\n" in a run is the line break of the model; in HTML it is white space.
 */
class HtmlRendererLineBreakTest extends TestCase
{
    use ParsesHtml;

    private function render(TextRun $run): string
    {
        $section = Section::make('s');
        $section->addElement((new Paragraph())->addRun($run));

        return (new HtmlRenderer())->render(Document::make('html')->addSection($section));
    }

    public function test_line_feed_becomes_a_line_break(): void
    {
        $this->assertStringContainsString("<p>Dear &lt;customer&gt;,<br>\nyour order</p>", $this->render(new TextRun("Dear <customer>,\nyour order")));
        $this->assertStringContainsString("<p>a<br>\nb<br>\nc</p>", $this->render(new TextRun("a\r\nb\rc")));
    }

    public function test_line_break_inside_styled_text_and_links(): void
    {
        $this->assertStringContainsString("bold\">a<br>\nb</span>", $this->render(new TextRun("a\nb", TextStyle::make()->setBold())));
        $this->assertStringContainsString('rel="noopener noreferrer">' . "a<br>\nb</a>", $this->render(new TextRun("a\nb", null, TextLink::make('https://e.com/'))));
    }

    public function test_line_break_in_headings_and_cells(): void
    {
        $section = Section::make('s');
        $section->addElement(Heading::make("a\nb", 1));
        $table = Table::make();
        $table->addRowFromArray(["c\nd"]);
        $section->addElement($table);

        $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

        $this->assertStringContainsString("a<br>\nb</h1>", $html);
        $this->assertStringContainsString("<td>c<br>\nd</td>", $html);
    }

    public function test_indentation_after_a_line_break_is_kept(): void
    {
        $code = "if (\$ok) {\n    return 1;\n\t\$x  = 2;\n}";

        $this->assertStringContainsString(
            '<p><span style="white-space:pre-wrap">if ($ok) {<br>    return 1;<br>' . "\t\$x  = 2;<br>}</span></p>",
            $this->render(new TextRun($code)),
        );
        $this->assertStringContainsString(';white-space:pre-wrap">if', $this->render(new TextRun($code, TextStyle::make()->setFontFamily('Courier'))));
        $this->assertSame([$code], $this->describe($this->parseHtml($this->render(new TextRun($code)))->getSections()[0]->getElements()));
    }

    public function test_address_is_stable_through_html(): void
    {
        $source = '<html><body><p>12 Main Street<br>75001 Paris<br>France</p></body></html>';
        $once   = (new HtmlRenderer())->render($this->parseHtml($source));
        $twice  = (new HtmlRenderer())->render($this->parseHtml($once));

        $this->assertStringContainsString("<p>12 Main Street<br>\n75001 Paris<br>\nFrance</p>", $once);
        $this->assertStringContainsString("<p>12 Main Street<br>\n75001 Paris<br>\nFrance</p>", $twice);
    }

    public function test_wrapped_source_does_not_gain_line_breaks(): void
    {
        $html = (new HtmlRenderer())->render($this->parseHtml("<html><body>\n<p>\n    First line,\n    wrapped.\n</p>\n</body></html>"));

        $this->assertStringContainsString('<p>First line, wrapped.</p>', $html);
        $this->assertStringNotContainsString('<br>', $html);
    }
}
