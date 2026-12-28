<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Section, Table};
use Paperdoc\Document\Style\{PageSetup, TableStyle, TextStyle};
use Paperdoc\Renderers\HtmlRenderer;

/**
 * Values made of CSS functions: what is inside the parentheses is checked
 * too, without refusing what CSS allows there.
 */
class HtmlRendererCssFunctionsTest extends TestCase
{
    private function render(Section $section): string
    {
        return (new HtmlRenderer())->render(Document::make('html')->addSection($section));
    }

    private function background(string $size, string $position = 'left top'): string
    {
        return $this->render(Section::make('s')->setPageSetup(
            PageSetup::make()->setBackgroundImage(Image::make('bg.png'))->setBackgroundSize($size)->setBackgroundPosition($position),
        ));
    }

    /**
     * The first three channels are those of a colour, so Color reads them all.
     *
     * @return iterable<string, array{string}>
     */
    public static function coloursWithAnythingForAlpha(): iterable
    {
        foreach ([
            'rgb(0,0,0,;position:fixed;top:0;left:0)', 'rgb(0 0 0/*)', 'rgba(0,0,0,/*)', 'rgb(0,0,0,")', "rgb(0,0,0,')",
            'rgb(0,0,0,{)', 'rgb(0,0,0,})', 'rgb(0,0,0,\\)', 'rgb(0,0,0,<b>)', "rgb(0,0,0,\0)",
        ] as $colour) {
            yield $colour => [$colour];
        }
    }

    #[DataProvider('coloursWithAnythingForAlpha')]
    public function test_alpha_channel_is_checked(string $colour): void
    {
        $section = Section::make('s')->setPageSetup(PageSetup::make()->setBackgroundColor($colour));
        $section->addText('x', TextStyle::make()->setBold()->setColor($colour)->setHighlight($colour));
        $table = Table::make();
        $table->setStyle(TableStyle::make()->setBorderColor($colour)->setHeaderBg($colour));
        $table->setHeaders(['h']);
        $section->addElement($table);

        $html = $this->render($section);

        $this->assertStringContainsString('font-size:12pt;color:#000000;font-weight:bold">x</span>', $html);
        $this->assertStringContainsString('<table style="border-color:#000000;', $html);
        $this->assertStringContainsString('<tr><th>h</th></tr>', $html);
        $this->assertStringNotContainsString('rgb', (string) strstr($html, '<section'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function calculations(): iterable
    {
        foreach ([
            'calc(100% / 3) auto', 'min(100%, calc(50% + 2pt)) auto', 'calc((100% - 2px) / 3 * 2)', 'clamp(10pt, 50%, max(20pt, 5em))',
            'CALC(1px + 1px) 2pt', 'var(--size)', 'var(--size, calc(100% / 2)) auto',
        ] as $value) {
            yield $value => [$value];
        }
    }

    #[DataProvider('calculations')]
    public function test_calculations_are_written_as_they_are(string $value): void
    {
        $html = $this->background($value, $value);
        $this->assertStringContainsString("background-size:{$value};background-position:{$value};", $html);

        $section = Section::make('s');
        $section->addRule()->setWidth($value);
        $this->assertStringContainsString(";width:{$value};margin-top:", $this->render($section));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherValues(): iterable
    {
        foreach ([
            'url(x)', 'calc(url(x))', 'min(1px, url(//evil.example/x))', 'calc(1px + (url(x)))', 'image-set(x)', 'xcalc(1px)',
            'calc(1px/*)', 'calc(1px /* x */ + 1px)', '50% /* auto', 'calc(1px;top:0)', 'calc(1px', 'calc(1px))', 'calc("1px")',
            'calc(\\31 px)', 'calc(1px){', "calc(1px)'", 'calc(1px):', 'var(--x, url(y))', '1px / 2',
        ] as $value) {
            yield $value => [$value];
        }
    }

    #[DataProvider('otherValues')]
    public function test_nothing_else_gets_in_a_calculation(string $value): void
    {
        $this->assertStringContainsString(
            'background-size:cover;background-position:center center;background-repeat:',
            $this->background($value, $value),
        );
    }

    public function test_value_of_any_length_gets_an_answer(): void
    {
        foreach ([str_repeat('a calc(', 50000), str_repeat('(', 50000), str_repeat('1 ', 50000) . ';'] as $value) {
            $this->assertStringContainsString('background-size:cover;', $this->background($value));
        }
    }
}
