<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Archive;

class ArchiveTest extends TestCase
{
    private string $path;

    private \ZipArchive $zip;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_archive_' . uniqid() . '.zip';

        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('small.txt', 'hello');
        $zip->addFromString('part.xml', '<?xml version="1.0"?><a><b>text</b></a>');
        $zip->addFromString('dtd.xml', '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY x "y">]><a>&x;</a>');
        // 4 MiB of zeros: about 4 kB once deflated.
        $zip->addFromString('bomb.bin', str_repeat("\0", 4 * 1024 * 1024));
        $zip->close();

        $this->zip = new \ZipArchive();
        $this->zip->open($this->path, \ZipArchive::RDONLY);
    }

    protected function tearDown(): void
    {
        Archive::setMaxEntryBytes(Archive::DEFAULT_MAX_ENTRY_BYTES);
        $this->zip->close();
        @unlink($this->path);
    }

    public function test_reads_an_entry(): void
    {
        $this->assertSame('hello', Archive::read($this->zip, 'small.txt'));
        $this->assertTrue(Archive::has($this->zip, 'small.txt'));
    }

    public function test_missing_entry_is_null(): void
    {
        $this->assertNull(Archive::read($this->zip, 'absent.txt'));
        $this->assertNull(Archive::xml($this->zip, 'absent.xml'));
        $this->assertFalse(Archive::has($this->zip, 'absent.txt'));
    }

    public function test_entry_over_the_limit_is_refused_before_being_inflated(): void
    {
        Archive::setMaxEntryBytes(1024 * 1024);

        $this->assertLessThan(64 * 1024, filesize($this->path));
        $this->assertSame('hello', Archive::read($this->zip, 'small.txt'));

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('bomb.bin');

        Archive::read($this->zip, 'bomb.bin');
    }

    public function test_entry_within_the_limit_is_read_whole(): void
    {
        $this->assertSame(4 * 1024 * 1024, strlen((string) Archive::read($this->zip, 'bomb.bin')));
    }

    public function test_xml_part(): void
    {
        $dom = Archive::xml($this->zip, 'part.xml');

        $this->assertNotNull($dom);
        $this->assertSame('text', $dom->documentElement?->textContent);
    }

    public function test_corrupt_entry_is_null_without_a_warning(): void
    {
        $bytes = (string) file_get_contents($this->path);
        $offset = (int) strpos($bytes, 'bomb.bin') + strlen('bomb.bin');
        file_put_contents($this->path, substr_replace($bytes, str_repeat("\xFF", 64), $offset, 64));

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->path, \ZipArchive::RDONLY));

        // PHPUnit fails the test if reading the entry raises a warning.
        $this->assertNull(Archive::read($zip, 'bomb.bin'));
        $this->assertSame('hello', Archive::read($zip, 'small.txt'));

        $zip->close();
    }

    public function test_xml_part_with_a_document_type_is_refused(): void
    {
        $this->assertNull(Archive::xml($this->zip, 'dtd.xml'));
    }

    public function test_limit_must_be_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Archive::setMaxEntryBytes(0);
    }
}
