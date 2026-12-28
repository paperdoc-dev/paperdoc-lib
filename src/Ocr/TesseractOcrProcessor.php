<?php

declare(strict_types=1);

namespace Paperdoc\Ocr;

use Paperdoc\Contracts\OcrProcessorInterface;
use Paperdoc\Exceptions\PaperdocException;

class TesseractOcrProcessor implements OcrProcessorInterface
{
    private const DISCARD_STDERR = '2>/dev/null';

    /**
     * Binaries already located, per PATH. Only hits are remembered: a long-running
     * worker must notice an engine that is installed later.
     *
     * @var array<string, true>
     */
    private static array $located = [];

    private string $binary;

    /** @var string[] */
    private array $extraOptions;

    private int $timeout = 0;

    /** @var list<string>|null */
    private ?array $languages = null;

    /**
     * @param string   $binary       Path to the tesseract binary
     * @param string[] $extraOptions Additional CLI flags (e.g. ['--psm 3']). Values holding spaces
     *                               are quoted as in a shell, but nothing is ever expanded.
     */
    public function __construct(string $binary = 'tesseract', array $extraOptions = [])
    {
        $this->binary = $binary;
        $this->extraOptions = $extraOptions;
    }

    /**
     * Copy of this processor whose tesseract processes are stopped after the given
     * number of seconds (0 = no limit).
     */
    public function withTimeout(int $seconds): static
    {
        $processor = clone $this;
        $processor->timeout = max(0, $seconds);

        return $processor;
    }

    public function buildCommand(string $imagePath, string $language = 'eng'): string
    {
        return sprintf(
            '%s %s stdout -l %s %s %s',
            escapeshellarg($this->binary),
            self::pathArgument($imagePath),
            escapeshellarg($language),
            $this->optionArguments(),
            self::DISCARD_STDERR,
        );
    }

    public function recognize(string $imagePath, string $language = 'eng'): string
    {
        if (! file_exists($imagePath) || ! is_readable($imagePath)) {
            throw new PaperdocException("Image introuvable ou illisible : {$imagePath}");
        }

        if (! $this->isAvailable()) {
            throw new PaperdocException(
                "Tesseract n'est pas installé ou introuvable. "
                . "Installez-le via : apt install tesseract-ocr tesseract-ocr-{$language}"
            );
        }

        $command = $this->buildCommand($imagePath, $language);

        // Tesseract explains its failures (typically a missing language pack) on stderr only.
        $errorFile = @tempnam(sys_get_temp_dir(), 'paperdoc_ocr_');
        if ($errorFile !== false && str_ends_with($command, self::DISCARD_STDERR)) {
            $command = substr($command, 0, -strlen(self::DISCARD_STDERR)) . '2>' . escapeshellarg($errorFile);
        }

        try {
            [$output, $exitCode] = $this->execute($command);
            $errors = $errorFile !== false && $exitCode !== 0 ? (string) @file_get_contents($errorFile) : '';
        } finally {
            if ($errorFile !== false) {
                @unlink($errorFile);
            }
        }

        if ($exitCode === null) {
            throw $this->timeout > 0
                ? new OcrTimeoutException("Tesseract n'a pas répondu dans le délai de {$this->timeout} s")
                : new PaperdocException("Tesseract n'a pas pu être lancé");
        }

        if ($exitCode !== 0) {
            $reason = array_slice(self::textLines($output . "\n" . $errors), 0, 5);

            throw new PaperdocException(
                "Tesseract a échoué (code {$exitCode}) : " . implode("\n", $reason)
            );
        }

        $lines = array_filter(self::textLines($output), fn (string $line) =>
            ! str_starts_with($line, 'Corrupt JPEG data')
            && ! str_starts_with($line, 'Warning:')
        );

        return trim(implode("\n", $lines));
    }

    public function isAvailable(): bool
    {
        if (! ProcessPool::isSupported() && ! function_exists('exec')) {
            return false;
        }

        $key = getenv('PATH') . "\0" . $this->binary;
        if (! isset(self::$located[$key])) {
            [, $exitCode] = $this->execute(
                sprintf('command -v %s %s', escapeshellarg($this->binary), self::DISCARD_STDERR),
            );
            if ($exitCode !== 0) {
                return false;
            }
            self::$located[$key] = true;
        }

        return true;
    }

    /**
     * Language packs this engine can load ('eng', 'fra', 'osd'…); empty when it cannot tell.
     *
     * @return list<string>
     */
    public function availableLanguages(): array
    {
        if ($this->languages !== null) {
            return $this->languages;
        }

        if (! $this->isAvailable()) {
            return [];
        }

        // Tesseract 3 prints the list on stderr.
        [$output] = $this->execute(
            sprintf('%s %s --list-langs 2>&1', escapeshellarg($this->binary), $this->optionArguments()),
        );

        $languages = [];
        if (preg_match('/^List of available languages/m', $output) === 1) {
            foreach (self::textLines($output) as $line) {
                if (preg_match('/^[\w.\/-]+$/', $line) === 1) {
                    $languages[] = $line;
                }
            }
        }

        return $this->languages = $languages;
    }

    public function detectScript(string $imagePath): ?array
    {
        if (! file_exists($imagePath) || ! $this->isAvailable()) {
            return null;
        }

        [$output, $exitCode] = $this->execute(sprintf(
            '%s %s - --psm 0 %s',
            escapeshellarg($this->binary),
            self::pathArgument($imagePath),
            self::DISCARD_STDERR,
        ));

        if ($exitCode !== 0) {
            return null;
        }

        $result = [];
        foreach (self::textLines($output) as $line) {
            if (preg_match('/Script:\s*(.+)/i', $line, $m)) {
                $result['script'] = trim($m[1]);
            }
            if (preg_match('/Script confidence:\s*([\d.]+)/i', $line, $m)) {
                $result['confidence'] = (float) $m[1];
            }
            if (preg_match('/Orientation in degrees:\s*(\d+)/i', $line, $m)) {
                $result['orientation'] = (int) $m[1];
            }
        }

        return $result ?: null;
    }

    // ──────────────────────────────────────────────────────────────
    //  Command line
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{string, int|null} Output and exit code; null when the command was stopped
     *                                 by the timeout or could not be started
     */
    private function execute(string $command): array
    {
        if (ProcessPool::isSupported() && ($this->timeout > 0 || ! function_exists('exec'))) {
            $pool = new ProcessPool(1, $this->timeout, false);
            $pool->submit($command, 'tesseract');
            $output = $pool->run()['tesseract'];

            return [$output, $pool->getExitCodes()['tesseract']];
        }

        exec($command, $lines, $exitCode);

        return [implode("\n", $lines), $exitCode];
    }

    /**
     * The non-blank lines of a command's output; the form feed tesseract ends a page with is blank.
     *
     * @return list<string>
     */
    private static function textLines(string $output): array
    {
        $lines = array_map(fn (string $line) => rtrim($line, " \t\r\0\x0B\f"), explode("\n", $output));

        return array_values(array_filter($lines, fn (string $line) => trim($line) !== ''));
    }

    private static function pathArgument(string $path): string
    {
        // Tesseract would read a file name starting with a dash as an option.
        return escapeshellarg(str_starts_with($path, '-') ? './' . $path : $path);
    }

    /**
     * The extra options, split into words the way a shell does, each one safe to interpolate.
     */
    private function optionArguments(): string
    {
        $arguments = [];

        foreach ($this->extraOptions as $option) {
            preg_match_all('/(?:"[^"]*"|\'[^\']*\'|\\\\.|\S)+/s', $option, $words);

            foreach ($words[0] as $word) {
                $word = (string) preg_replace('/"([^"]*)"|\'([^\']*)\'|\\\\(.)/s', '$1$2$3', $word);
                $arguments[] = preg_match('/^[\w.,:\/=+@%-]+$/D', $word) === 1 ? $word : escapeshellarg($word);
            }
        }

        return implode(' ', $arguments);
    }
}
