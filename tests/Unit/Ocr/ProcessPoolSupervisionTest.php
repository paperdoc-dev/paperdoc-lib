<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\ProcessPool;

/**
 * What a worker inherits, and what is left of it once run() has returned.
 */
class ProcessPoolSupervisionTest extends TestCase
{
    private const VARIABLE = 'PAPERDOC_POOL_TEST';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! ProcessPool::isSupported()) {
            $this->markTestSkipped('Needs a POSIX shell and proc_open().');
        }
    }

    protected function tearDown(): void
    {
        putenv(self::VARIABLE);
        unset($_ENV[self::VARIABLE]);
    }

    public function test_workers_inherit_the_environment_of_the_process(): void
    {
        putenv(self::VARIABLE . '=/opt/custom/tessdata');

        $this->assertSame('/opt/custom/tessdata', $this->run1('echo "$' . self::VARIABLE . '"'));
        $this->assertSame((string) getenv('PATH'), $this->run1('echo "$PATH"'));
    }

    public function test_dotenv_values_are_visible_and_non_scalar_ones_ignored(): void
    {
        $_ENV[self::VARIABLE] = 'from-dotenv';
        $this->assertSame('from-dotenv', $this->run1('echo "$' . self::VARIABLE . '"'));

        $_ENV[self::VARIABLE] = ['not', 'a', 'string'];
        $this->assertSame('ok', $this->run1('echo ok'));
    }

    public function test_workers_are_single_threaded_unless_told_otherwise(): void
    {
        $this->assertSame('1/1', $this->run1('echo "$OMP_THREAD_LIMIT/$OMP_NUM_THREADS"'));

        $pool = new ProcessPool(1, 10, false);
        $pool->submit('echo "[$OMP_THREAD_LIMIT]"', 'job');
        $this->assertSame('[' . getenv('OMP_THREAD_LIMIT') . ']', $pool->run()['job']);
    }

    /** @return array<string, array{string}> */
    public static function hangingCommands(): array
    {
        return [
            'compound command'         => ['sleep %s && echo done'],
            'simple command, redirect' => ['sleep %s 2>/dev/null'],
            'grandchild'               => ['sh -c "sleep %s; echo done"; echo end'],
            'ignores SIGTERM'          => ['trap "" TERM; sleep %s; echo done'],
        ];
    }

    #[DataProvider('hangingCommands')]
    public function test_nothing_survives_a_timeout(string $command): void
    {
        // A duration nobody else uses identifies the sleep started by this very test.
        $duration = sprintf('47.%05d%04d', getmypid() % 100000, random_int(0, 9999));

        $pool = new ProcessPool(1, 1);
        $pool->submit(sprintf($command, $duration), 'hang');

        $this->assertSame(['hang' => ''], $pool->run());
        $this->assertSame([], $this->survivors($duration));
    }

    public function test_output_on_stderr_does_not_block_a_worker(): void
    {
        $pool = new ProcessPool(1, 5);
        $pool->submit('head -c 300000 /dev/zero | tr "\0" x >&2; echo "recognised text"', 'noisy');

        $start = microtime(true);
        $this->assertSame('recognised text', $pool->run()['noisy']);
        $this->assertLessThan(4.0, microtime(true) - $start);
    }

    public function test_exit_codes_tell_a_failure_from_a_blank_page(): void
    {
        $pool = new ProcessPool(3, 1);
        $pool->submit('true', 'blank');
        $pool->submit('exit 3', 'failed');
        $pool->submit('sleep 5', 'timeout');
        $pool->run();

        $codes = $pool->getExitCodes();
        ksort($codes);
        $this->assertSame(['blank' => 0, 'failed' => 3, 'timeout' => null], $codes);
    }

    public function test_a_timeout_of_zero_is_no_limit(): void
    {
        $pool = new ProcessPool(1, 0);
        $pool->submit('sleep 0.2; echo done', 'job');

        $this->assertSame(['job' => 'done'], $pool->run());
        $this->assertSame(['job' => 0], $pool->getExitCodes());
    }

    /** Shared hosting: PHP may start processes but only open files below the site. */
    public function test_open_basedir_does_not_stop_workers(): void
    {
        $script = <<<'PHP'
            error_reporting(E_ALL);
            require $argv[1];
            $pool = new Paperdoc\Ocr\ProcessPool(2, 5);
            $pool->submit('echo hello; echo noise >&2', 'job');
            $engine = (new Paperdoc\Ocr\TesseractOcrProcessor('sh'))->withTimeout(5);
            echo json_encode([$pool->run(), $engine->isAvailable(), Paperdoc\Ocr\ProcessPool::detectCpuCores() > 0]);
            PHP;

        $this->assertSame(
            '[{"job":"hello"},true,true]',
            $this->runPhp($script, ['open_basedir' => dirname(__DIR__, 3), 'display_errors' => '1']),
        );
    }

    public function test_disabled_process_functions_yield_empty_results(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $pool = new Paperdoc\Ocr\ProcessPool(2, 5);
            $pool->submit('echo hello', 'job');
            echo json_encode([Paperdoc\Ocr\ProcessPool::isSupported(), $pool->run(), Paperdoc\Ocr\ProcessPool::detectCpuCores() > 0]);
            PHP;

        foreach (['proc_open', 'proc_get_status', 'exec,shell_exec,proc_open,popen,passthru,system'] as $disabled) {
            $this->assertSame(
                '[false,{"job":""},true]',
                $this->runPhp($script, ['disable_functions' => $disabled]),
                "disable_functions={$disabled}",
            );
        }
    }

    private function run1(string $command): string
    {
        $pool = new ProcessPool(1, 10);
        $pool->submit($command, 'job');

        return $pool->run()['job'];
    }

    /** @param array<string, string> $settings */
    private function runPhp(string $script, array $settings): string
    {
        $options = [];
        foreach ($settings as $name => $value) {
            array_push($options, '-d', "{$name}={$value}");
        }

        return $this->run1(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY,
            ...$options,
            '-r', $script,
            '--', dirname(__DIR__, 3) . '/vendor/autoload.php',
        ])) . ' 2>&1');
    }

    /** @return list<string> */
    private function survivors(string $duration): array
    {
        $alive = [];
        exec('ps -A -o pid= -o stat= -o args=', $processes);
        foreach ($processes as $process) {
            // Zombies are dead: they only wait for init to collect them.
            if (str_contains($process, $duration) && preg_match('/^\s*(\d+)\s+[^Z\s]/', $process, $m) === 1) {
                $alive[] = $process;
                exec('kill -KILL ' . $m[1] . ' 2>/dev/null');
            }
        }

        return $alive;
    }
}
