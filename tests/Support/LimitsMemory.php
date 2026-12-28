<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/**
 * Leaves a test some megabytes to work with, whatever the tests that ran
 * before it in the same process use or have left behind.
 */
trait LimitsMemory
{
    private ?string $memoryLimitBefore = null;

    private function leaveMemory(int $megabytes): void
    {
        $this->memoryLimitBefore ??= (string) ini_get('memory_limit');

        // Empty blocks PHP has kept would come on top.
        gc_collect_cycles();
        gc_mem_caches();

        ini_set('memory_limit', (string) (memory_get_usage(true) + $megabytes * 1024 * 1024));
    }

    #[After]
    protected function restoreMemoryLimit(): void
    {
        if ($this->memoryLimitBefore !== null) {
            ini_set('memory_limit', $this->memoryLimitBefore);
            $this->memoryLimitBefore = null;
        }
    }
}
