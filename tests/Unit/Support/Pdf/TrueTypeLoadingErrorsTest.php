<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Section;
use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\PdfRenderer;
use Paperdoc\Support\DocumentManager;
use Paperdoc\Support\Pdf\TrueTypeFont;

/**
 * Une police inutilisable est une erreur de rendu : elle doit se laisser
 * attraper par la hiérarchie documentée, y compris depuis PdfRenderer qui
 * n'ouvre le fichier qu'au moment du rendu.
 */
class TrueTypeLoadingErrorsTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_font_' . uniqid() . '.ttf';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    #[DataProvider('unusableFiles')]
    public function test_an_unusable_font_raises_a_renderer_exception(?string $content): void
    {
        if ($content !== null) {
            file_put_contents($this->path, $content);
        }

        try {
            TrueTypeFont::fromFile($this->path);
            $this->fail('police inutilisable acceptée');
        } catch (RendererException $e) {
            $this->assertStringContainsString($this->path, $e->getMessage());
        }

        $document = DocumentManager::create('pdf', 'Police');
        $section = Section::make('main');
        $section->addText('Bonjour');
        $document->addSection($section);

        $renderer = new PdfRenderer();

        $this->expectException(PaperdocException::class);
        $renderer->registerTrueTypeFont('Universal', $this->path);
        $renderer->render($document);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusableFiles(): iterable
    {
        yield 'fichier absent' => [null];
        yield 'fichier vide' => [''];
        yield 'page d\'erreur HTML' => ['<!DOCTYPE html><html><body>404 Not Found</body></html>'];
        yield 'conteneur WOFF' => ['wOFF' . pack('N', 0x00010000) . str_repeat("\x00", 60)];
        yield 'collection vide' => ['ttcf' . pack('N2', 0x00010000, 0)];
    }
}
