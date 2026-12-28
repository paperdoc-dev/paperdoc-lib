<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Memory;

class MemoryTest extends TestCase
{
    private string $original;

    protected function setUp(): void
    {
        $this->original = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->original);
    }

    public function test_no_limit(): void
    {
        ini_set('memory_limit', '-1');

        $this->assertNull(Memory::limit());
        $this->assertNull(Memory::available());
    }

    public function test_limit_with_a_unit(): void
    {
        ini_set('memory_limit', '2G');
        $this->assertSame(2 * 1024 * 1024 * 1024, Memory::limit());

        ini_set('memory_limit', '1536M');
        $this->assertSame(1536 * 1024 * 1024, Memory::limit());
    }

    public function test_available_is_what_the_limit_leaves(): void
    {
        ini_set('memory_limit', '4G');

        $available = Memory::available();

        $this->assertNotNull($available);
        $this->assertGreaterThan(0, $available);
        $this->assertLessThan(4 * 1024 * 1024 * 1024, $available);
    }

    /** Blocks that were freed in part cannot be counted on: PHP may never use them again. */
    public function test_memory_reserved_by_php_is_not_available(): void
    {
        $kept = $freed = [];

        for ($i = 0; $i < 30_000; $i++) {
            $text = str_repeat('x', 1000) . $i;
            $i % 100 === 0 ? $kept[] = $text : $freed[] = $text;
        }

        unset($freed, $text);
        $limit = memory_get_usage(true) + 16 * 1024 * 1024;
        ini_set('memory_limit', (string) $limit);

        $available = Memory::available();

        $this->assertSame($limit - memory_get_usage(true), $available);
        $this->assertGreaterThan(20 * 1024 * 1024, $limit - memory_get_usage() - $available);
        $this->assertCount(300, $kept);
    }

    /** In a process of its own: the holes left by other tests would take part of the texts. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_blocks_that_are_empty_again_are_available(): void
    {
        ini_set('memory_limit', '4G');
        $before = Memory::available();
        $texts = [];

        for ($i = 0; $i < 100_000; $i++) {
            $texts[] = str_repeat('x', 1000) . $i;
        }

        $during = Memory::available();
        unset($texts);

        $this->assertLessThan($before - 50 * 1024 * 1024, $during);
        $this->assertGreaterThan($before - 8 * 1024 * 1024, Memory::available());
    }
}
