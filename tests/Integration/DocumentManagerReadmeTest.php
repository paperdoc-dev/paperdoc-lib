<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The README examples that open sections, and the security settings it
 * documents, run as printed. An example may rely on the imports of the
 * previous ones, as a reader going down the page does.
 */
class DocumentManagerReadmeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_readme_test_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/output', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir . '/output', $this->dir] as $directory) {
            array_map('unlink', array_filter(glob($directory . '/*') ?: [], 'is_file'));
            rmdir($directory);
        }
    }

    #[DataProvider('examples')]
    public function test_example_runs(string $code): void
    {
        $code = str_replace('/srv/uploads/images', $this->dir, $code);
        file_put_contents($this->dir . '/example.php', $code);

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', $this->dir . '/example.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->dir,
        );
        $this->assertIsResource($process);
        stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        $this->assertSame([0, ''], [proc_close($process), $errors]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function examples(): iterable
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        preg_match_all('/^```php\n(.*?)^```/ms', $readme, $blocks, PREG_OFFSET_CAPTURE);

        $imports = [];
        foreach ($blocks[1] as [$block, $offset]) {
            foreach (self::importsOf($block) as $class) {
                $imports[$class] = "use {$class};";
            }

            // The Laravel example needs an application.
            if (preg_match('/->openSection\(|ImageSource::|setEscapeFormulas/', $block) !== 1 || str_contains($block, 'Facades')) {
                continue;
            }

            $line = substr_count(substr($readme, 0, $offset), "\n") + 1;
            yield "README.md:{$line}" => [implode("\n", [
                '<?php',
                'declare(strict_types=1);',
                ...array_values($imports),
                'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';',
                "\$doc = \\Paperdoc\\Support\\DocumentManager::create('pdf', 'Book');",
                preg_replace('/^use [^;]+;$/m', '', $block),
            ])];
        }
    }

    /**
     * @return list<string>
     */
    private static function importsOf(string $block): array
    {
        $classes = [];
        preg_match_all('/^use ([\w\\\\]+?)(?:\\\\\{([^}]+)\})?;$/m', $block, $statements, PREG_SET_ORDER);

        foreach ($statements as $statement) {
            foreach (isset($statement[2]) ? explode(',', $statement[2]) : [''] as $name) {
                $classes[] = rtrim($statement[1] . '\\' . trim($name), '\\');
            }
        }

        return $classes;
    }
}
