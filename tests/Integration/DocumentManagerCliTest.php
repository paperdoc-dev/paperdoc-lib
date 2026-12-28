<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * bin/paperdoc, run from a clone and from the places Composer installs it to.
 */
class DocumentManagerCliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_cli_test_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/vendor/paperdoc-dev/paperdoc-lib/bin', 0700, true);
        mkdir($this->dir . '/vendor/bin');

        file_put_contents($this->dir . '/notes.md', "# Notes\n\nHello.\n");
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->dir);
    }

    public function test_runs_from_a_clone(): void
    {
        $this->assertConverts(self::root() . '/bin/paperdoc');
    }

    public function test_runs_from_the_package_directory_of_a_project(): void
    {
        $this->installPackage();

        $this->assertConverts($this->dir . '/vendor/paperdoc-dev/paperdoc-lib/bin/paperdoc');
    }

    public function test_runs_through_the_proxy_composer_writes_in_vendor_bin(): void
    {
        $this->installPackage();
        file_put_contents($this->dir . '/vendor/bin/paperdoc', <<<'PHP'
            #!/usr/bin/env php
            <?php
            namespace Composer;

            $GLOBALS['_composer_bin_dir'] = __DIR__;
            $GLOBALS['_composer_autoload_path'] = __DIR__ . '/..' . '/autoload.php';

            return include __DIR__ . '/..' . '/paperdoc-dev/paperdoc-lib/bin/paperdoc';
            PHP);

        $this->assertConverts($this->dir . '/vendor/bin/paperdoc');
    }

    public function test_the_autoloader_named_by_composer_wins(): void
    {
        // A package installed as a symlink resolves to a clone with a vendor directory of its own.
        file_put_contents($this->dir . '/vendor/autoload.php', "<?php\nfwrite(STDOUT, 'project autoloader|');\n" . self::requireAutoloader());
        file_put_contents($this->dir . '/vendor/bin/paperdoc', "<?php\n\$GLOBALS['_composer_autoload_path'] = "
            . var_export($this->dir . '/vendor/autoload.php', true) . ";\ninclude "
            . var_export(self::root() . '/bin/paperdoc', true) . ";\n");

        [$exitCode, $output] = $this->launch($this->dir . '/vendor/bin/paperdoc', '--help');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('project autoloader|', $output);
    }

    public function test_a_missing_autoloader_is_reported(): void
    {
        copy(self::root() . '/bin/paperdoc', $this->dir . '/vendor/paperdoc-dev/paperdoc-lib/bin/paperdoc');

        [$exitCode, , $errors] = $this->launch($this->dir . '/vendor/paperdoc-dev/paperdoc-lib/bin/paperdoc', '--help');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Autoloader not found', $errors);
    }

    private function assertConverts(string $binary): void
    {
        [$exitCode, $output, $errors] = $this->launch($binary, '--help');
        $this->assertSame([0, ''], [$exitCode, $errors]);
        $this->assertStringContainsString('paperdoc convert <input> <output>', $output);

        [$exitCode, , $errors] = $this->launch($binary, 'convert', 'notes.md', 'notes.html');
        $this->assertSame([0, ''], [$exitCode, $errors]);
        $this->assertStringContainsString('Hello.', (string) file_get_contents($this->dir . '/notes.html'));
    }

    private function installPackage(): void
    {
        copy(self::root() . '/bin/paperdoc', $this->dir . '/vendor/paperdoc-dev/paperdoc-lib/bin/paperdoc');
        file_put_contents($this->dir . '/vendor/autoload.php', "<?php\n" . self::requireAutoloader());
    }

    /**
     * @return array{int, string, string} exit code, output, errors
     */
    private function launch(string $binary, string ...$arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, $binary, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->dir,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }

    private static function requireAutoloader(): string
    {
        return 'return require ' . var_export(self::root() . '/vendor/autoload.php', true) . ";\n";
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
