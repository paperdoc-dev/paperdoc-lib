<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Document;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Parsers\XlsxParser;
use Paperdoc\Renderers\XlsxRenderer;

/**
 * A save() that returns normally has produced the workbook; one that
 * could not write it says so with a RendererException and nothing else.
 */
class XlsxRendererArchiveWriteTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/paperdoc_xlsx_write_' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $entry) {
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
        @rmdir($this->directory);
    }

    public function test_archive_that_cannot_be_written_is_reported(): void
    {
        // libzip writes to a temporary file named after the target, then
        // renames it: with a name as long as the file system allows, that
        // file cannot be created and only closing the archive tells.
        $target = $this->directory . '/' . str_repeat('a', 250) . '.xlsx';

        if (@file_put_contents($target, '') === false) {
            $this->markTestSkipped('The file system does not accept a 255-character file name.');
        }
        unlink($target);

        try {
            (new XlsxRenderer())->save($this->document(), $target);
            $this->fail('A RendererException was expected.');
        } catch (RendererException $e) {
            $this->assertStringContainsString($target, $e->getMessage());
        }

        $this->assertSame([], glob($this->directory . '/*'));
    }

    public function test_destination_that_is_a_directory_is_reported(): void
    {
        $target = $this->directory . '/out.xlsx';
        mkdir($target);

        try {
            (new XlsxRenderer())->save($this->document(), $target);
            $this->fail('A RendererException was expected.');
        } catch (RendererException $e) {
            $this->assertStringContainsString($target, $e->getMessage());
        }

        $this->assertDirectoryExists($target);
    }

    public function test_save_replaces_an_existing_file(): void
    {
        $target = $this->directory . '/out.xlsx';
        file_put_contents($target, 'not an archive');

        (new XlsxRenderer())->save($this->document(), $target);

        $this->assertCount(1, (new XlsxParser())->parse($target)->getSections());
    }

    private function document(): Document
    {
        $document = Document::make('xlsx', 'Write');
        $document->openSection()->addText('content');

        return $document;
    }
}
