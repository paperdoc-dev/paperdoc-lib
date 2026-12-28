<?php

declare(strict_types=1);

namespace Paperdoc\Ocr;

use Paperdoc\Support\Cast;

/**
 * Manages a pool of concurrent shell processes via proc_open + stream_select.
 *
 * Launches up to $maxWorkers processes simultaneously, monitors their stdout
 * using non-blocking I/O, and returns results keyed by submission order.
 */
class ProcessPool
{
    private int $maxWorkers;

    private int $timeout;

    private bool $singleThreaded;

    /** @var list<array{command: string, key: string}> */
    private array $queue = [];

    /** @var array<string, int|null> */
    private array $exitCodes = [];

    /**
     * @param int  $maxWorkers     Max concurrent processes
     * @param int  $timeout        Timeout per process in seconds (0 = no limit)
     * @param bool $singleThreaded Restrict each worker to one OpenMP thread, so that
     *                             $maxWorkers workers do not compete for the same cores
     */
    public function __construct(int $maxWorkers = 4, int $timeout = 60, bool $singleThreaded = true)
    {
        $this->maxWorkers = max(1, $maxWorkers);
        $this->timeout = $timeout;
        $this->singleThreaded = $singleThreaded;
    }

    /**
     * Whether this host lets PHP start and supervise processes.
     *
     * A function listed in disable_functions is undefined: calling it is a fatal error.
     */
    public static function isSupported(): bool
    {
        return function_exists('proc_open')
            && function_exists('proc_get_status')
            && function_exists('proc_terminate')
            && function_exists('proc_close');
    }

    /**
     * Add a command to the pool queue.
     *
     * @param string $command Shell command to execute
     * @param string $key     Unique key to identify this job in results
     */
    public function submit(string $command, string $key): void
    {
        $this->queue[] = ['command' => $command, 'key' => $key];
    }

    /**
     * Execute all queued commands with bounded concurrency.
     *
     * A command that fails, times out or cannot be started yields '' —
     * getExitCodes() tells these cases apart.
     *
     * @return array<string, string> key => stdout output
     *
     * @throws \RuntimeException on process failure
     */
    public function run(): array
    {
        $this->exitCodes = [];

        if ($this->queue === []) {
            return [];
        }

        $results = [];
        $pending = $this->queue;
        $this->queue = [];

        /** @var array<int, array{proc: resource, pipes: array<int, resource>, key: string, started: float}> $active */
        $active = [];
        /** @var array<int, string> $outputs */
        $outputs = [];
        $nextId = 0;

        while ($pending !== [] || $active !== []) {
            // Fill worker slots
            while ($pending !== [] && count($active) < $this->maxWorkers) {
                $job = array_shift($pending);
                $proc = $this->startProcess($job['command']);

                if ($proc === null) {
                    $results[$job['key']] = '';
                    $this->exitCodes[$job['key']] = null;

                    continue;
                }

                $active[$nextId] = [
                    'proc'    => $proc['process'],
                    'pipes'   => $proc['pipes'],
                    'key'     => $job['key'],
                    'started' => microtime(true),
                ];
                $outputs[$nextId] = '';
                $nextId++;
            }

            if ($active === []) {
                break;
            }

            // Build read set from stdout pipes
            $readStreams = [];
            $streamMap = [];
            foreach ($active as $id => $worker) {
                $stream = $worker['pipes'][1];
                if (is_resource($stream)) {
                    $readStreams[] = $stream;
                    $streamMap[(int) $stream] = $id;
                }
            }

            if ($readStreams !== []) {
                $write = null;
                $except = null;
                $changed = @stream_select($readStreams, $write, $except, 0, 50_000);

                if ($changed !== false && $changed > 0) {
                    foreach ($readStreams as $stream) {
                        $id = $streamMap[(int) $stream];
                        $chunk = fread($stream, 65536);
                        if ($chunk !== false && $chunk !== '') {
                            $outputs[$id] .= $chunk;
                        }
                    }
                }
            }

            // Check for completed or timed-out processes
            foreach ($active as $id => $worker) {
                $status = proc_get_status($worker['proc']);
                $elapsed = microtime(true) - $worker['started'];
                $timedOut = $this->timeout > 0 && $elapsed > $this->timeout;

                if ($status['running'] && ! $timedOut) {
                    continue;
                }

                if ($timedOut && $status['running']) {
                    $this->terminate($worker['proc'], $status['pid']);
                } else {
                    // Process finished normally: drain remaining output
                    $stdout = $worker['pipes'][1];
                    stream_set_blocking($stdout, true);
                    $remaining = stream_get_contents($stdout);
                    if ($remaining !== false && $remaining !== '') {
                        $outputs[$id] .= $remaining;
                    }
                }

                fclose($worker['pipes'][1]);
                proc_close($worker['proc']);

                $results[$worker['key']] = $timedOut
                    ? ''
                    : $this->filterOutput($outputs[$id] ?? '');
                $this->exitCodes[$worker['key']] = $timedOut ? null : $status['exitcode'];
                unset($active[$id], $outputs[$id]);
            }
        }

        return $results;
    }

    public function getQueueSize(): int
    {
        return count($this->queue);
    }

    /**
     * Exit code of every job of the last run(); null = timed out or could not be started.
     *
     * @return array<string, int|null>
     */
    public function getExitCodes(): array
    {
        return $this->exitCodes;
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}|null
     */
    private function startProcess(string $command): ?array
    {
        if (! self::isSupported()) {
            return null;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            // Nobody reads stderr: a pipe would block the worker once its buffer is full.
            // Not ['file', '/dev/null']: open_basedir would forbid it.
            2 => ['null'],
        ];

        // The array given to proc_open() replaces the environment, and $_ENV is empty under the
        // variables_order of the stock php.ini: without getenv() workers lose PATH, HOME, TESSDATA_PREFIX…
        $env = getenv();
        foreach ($_ENV as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $env[$key] = (string) $value;
            }
        }
        if ($this->singleThreaded) {
            $env['OMP_THREAD_LIMIT'] = '1';
            $env['OMP_NUM_THREADS'] = '1';
        }

        $process = proc_open($command, $descriptors, $pipes, null, $env);

        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        unset($pipes[0]);

        stream_set_blocking($pipes[1], false);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * Stop a worker together with everything it started.
     *
     * proc_open() runs a command string through `sh -c`, and proc_terminate() only signals that
     * shell: the program itself would keep running, reparented to init.
     *
     * @param resource $process
     */
    private function terminate($process, int $pid): void
    {
        // Listed first: once the shell is dead nothing links its children to it.
        $descendants = self::descendantsOf($pid);

        proc_terminate($process, 15);
        self::signal($descendants, 15);
        usleep(10_000);

        $descendants = array_values(array_unique([
            ...$descendants,
            ...self::descendantsOf($pid, ...$descendants),
        ]));

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
        self::signal($descendants, 9);
    }

    /**
     * Process ids of all the descendants of the given processes.
     *
     * @return list<int>
     */
    private static function descendantsOf(int ...$pids): array
    {
        $children = [];
        foreach (self::parentIds() as $pid => $parent) {
            $children[$parent][] = $pid;
        }

        $found = [];
        while ($pids !== []) {
            foreach ($children[array_pop($pids)] ?? [] as $child) {
                if (! in_array($child, $found, true)) {
                    $found[] = $child;
                    $pids[] = $child;
                }
            }
        }

        return $found;
    }

    /**
     * @return array<int, int> process id => parent process id
     */
    private static function parentIds(): array
    {
        $parents = [];

        // /proc/<pid>/task/<pid>/children would be direct but depends on a kernel build option.
        foreach (@glob('/proc/[0-9]*/stat') ?: [] as $file) {
            // "pid (command) state ppid …" — the command may itself hold spaces and parentheses.
            $stat = Cast::asString(@file_get_contents($file));
            if (preg_match('/^(\d+) .*\) \S (\d+) /s', $stat, $m) === 1) {
                $parents[(int) $m[1]] = (int) $m[2];
            }
        }

        if ($parents === [] && PHP_OS_FAMILY !== 'Windows' && function_exists('exec')) {
            exec('ps -A -o pid= -o ppid= 2>/dev/null', $lines);
            foreach ($lines as $line) {
                if (preg_match('/^\s*(\d+)\s+(\d+)/', $line, $m) === 1) {
                    $parents[(int) $m[1]] = (int) $m[2];
                }
            }
        }

        return $parents;
    }

    /**
     * @param list<int> $pids
     */
    private static function signal(array $pids, int $signal): void
    {
        if ($pids === []) {
            return;
        }

        if (function_exists('posix_kill')) {
            foreach ($pids as $pid) {
                posix_kill($pid, $signal);
            }
        } elseif (function_exists('exec')) {
            exec(sprintf('kill -%d %s 2>/dev/null', $signal, implode(' ', $pids)));
        }
    }

    private function filterOutput(string $output): string
    {
        $lines = explode("\n", $output);
        $filtered = array_filter($lines, fn (string $line) =>
            trim($line) !== ''
            && ! str_starts_with($line, 'Corrupt JPEG data')
            && ! str_starts_with($line, 'Warning:')
        );

        return trim(implode("\n", $filtered));
    }

    /**
     * Detect the number of CPU cores available.
     */
    public static function detectCpuCores(): int
    {
        if (PHP_OS_FAMILY === 'Linux') {
            // Unreadable, with a warning, under open_basedir
            $content = Cast::asString(@file_get_contents('/proc/cpuinfo'));
            $count = substr_count($content, 'processor');
            if ($count > 0) {
                return $count;
            }
        }

        if (! function_exists('exec')) {
            return 4;
        }

        $output = [];
        $code = 0;
        exec('nproc 2>/dev/null', $output, $code);
        if ($code === 0 && $output !== []) {
            return max(1, (int) $output[0]);
        }

        return 4;
    }
}
