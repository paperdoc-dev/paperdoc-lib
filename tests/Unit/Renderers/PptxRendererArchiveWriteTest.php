<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Section};
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\PptxRenderer;

/**
 * A save() that returns normally has produced the package.
 */
class PptxRendererArchiveWriteTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/pdoc_pptx_write_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $entry) {
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
        @rmdir($this->tmpDir);
    }

    private function document(): Document
    {
        $section = Section::make('one');
        $section->addText('content');

        return Document::make('pptx', 'Write')->addSection($section);
    }

    public function test_an_archive_that_cannot_be_finalized_is_a_renderer_exception(): void
    {
        // The archive is written to "<name>.<suffix>" next to the target and
        // renamed: with a name already as long as the file system allows,
        // that temporary file cannot be created and close() fails.
        $target = $this->tmpDir . '/' . str_repeat('a', 250) . '.pptx';

        if (@file_put_contents($target, '') === false) {
            $this->markTestSkipped('The file system does not accept a 255-character file name.');
        }
        unlink($target);

        $this->expectException(RendererException::class);
        $this->expectExceptionMessage($target);

        (new PptxRenderer())->save($this->document(), $target);
    }

    public function test_a_destination_that_is_a_directory_is_a_renderer_exception(): void
    {
        $target = $this->tmpDir . '/out.pptx';
        mkdir($target);

        $this->expectException(RendererException::class);

        (new PptxRenderer())->save($this->document(), $target);
    }

    public function test_a_renderer_can_be_used_again(): void
    {
        $renderer = new PptxRenderer();
        $first = $this->tmpDir . '/first.pptx';
        $second = $this->tmpDir . '/second.pptx';
        $renderer->save($this->document(), $first);
        $renderer->save($this->document(), $second);

        $this->assertSame(filesize($first), filesize($second));
        $this->assertStringStartsWith("PK\x03\x04", $renderer->render($this->document()));
    }
}
