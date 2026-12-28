<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use Paperdoc\Document\{Document, Section};
use Paperdoc\Renderers\PptxRenderer;

/**
 * Looks into the packages PptxRenderer writes.
 */
trait InspectsPptxPackages
{
    /**
     * @return array<string, string> part name => content
     */
    private function pptxParts(Document $document): array
    {
        $path = sys_get_temp_dir() . '/paperdoc_pptx_' . uniqid('', true) . '.pptx';
        $zip = new \ZipArchive();
        $parts = [];

        try {
            (new PptxRenderer())->save($document, $path);
            $zip->open($path, \ZipArchive::RDONLY);

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $parts[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
            }

            $zip->close();
        } finally {
            @unlink($path);
        }

        return $parts;
    }

    private function slideXPath(Section $section): \DOMXPath
    {
        return $this->partXPath($this->pptxParts(Document::make('pptx', 'Deck')->addSection($section))['ppt/slides/slide1.xml']);
    }

    /**
     * XPath over a part, which has to be well-formed.
     */
    private function partXPath(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function values(\DOMXPath $xpath, string $expression): array
    {
        $values = [];

        foreach ($xpath->query($expression) ?: [] as $node) {
            $values[] = (string) $node->nodeValue;
        }

        return $values;
    }

    /**
     * @return list<array{int, int}> top and height of each shape, in document order
     */
    private function boxes(\DOMXPath $xpath): array
    {
        $tops = $this->values($xpath, '//a:off/@y');
        $heights = $this->values($xpath, '//a:ext/@cy');

        return array_map(static fn (string $y, string $cy): array => [(int) $y, (int) $cy], $tops, $heights);
    }
}
