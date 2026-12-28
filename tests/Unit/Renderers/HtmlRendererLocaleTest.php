<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, HorizontalRule};
use Paperdoc\Renderers\HtmlRenderer;

/**
 * CSS only knows the decimal point; sprintf('%f') follows the locale.
 */
class HtmlRendererLocaleTest extends TestCase
{
    public function test_lengths_do_not_depend_on_the_locale(): void
    {
        $document = Document::make('html');
        $section = $document->openSection();
        $section->addTextZone(x: 10.5, y: 20.25, width: 100.5, height: 50.75)->addText('zone');
        $section->addElement(new HorizontalRule());

        $expected = (new HtmlRenderer())->render($document);
        $locale = setlocale(LC_NUMERIC, '0');

        if (setlocale(LC_NUMERIC, 'fr_FR.UTF-8', 'de_DE.UTF-8', 'fr_FR', 'de_DE') === false) {
            $this->markTestSkipped('No locale with a decimal comma on this system.');
        }

        try {
            $html = (new HtmlRenderer())->render($document);
        } finally {
            setlocale(LC_NUMERIC, (string) $locale);
        }

        $this->assertStringContainsString('left:10.50pt', $html);
        $this->assertSame($expected, $html);
    }
}
