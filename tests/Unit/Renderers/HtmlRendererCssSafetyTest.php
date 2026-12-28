<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, HorizontalRule, Image, Paragraph, Section, Table, TextRun, TextZone};
use Paperdoc\Document\Style\{PageSetup, RunningElement, TableStyle, TextStyle, Watermark};
use Paperdoc\Renderers\HtmlRenderer;

/**
 * Colours, font names and sizes are free strings of the model, filled from
 * the converted file: none may close its declaration or load a resource.
 */
class HtmlRendererCssSafetyTest extends TestCase
{
    private const PROPERTIES = [
        'position:fixed', 'url(', 'expression(', '@import', 'evil',
    ];

    /**
     * A document with the same string wherever the model takes a CSS value.
     */
    private function documentUsing(string $value): Document
    {
        $style = TextStyle::make()->setFontFamily($value)->setColor($value)->setHighlight($value);

        $document = Document::make('html', 'T');
        $document->setDefaultTextStyle($style);
        $document->setHeader(RunningElement::make('head')->setStyle($style));
        $document->setWatermark(new Watermark('DRAFT', color: $value, fontFamily: $value));

        $setup = PageSetup::make()->setBackgroundColor($value)->setBackgroundImage(Image::make('bg.png'))
            ->setBackgroundPosition($value)->setBackgroundRepeat($value)->setBackgroundSize($value);

        $section = Section::make('s')->setPageSetup($setup);
        $section->addText('styled run', $style);
        $section->addElement(HorizontalRule::make()->setColor($value)->setWidth($value));

        foreach ([TextZone::OVERFLOW_CLIP, TextZone::OVERFLOW_VISIBLE] as $overflow) {
            $zone = new TextZone();
            $zone->setBackgroundColor($value)->setBorder($value, 1.0)->setOverflow($overflow);
            $zone->addParagraph((new Paragraph())->addRun(new TextRun('zone', $style)));
            $section->addElement($zone);
        }

        $table = Table::make();
        $table->setStyle(TableStyle::make()->setBorderColor($value)->setHeaderBg($value)->setStripedBg($value));
        $table->setHeaders(['h']);
        $table->addRowFromArray(['a']);
        $table->addRowFromArray(['b']);
        $section->addElement($table);

        return $document->addSection($section);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileValues(): iterable
    {
        yield 'extra declarations' => ['red;position:fixed;top:0;background:url(https://evil.example/x)'];
        yield 'a resource' => ['url(https://evil.example/beacon.gif)'];
        yield 'a resource after a colour' => ['red url(//evil.example/beacon.gif)'];
        yield 'end of the attribute' => ['red" onmouseover="alert(1)//evil'];
        yield 'unclosed quote' => ["'evil"];
        yield 'escaped semicolon' => ['red\\3b position:fixed'];
        yield 'comment' => ['red/*evil'];
        yield 'braces' => ['red}body{position:fixed'];
        yield 'expression' => ['expression(alert(1))'];
        yield 'line feed' => ["red\n;position:fixed"];
        yield 'entity' => ['red&#59;position:fixed'];
    }

    #[DataProvider('hostileValues')]
    public function test_value_never_leaves_its_declaration(string $value): void
    {
        $body = strstr((new HtmlRenderer())->render($this->documentUsing($value)), '<body');
        $this->assertIsString($body);

        $dom = new \DOMDocument();
        $dom->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);
        $styles = [];

        foreach ((new \DOMXPath($dom))->query('//@*') ?: [] as $attribute) {
            $this->assertNotSame('onmouseover', $attribute->nodeName);

            if ($attribute->nodeName === 'style') {
                // The one URL the document does ask for.
                $styles[] = str_replace("url('bg.png')", '', (string) $attribute->nodeValue);
            }
        }

        $this->assertGreaterThan(8, count($styles));

        foreach ($styles as $style) {
            foreach (self::PROPERTIES as $needle) {
                $this->assertStringNotContainsStringIgnoringCase($needle, $style);
            }

            $this->assertDoesNotMatchRegularExpression('/["\'\\\\{}]|\/\*/', $style);
        }
    }

    public function test_refused_values_fall_back_to_the_defaults(): void
    {
        $html = (new HtmlRenderer())->render($this->documentUsing('a;b'));

        $this->assertStringContainsString('<body style="font-family:sans-serif;font-size:12pt;color:#000000;">', $html);
        $this->assertStringContainsString('<span style="font-family:sans-serif;font-size:12pt;color:#000000">styled run</span>', $html);
        $this->assertStringContainsString('border-top:0.50pt solid #999999;width:100%;', $html);
        $this->assertStringContainsString('background-size:cover;background-position:center center;background-repeat:no-repeat', $html);
        $this->assertStringContainsString("<tr><th>h</th></tr>", $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function colours(): iterable
    {
        foreach ([
            '#ff0000', '#F00', '#FF000080', 'red', 'RebeccaPurple', 'rgb(1, 2, 3)', 'rgba(1,2,3,0.5)', 'rgb(10% 20% 30% / 50%)',
            'transparent', 'currentColor', 'hsl(120, 50%, 50%)', 'hsla(120deg 50% 50% / 0.3)', 'var(--brand-2)', 'oklch(40% 0.2 30)',
        ] as $colour) {
            yield $colour => [$colour];
        }
    }

    #[DataProvider('colours')]
    public function test_colours_are_written_as_they_are(string $colour): void
    {
        $section = Section::make('s')->setPageSetup(PageSetup::make()->setBackgroundColor($colour));
        $section->addText('x', TextStyle::make()->setColor($colour)->setHighlight($colour));

        $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

        $this->assertStringContainsString("font-size:12pt;color:{$colour};background-color:{$colour}\">x</span>", $html);
        $this->assertStringContainsString("pt;background-color:{$colour}\">", $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fontFamilies(): iterable
    {
        foreach ([
            'Helvetica', 'Times New Roman', 'Helvetica Neue, Arial', '"Open Sans", Arial', "'Open Sans'", 'ＭＳ 明朝',
            'Noto Sans CJK JP', 'ABCDEF+Arial', 'PT_Sans-Web.2', 'Source Sans 3', '-apple-system, BlinkMacSystemFont',
        ] as $family) {
            yield $family => [$family];
        }
    }

    #[DataProvider('fontFamilies')]
    public function test_font_families_are_written_as_they_are(string $family): void
    {
        $section = Section::make('s');
        $section->addText('x', TextStyle::make()->setFontFamily($family));

        $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

        $this->assertStringContainsString('<span style="font-family:' . htmlspecialchars($family) . ',sans-serif;', $html);
    }

    public function test_only_the_refused_name_leaves_a_font_stack(): void
    {
        $section = Section::make('s');
        $section->addText('x', TextStyle::make()->setFontFamily('Georgia,url(x), Arial'));

        $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

        $this->assertStringContainsString('font-family:Georgia, Arial,sans-serif;', $html);
    }

    public function test_background_and_rule_sizes_are_written_as_they_are(): void
    {
        foreach ([['50% auto', 'right 10px bottom 20px', 'repeat-x'], ['calc(100% - 10px)', 'left -5pt top', 'round space']] as [$size, $position, $repeat]) {
            $setup = PageSetup::make()->setBackgroundImage(Image::make('bg.png'))
                ->setBackgroundSize($size)->setBackgroundPosition($position)->setBackgroundRepeat($repeat);
            $section = Section::make('s')->setPageSetup($setup);
            $section->addRule()->setWidth('calc(50% + 2em)');

            $html = (new HtmlRenderer())->render(Document::make('html')->addSection($section));

            $this->assertStringContainsString("background-size:{$size};background-position:{$position};background-repeat:{$repeat}\"", $html);
            $this->assertStringContainsString('width:calc(50% + 2em);', $html);
        }
    }
}
