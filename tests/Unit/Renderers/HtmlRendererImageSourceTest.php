<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Section};
use Paperdoc\Document\Style\PageSetup;
use Paperdoc\Renderers\HtmlRenderer;
use Paperdoc\Support\ImageSource;

/**
 * The background image of a page is the one file HtmlRenderer reads: it is
 * inlined when it is a local image, and only then.
 */
class HtmlRendererImageSourceTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_html_bg_' . uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir . '/bg.png', base64_decode(self::PNG, true));
        file_put_contents($this->dir . '/bg.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        file_put_contents($this->dir . '/.env', "APP_KEY=secret\n");
    }

    protected function tearDown(): void
    {
        ImageSource::confineTo(null);
        array_map('unlink', [$this->dir . '/bg.png', $this->dir . '/bg.svg', $this->dir . '/.env']);
        rmdir($this->dir);
    }

    private function renderBackground(Image $image): string
    {
        $section = Section::make('s')->setPageSetup(PageSetup::make()->setBackgroundImage($image));

        return (new HtmlRenderer())->render(Document::make('html')->addSection($section));
    }

    public function test_local_image_is_inlined_with_its_real_type(): void
    {
        $this->assertStringContainsString(
            "background-image:url('data:image/png;base64," . self::PNG . "')",
            $this->renderBackground(Image::make($this->dir . '/bg.png')),
        );
        $this->assertStringContainsString(
            "background-image:url('data:image/svg+xml;base64,",
            $this->renderBackground(Image::make($this->dir . '/bg.svg')),
        );
    }

    public function test_file_that_is_not_an_image_is_never_inlined(): void
    {
        foreach ([$this->dir . '/.env', 'file://' . $this->dir . '/.env'] as $src) {
            $html = $this->renderBackground(Image::make($src));

            $this->assertStringNotContainsString(base64_encode("APP_KEY=secret\n"), $html);
            $this->assertStringNotContainsString('data:', $html);
        }

        $this->assertStringContainsString(
            "background-image:url('{$this->dir}/.env')",
            $this->renderBackground(Image::make($this->dir . '/.env')),
        );
    }

    public function test_confinement_to_a_directory_is_honoured(): void
    {
        mkdir($this->dir . '/allowed');
        ImageSource::confineTo($this->dir . '/allowed');

        $html = $this->renderBackground(Image::make($this->dir . '/bg.png'));
        rmdir($this->dir . '/allowed');

        $this->assertStringNotContainsString('data:', $html);
    }

    public function test_remote_source_is_not_contacted(): void
    {
        // Port 1 on localhost: an attempt would raise a warning, or hang.
        $this->assertStringNotContainsString('ftp:', $this->renderBackground(Image::make('ftp://127.0.0.1:1/x.png')));
        $this->assertStringContainsString(
            "background-image:url('https://e.com/x.png?a=1&amp;b=2')",
            $this->renderBackground(Image::make('https://e.com/x.png?a=1&b=2')),
        );
    }

    public function test_source_cannot_close_the_css_string(): void
    {
        $html = $this->renderBackground(Image::make("https://e.com/x');position:fixed;top:0;x:url('\\"));

        $this->assertStringContainsString("url('https://e.com/x\\27 );position:fixed;top:0;x:url(\\27 \\5C ')", $html);
        $this->assertStringNotContainsString('&#039;', $html);
    }

    public function test_media_type_of_embedded_data_cannot_close_the_attribute(): void
    {
        $image = Image::make('')->setData('x', "image/png');position:fixed\" onload=\"alert(1)");

        $html = $this->renderBackground($image);

        $this->assertStringNotContainsString('position:fixed', $html);
        $this->assertStringNotContainsString('onload', $html);
    }

    public function test_script_url_is_dropped(): void
    {
        $this->assertStringNotContainsString('background-image', $this->renderBackground(Image::make('javascript:alert(1)')));
    }
}
