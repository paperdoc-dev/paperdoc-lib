<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Document;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\PdfRenderer;

/**
 * save() either produces the file or throws.
 */
class PdfRendererSaveTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_pdf_save_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*.pdf') ?: []);
        rmdir($this->dir);
    }

    private function document(): Document
    {
        $document = Document::make('pdf', 'Saved');
        $document->openSection()->addText('Body');

        return $document;
    }

    public function test_save_writes_what_render_returns(): void
    {
        (new PdfRenderer())->save($this->document(), $this->dir . '/out.pdf');

        $saved = (string) file_get_contents($this->dir . '/out.pdf');

        $this->assertStringStartsWith('%PDF-', $saved);
        $this->assertStringEndsWith('%%EOF', $saved);
    }

    public function test_a_target_that_cannot_be_written_is_reported(): void
    {
        // A directory where the file should be: refused whatever the user
        // the tests run as, unlike a read-only file.
        $this->expectException(RendererException::class);

        (new PdfRenderer())->save($this->document(), $this->dir);
    }
}
