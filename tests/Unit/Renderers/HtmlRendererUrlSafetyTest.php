<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Section, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Renderers\HtmlRenderer;
use Paperdoc\Support\DocumentManager;

/**
 * A link or an image comes from the converted file: its URL may name any
 * scheme, and only the inert ones may reach the page.
 */
class HtmlRendererUrlSafetyTest extends TestCase
{
    private function render(TextRun|Image $content): string
    {
        $section = Section::make('s');

        if ($content instanceof Image) {
            $section->addElement($content);
        } else {
            $section->addText($content->getText(), $content->getStyle(), $content->getLink());
        }

        return (new HtmlRenderer())->render(Document::make('html')->addSection($section));
    }

    /**
     * @return list<string> values of an attribute, as the browser decodes them
     */
    private function attributes(string $html, string $tag, string $name): array
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $values = [];

        foreach ($dom->getElementsByTagName($tag) as $element) {
            if ($element->hasAttribute($name)) {
                $values[] = $element->getAttribute($name);
            }
        }

        return $values;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedLinks(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'mixed case' => ['JaVaScRiPt:alert(document.domain)'];
        yield 'leading spaces' => ['   javascript:alert(1)'];
        yield 'leading control characters' => ["\x01\x1F javascript:alert(1)"];
        yield 'tab inside the scheme' => ["java\tscript:alert(1)"];
        yield 'line feeds inside the scheme' => ["j\navascript\r\n:alert(1)"];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'data html' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='];
        yield 'data image' => ['data:image/svg+xml,<svg onload=alert(1)>'];
        yield 'blob' => ['blob:https://e.com/1'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'unknown scheme' => ['x-app:open'];
    }

    #[DataProvider('refusedLinks')]
    public function test_refused_scheme_leaves_the_text_without_link(string $url): void
    {
        $html = $this->render(TextRun::make('click', null, TextLink::make($url, '', 'title')));

        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('<p>click</p>', $html);
    }

    public function test_refused_link_keeps_the_style_of_its_text(): void
    {
        $html = $this->render(TextRun::make('click', TextStyle::make()->setBold(), TextLink::make('javascript:x()')));

        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('font-weight:bold">click</span>', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedLinks(): iterable
    {
        foreach ([
            'http://e.com/', 'HTTPS://e.com/a?b=1&c=2#d', '//e.com/x', 'mailto:a@e.com', 'tel:+33123456789',
            'ftp://e.com/f', '/abs/path', './rel', '../up', 'page.html', '?q=1', '#anchor',
            'docs/javascript:notes.html', '?next=javascript:x', 'été.html',
        ] as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('acceptedLinks')]
    public function test_other_links_are_written_as_they_are(string $url): void
    {
        $html = $this->render(TextRun::make('click', null, TextLink::make($url)));

        $this->assertSame([$url], $this->attributes($html, 'a', 'href'));
        $this->assertStringContainsString('href="' . htmlspecialchars($url) . '"', $html);
    }

    public function test_links_of_converted_files(): void
    {
        $html = DocumentManager::convertString(
            '<p><a href="&#106;avascript:alert(1)">a</a> <a href="jav&#x09;ascript:alert(1)">b</a> <a href="https://e.com/">c</a></p>',
            'html',
            'html',
        );

        $this->assertSame(['https://e.com/'], $this->attributes($html, 'a', 'href'));
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedImages(): iterable
    {
        yield 'javascript' => ["java\tscript:alert(1)"];
        yield 'data html' => ['data:text/html,<script>alert(1)</script>'];
        yield 'share of another host' => ['file://host/share/x.png'];
    }

    #[DataProvider('refusedImages')]
    public function test_refused_image_source_leaves_the_alternative_text(string $src): void
    {
        $html = $this->render(Image::make($src, 10, 20, 'Logo'));

        $this->assertStringContainsString('<img src="" alt="Logo" width="10" height="20">', $html);
    }

    public function test_other_image_sources_are_written_as_they_are(): void
    {
        foreach (['/path/logo.png', 'img/a b.png', 'https://e.com/i.png?a=1&b=2', '//e.com/i.png', 'data:image/png;base64,AAAA'] as $src) {
            $this->assertSame([$src], $this->attributes($this->render(Image::make($src)), 'img', 'src'));
        }
    }

    public function test_media_type_of_embedded_data_is_checked(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);

        $this->assertStringContainsString('src="data:image/x-emf;base64,', $this->render(Image::fromData('EMF', 'image/x-emf')));
        $this->assertStringContainsString('src="data:image/png;base64,', $this->render(Image::fromData($png, 'application/octet-stream')));
        $this->assertStringNotContainsString('data:', $this->render(Image::fromData('<script>', 'text/html')));
    }
}
