<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Image, Section};
use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Ocr\{OcrManager, OcrTimeoutException, ProcessPool, TesseractOcrProcessor};

/**
 * How the tesseract binary is called and supervised — always a stub, never the real engine.
 */
class TesseractCommandTest extends TestCase
{
    /** Prints its arguments one per line, so that a test sees exactly what the shell passed. */
    private const PRINT_ARGUMENTS = 'printf "%s\n" "$@"';

    private string $dir;

    private string $image;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('exec') || ! ProcessPool::isSupported()) {
            $this->markTestSkipped('Needs a POSIX shell, exec() and proc_open().');
        }

        $this->dir = sys_get_temp_dir() . '/paperdoc_tess_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->image = $this->dir . '/page.png';
        file_put_contents($this->image, 'png');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function test_binary_under_a_path_with_spaces_and_quotes_runs(): void
    {
        $processor = new TesseractOcrProcessor($this->stub('echo "Hello reader"', "OCR Tools/it's here/tesseract"));

        $this->assertTrue($processor->isAvailable());
        $this->assertSame('Hello reader', $processor->recognize($this->image));

        $pool = new ProcessPool(1, 10);
        $pool->submit($processor->buildCommand($this->image), 'page');
        $this->assertSame('Hello reader', $pool->run()['page']);
    }

    public function test_script_detection_runs_a_binary_under_a_path_with_spaces(): void
    {
        $processor = new TesseractOcrProcessor($this->stub(
            'echo "Orientation in degrees: 180"; echo "Script: Cyrillic"; echo "Script confidence: 7.5"',
            'OCR Tools/tesseract',
        ));

        $this->assertSame(
            ['orientation' => 180, 'script' => 'Cyrillic', 'confidence' => 7.5],
            $processor->detectScript($this->image),
        );
    }

    public function test_file_name_starting_with_a_dash_is_not_an_option(): void
    {
        $processor = new TesseractOcrProcessor($this->stub(self::PRINT_ARGUMENTS));

        $this->assertSame(['./--help', 'stdout', '-l', 'eng'], $this->arguments($processor->buildCommand('--help')));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function options(): array
    {
        return [
            'flag and value'          => ['--psm 6', ['--psm', '6']],
            'double-quoted value'     => ['--tessdata-dir "/opt/my data"', ['--tessdata-dir', '/opt/my data']],
            'single-quoted value'     => ["-c tessedit_char_whitelist='0123 €'", ['-c', 'tessedit_char_whitelist=0123 €']],
            'escaped space'           => ['--tessdata-dir /opt/my\ data', ['--tessdata-dir', '/opt/my data']],
            'command separator'       => ['--psm 6; echo injected', ['--psm', '6;', 'echo', 'injected']],
            'command substitution'    => ['$(echo injected) `echo injected`', ['$(echo', 'injected)', '`echo', 'injected`']],
            'redirection'             => ['> /dev/null', ['>', '/dev/null']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('options')]
    public function test_options_are_passed_as_arguments_never_as_shell_code(string $option, array $expected): void
    {
        $processor = new TesseractOcrProcessor($this->stub(self::PRINT_ARGUMENTS), [$option]);

        $this->assertSame(
            [$this->image, 'stdout', '-l', 'fra', ...$expected],
            $this->arguments($processor->buildCommand($this->image, 'fra')),
        );
    }

    #[DataProvider('timeouts')]
    public function test_failure_reports_the_reason_given_by_tesseract(int $timeout): void
    {
        $trace = $this->dir . '/stderr';
        $processor = (new TesseractOcrProcessor($this->stub(
            // Only where /proc exists; elsewhere the trace is empty and the last assertion moot.
            '[ -e /proc/$$/fd/2 ] && readlink /proc/$$/fd/2 > ' . escapeshellarg($trace) . "\n"
            . 'echo "Error opening data file /usr/share/tessdata/zzz.traineddata" >&2; exit 1',
        )))->withTimeout($timeout);

        try {
            $processor->recognize($this->image, 'zzz');
            $this->fail('A failing engine must throw.');
        } catch (PaperdocException $e) {
            $this->assertSame(
                'Tesseract a échoué (code 1) : Error opening data file /usr/share/tessdata/zzz.traineddata',
                $e->getMessage(),
            );
        }

        $this->assertFileDoesNotExist(trim((string) @file_get_contents($trace)), 'The error file is removed.');
    }

    #[DataProvider('timeouts')]
    public function test_recognized_text_is_the_same_with_and_without_a_timeout(int $timeout): void
    {
        $processor = (new TesseractOcrProcessor($this->stub(
            'echo "Warning: Invalid resolution"; echo "First line  "; echo; echo "Second line"; printf "\f"',
        )))->withTimeout($timeout);

        $this->assertSame("First line\nSecond line", $processor->recognize($this->image));
    }

    /** @return array<string, array{int}> */
    public static function timeouts(): array
    {
        return ['no timeout' => [0], 'timeout' => [10]];
    }

    public function test_timeout_bounds_recognition_and_script_detection(): void
    {
        $processor = (new TesseractOcrProcessor($this->stub('sleep 6; echo late')))->withTimeout(1);

        $start = microtime(true);
        try {
            $processor->recognize($this->image);
            $this->fail('A hung engine must throw.');
        } catch (OcrTimeoutException $e) {
            $this->assertStringContainsString('1 s', $e->getMessage());
        }
        $this->assertNull($processor->detectScript($this->image));
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    public function test_with_timeout_leaves_the_original_untouched(): void
    {
        $processor = new TesseractOcrProcessor($this->stub('sleep 1.2; echo done'));

        $this->assertNotSame($processor, $processor->withTimeout(1));
        $this->assertSame('done', $processor->recognize($this->image));
    }

    public function test_manager_applies_its_process_timeout_to_every_path(): void
    {
        $processor = new TesseractOcrProcessor($this->stub('sleep 6; echo late'));
        $section = new Section('scan');
        $section->addElement(Image::fromData('png', 'image/png'));

        $manager = new OcrManager($processor, 'eng', 0.1, null, 2, 1);
        $this->assertSame($processor, $manager->getProcessor());

        $start = microtime(true);
        $this->assertSame('', $manager->processSection($section));
        $this->assertLessThan(3.0, microtime(true) - $start);

        // Language detection reads the first image before the pool does.
        $manager = new OcrManager($processor, 'auto', 0.1, null, 2, 1);
        $start = microtime(true);
        $this->assertSame([''], $manager->processSections([$section]));
        $this->assertLessThan(4.0, microtime(true) - $start);
    }

    public function test_available_languages(): void
    {
        $calls = $this->dir . '/calls';
        $processor = new TesseractOcrProcessor($this->stub(
            'echo x >> ' . escapeshellarg($calls) . "\n"
            . 'if [ "$1 $2 $3" = "--psm 1 --list-langs" ]; then'
            . ' printf "List of available languages (3):\neng\nscript/Latin\nchi_sim\n"; fi',
        ), ['--psm 1']);

        $processor->availableLanguages();
        $this->assertSame(['eng', 'script/Latin', 'chi_sim'], $processor->availableLanguages());
        $this->assertSame("x\n", file_get_contents($calls), 'The list is asked for once.');
    }

    public function test_available_languages_printed_on_stderr_by_tesseract_3(): void
    {
        $processor = new TesseractOcrProcessor($this->stub('printf "List of available languages (2):\neng\nfra\n" >&2'));

        $this->assertSame(['eng', 'fra'], $processor->availableLanguages());
    }

    public function test_available_languages_is_empty_when_the_engine_cannot_tell(): void
    {
        $this->assertSame([], (new TesseractOcrProcessor($this->stub('echo text')))->availableLanguages());
        $this->assertSame([], (new TesseractOcrProcessor($this->dir . '/missing'))->availableLanguages());
    }

    public function test_engine_installed_later_is_noticed(): void
    {
        $processor = new TesseractOcrProcessor($this->dir . '/later');
        $this->assertFalse($processor->isAvailable());

        $this->stub('echo text', 'later');
        $this->assertTrue($processor->isAvailable());
    }

    public function test_disabled_process_functions_mean_ocr_is_unavailable(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            [, , $binary, $image] = $argv;
            $processor = new Paperdoc\Ocr\TesseractOcrProcessor($binary);
            $section = new Paperdoc\Document\Section('scan');
            $section->addElement(Paperdoc\Document\Image::fromData('png', 'image/png'));
            try {
                $text = $processor->recognize($image);
            } catch (Paperdoc\Exceptions\PaperdocException $e) {
                $text = 'PaperdocException';
            }
            echo json_encode([
                $processor->isAvailable(),
                $text,
                $processor->detectScript($image),
                $processor->availableLanguages(),
                (new Paperdoc\Ocr\OcrManager($processor))->processSections([$section]),
            ]);
            PHP;
        $binary = $this->stub('echo "Hello reader of this page"');

        $expected = [
            'exec,shell_exec,proc_open,popen,passthru,system' => '[false,"PaperdocException",null,[],[""]]',
            'exec' => '[true,"Hello reader of this page",null,[],["Hello reader of this page"]]',
        ];
        foreach ($expected as $disabled => $json) {
            exec(implode(' ', array_map(escapeshellarg(...), [
                PHP_BINARY, '-d', "disable_functions={$disabled}", '-r', $script, '--',
                dirname(__DIR__, 3) . '/vendor/autoload.php', $binary, $this->image,
            ])) . ' 2>&1', $output);
            $this->assertSame($json, implode("\n", $output), "disable_functions={$disabled}");
            $output = [];
        }
    }

    private function stub(string $body, string $name = 'tesseract'): string
    {
        $path = $this->dir . '/' . $name;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0755);

        return $path;
    }

    /** @return list<string> */
    private function arguments(string $command): array
    {
        exec($command, $output, $exitCode);
        $this->assertSame(0, $exitCode, $command);

        return $output;
    }
}
