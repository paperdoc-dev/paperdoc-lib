<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Document;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Renderers\DocxRenderer;

/**
 * A save() that returns normally has produced the package; one that
 * could not write it says so with a RendererException and nothing else
 * (no PHP warning, no half-written file).
 */
class DocxRendererArchiveWriteTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/pdoc_docx_write_' . bin2hex(random_bytes(6));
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
        $doc = Document::make('docx', 'Write');
        $doc->openSection()->addParagraph('content');

        return $doc;
    }

    public function test_archive_that_cannot_be_finalized_is_a_renderer_exception(): void
    {
        // The archive is written to "<name>.<suffix>" next to the target and
        // renamed: with a name already as long as the file system allows,
        // that temporary file cannot be created and close() fails.
        $target = $this->tmpDir . '/' . str_repeat('a', 250) . '.docx';

        if (@file_put_contents($target, '') === false) {
            $this->markTestSkipped('The file system does not accept a 255-character file name.');
        }
        unlink($target);

        try {
            (new DocxRenderer())->save($this->document(), $target);
            $this->fail('A RendererException was expected.');
        } catch (RendererException $e) {
            $this->assertSame("Unable to finalize DOCX file: {$target}", $e->getMessage());
        }

        $this->assertFileDoesNotExist($target);
    }

    public function test_destination_that_is_a_directory_is_a_renderer_exception(): void
    {
        $target = $this->tmpDir . '/out.docx';
        mkdir($target);

        try {
            (new DocxRenderer())->save($this->document(), $target);
            $this->fail('A RendererException was expected.');
        } catch (RendererException $e) {
            $this->assertStringContainsString($target, $e->getMessage());
        }

        $this->assertDirectoryExists($target);
    }

    public function test_unusable_temporary_directory_is_a_renderer_exception(): void
    {
        // The temporary directory is read once per process: a separate one
        // is needed to change it.
        $script = $this->tmpDir . '/render.php';
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                $doc = Paperdoc\Document\Document::make('docx', 'Write');
                $doc->openSection()->addParagraph('content');
                try {
                    (new Paperdoc\Renderers\DocxRenderer())->render($doc);
                    echo 'no exception';
                } catch (\Throwable $e) {
                    echo $e::class;
                }
                PHP,
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
        ));

        exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-d', 'display_errors=1', '-d', 'sys_temp_dir=' . $this->tmpDir . '/missing', $script,
        ])) . ' 2>&1', $output);

        $this->assertSame(RendererException::class, implode("\n", $output));
    }

    public function test_successful_save_replaces_an_existing_file_with_a_complete_package(): void
    {
        $target = $this->tmpDir . '/out.docx';
        file_put_contents($target, 'not a zip');

        (new DocxRenderer())->save($this->document(), $target);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($target) === true);

        foreach ([
            '[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml',
            'word/numbering.xml', 'word/_rels/document.xml.rels', 'docProps/core.xml', 'docProps/app.xml',
        ] as $part) {
            $this->assertNotFalse($zip->locateName($part), "Missing package part: {$part}");
        }

        $zip->close();
    }
}
