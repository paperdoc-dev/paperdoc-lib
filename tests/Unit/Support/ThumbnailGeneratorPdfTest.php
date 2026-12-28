<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * What is handed to ImageMagick and Ghostscript for a file named .pdf, and
 * the preview made without them.
 */
class ThumbnailGeneratorPdfTest extends TestCase
{
    use LimitsMemory;
    use StubsThumbnailConverters;

    /** Writes page-<resolution>.png, when the test made one, where it is told to. */
    private const GHOSTSCRIPT = <<<'SH'
        for a in "$@"; do case "$a" in -sOutputFile=*) out=${a#-sOutputFile=};; -r*) r=${a#-r};; esac; done
        if [ -f "$DIR/page-$r.png" ]; then cp "$DIR/page-$r.png" "$out"; fi
        SH;

    /* ---------------------------------------------------------------
     | External renderers
     |--------------------------------------------------------------- */

    /**
     * Both programs choose a decoder from the content: an SVG can include
     * any file of the server, PostScript is a program.
     *
     * @return array<string, array{string}>
     */
    public static function filesThatAreNotPdf(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="100"><rect width="90" height="50" fill="red"/></svg>';
        $ps = "<</PageSize [200 100]>> setpagedevice 10 10 50 50 rectfill showpage\n";

        return [
            'SVG' => [$svg],
            'SVG with a PDF header in a comment' => ["<!-- %PDF-1.4 -->{$svg}"],
            'PostScript' => ["%!PS\n{$ps}"],
            'PostScript with a PDF header in a comment' => ["%!PS\n%PDF-1.4\n{$ps}"],
            'PNG header' => ["\x89PNG\r\n\x1a\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('filesThatAreNotPdf')]
    public function test_a_file_that_is_not_a_pdf_is_not_rendered(string $content): void
    {
        $this->installCommand('gs', self::GHOSTSCRIPT);
        file_put_contents($this->dir . '/page-150.png', $this->pngHeader(1, 1));
        file_put_contents($this->dir . '/invoice.pdf', $content);

        $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/invoice.pdf'));
        $this->assertSame([], $this->calls('gs'));
    }

    /** The same, with the programs of the machine: nothing else can decode the file either. */
    #[RequiresPhpExtension('imagick')]
    #[DataProvider('filesThatAreNotPdf')]
    public function test_imagemagick_does_not_choose_another_decoder(string $content): void
    {
        $this->useSystemConverters();
        file_put_contents($this->dir . '/invoice.pdf', $content);

        $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/invoice.pdf'));
    }

    #[RequiresPhpExtension('gd')]
    public function test_ghostscript_runs_in_its_sandbox(): void
    {
        $this->installCommand('gs', self::GHOSTSCRIPT);
        file_put_contents($this->dir . '/page-5.png', $this->png(4, 2));
        file_put_contents($this->dir . '/page-150.png', $this->png(120, 60));
        file_put_contents($this->dir . '/report.pdf', $this->pdf('0 0 50 50 re f'));

        $result = ThumbnailGenerator::fromFile($this->dir . '/report.pdf', page: 2);

        $this->assertSame([120, 60], [$result['width'] ?? null, $result['height'] ?? null]);
        foreach ($this->ghostscriptCalls() as $call) {
            $this->assertContains('-dSAFER', $call);
            $this->assertContains('-dFirstPage=3', $call);
            $this->assertSame($this->dir . '/report.pdf', end($call));
        }
    }

    public function test_a_file_name_is_not_an_option_of_ghostscript(): void
    {
        $this->installCommand('gs', self::GHOSTSCRIPT);
        file_put_contents($this->dir . '/-dNOSAFER.pdf', $this->pdf('0 0 50 50 re f'));
        $cwd = (string) getcwd();
        chdir($this->dir);

        try {
            ThumbnailGenerator::fromFile('-dNOSAFER.pdf');
        } finally {
            chdir($cwd);
        }

        [$call] = $this->ghostscriptCalls();
        $this->assertSame($this->dir . '/-dNOSAFER.pdf', end($call));
    }

    /** The page would be 30 000 pixels wide at the usual resolution. */
    #[RequiresPhpExtension('gd')]
    public function test_a_page_too_large_to_decode_is_rendered_smaller(): void
    {
        $this->installCommand('gs', self::GHOSTSCRIPT);
        file_put_contents($this->dir . '/page-5.png', $this->pngHeader(1000, 1000));
        file_put_contents($this->dir . '/page-36.png', $this->png(100, 50));
        file_put_contents($this->dir . '/plan.pdf', $this->pdf('0 0 50 50 re f'));

        $this->assertSame(100, ThumbnailGenerator::fromFile($this->dir . '/plan.pdf')['width'] ?? null);
        $arguments = array_merge(...$this->ghostscriptCalls());
        $this->assertSame(['-r5', '-r36'], self::options($arguments, '-r'));

        foreach (self::options($arguments, '-sOutputFile=') as $output) {
            $this->assertFileDoesNotExist(substr($output, strlen('-sOutputFile=')));
        }
    }

    /** It prints a line for each thing it does not find, a compressed page can ask for millions. */
    #[RequiresPhpExtension('gd')]
    public function test_the_messages_of_ghostscript_are_not_kept_in_memory(): void
    {
        $this->installCommand('gs', 'case "$*" in *-sstdout=%stderr*) ;; *) head -c 100000000 /dev/zero;; esac' . "\n" . self::GHOSTSCRIPT);
        file_put_contents($this->dir . '/page-5.png', $this->png(4, 2));
        file_put_contents($this->dir . '/page-150.png', $this->png(120, 60));
        file_put_contents($this->dir . '/report.pdf', $this->pdf('/X Do'));

        $this->assertSame('120', $this->runPhp(
            "echo json_encode(ThumbnailGenerator::fromFile(\$dir . '/report.pdf')['width'] ?? null);",
            ['memory_limit' => '64M'],
        ));
    }

    /** ImageMagick has Ghostscript render the page, then holds it in memory PHP does not count. */
    #[RequiresPhpExtension('imagick')]
    public function test_imagemagick_is_not_given_a_page_too_large_to_decode(): void
    {
        $this->installCommand('gs', 'exec gs "$@"');
        file_put_contents($this->dir . '/small.pdf', $this->pdf('0 0 50 50 re f'));
        file_put_contents($this->dir . '/plan.pdf', $this->pdf('0 0 50 50 re f', mediaBox: '0 0 3370 3370'));

        try {
            (new \Imagick())->pingImage("pdf:{$this->dir}/small.pdf[0]");
        } catch (\ImagickException) {
            $this->markTestSkipped('ImageMagick does not read PDF here.');
        }

        $memoryLimit = (string) ini_get('memory_limit');
        $this->leaveMemory(100);

        try {
            $this->assertSame(300, ThumbnailGenerator::fromFile($this->dir . '/plan.pdf')['width'] ?? null);
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }

        $resolutions = self::options(array_merge(...$this->calls('gs')), '-r');
        $this->assertContains('-r36x36', $resolutions);
        $this->assertNotContains('-r150x150', $resolutions);
    }

    /**
     * The calls made by the library, not those ImageMagick makes to read a PDF.
     *
     * @return non-empty-list<list<string>>
     */
    private function ghostscriptCalls(): array
    {
        $calls = array_values(array_filter(
            $this->calls('gs'),
            static fn (array $call): bool => in_array('-sDEVICE=png16m', $call, true),
        ));

        if ($calls === []) {
            $this->fail('Ghostscript was not called.');
        }

        return $calls;
    }

    /**
     * @param  list<string> $arguments
     * @return list<string> the arguments that start like that
     */
    private static function options(array $arguments, string $start): array
    {
        return array_values(array_filter($arguments, static fn (string $argument): bool => str_starts_with($argument, $start)));
    }

    /* ---------------------------------------------------------------
     | Preview without a renderer
     |--------------------------------------------------------------- */

    #[RequiresPhpExtension('gd')]
    public function test_the_text_of_a_compressed_page_is_previewed(): void
    {
        file_put_contents($this->dir . '/text.pdf', $this->pdf(
            (string) gzcompress('BT /F1 12 Tf (A line long enough to be worth a preview) Tj ET'),
            '/Filter /FlateDecode',
        ));

        $this->assertSame(300, ThumbnailGenerator::fromFile($this->dir . '/text.pdf')['width'] ?? null);
    }

    /**
     * A drawing of several megabytes under a line of text.
     *
     * @return array<string, array{bool}>
     */
    public static function streamEncodings(): array
    {
        return ['compressed' => [true], 'not compressed' => [false]];
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('streamEncodings')]
    public function test_the_beginning_of_a_very_large_page_is_previewed(bool $compressed): void
    {
        $page = 'BT /F1 12 Tf (A line long enough to be worth a preview) Tj ET ' . str_repeat("1 1 m 9 9 l S\n", 400_000);
        file_put_contents($this->dir . '/plan.pdf', $compressed
            ? $this->pdf((string) gzcompress($page), '/Filter /FlateDecode')
            : $this->pdf($page));

        $this->assertSame(300, ThumbnailGenerator::fromFile($this->dir . '/plan.pdf')['width'] ?? null);
    }

    #[RequiresPhpExtension('gd')]
    public function test_text_outside_a_well_formed_stream_is_previewed(): void
    {
        file_put_contents($this->dir . '/text.pdf', "%PDF-1.4\nstream\rBT (A line long enough) Tj ET\rendstream BT (to be worth a preview) Tj ET");

        $this->assertSame(300, ThumbnailGenerator::fromFile($this->dir . '/text.pdf')['width'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function hostileStreams(): array
    {
        return [
            'inflates to 300 MB' => ['inflate(300_000_000, "\0")'],
            'a million empty strings' => ['inflate(4_000_000, "()Tj")'],
            'a million empty strings in an array' => ['"[" . str_repeat("()", 1_500_000) . "] TJ"'],
            'a million strings never closed' => ['str_repeat("(", 1_000_000) . ")"'],
            'a million strings closed once' => ['str_repeat("(", 1_000_000) . ") x Tj"'],
            'a million paragraphs' => ['gzcompress("(" . str_repeat("a\n\n", 1_000_000) . ") Tj")'],
            'millions of paragraphs, not compressed' => ['"(" . str_repeat("a\n\n", 3_000_000) . ") Tj"'],
            'a string of 15 MB, not compressed' => ['"BT (" . str_repeat("word ", 3_000_000) . ") Tj ET"'],
            'millions of empty strings in each of 60 streams' => [
                'implode("\nendstream\nstream\n", array_fill(0, 60, gzcompress(str_repeat("[" . str_repeat("()", 1000) . "]TJ ", 2000))))',
            ],
        ];
    }

    #[DataProvider('hostileStreams')]
    public function test_a_hostile_stream_does_not_exhaust_the_process(string $content): void
    {
        $script = <<<'PHP'
            function inflate(int $bytes, string $with): string {
                $context = deflate_init(ZLIB_ENCODING_DEFLATE);
                $data = '';
                for ($chunk = str_repeat($with, intdiv(1_000_000, strlen($with))); $bytes > 0; $bytes -= strlen($chunk)) {
                    $data .= deflate_add($context, $chunk, ZLIB_NO_FLUSH);
                }
                return $data . deflate_add($context, '', ZLIB_FINISH);
            }
            PHP;
        $script .= "\nfile_put_contents(\$dir . '/bomb.pdf', \"%PDF-1.4\\n1 0 obj\\n<<>>\\nstream\\n\" . {$content} . \"\\nendstream\\nendobj\\n\");"
            . "\nThumbnailGenerator::fromFile(\$dir . '/bomb.pdf');\necho 'alive';";

        // Without its compiler PCRE takes the time a pattern really asks for.
        $this->assertSame('alive', $this->runPhp($script, ['memory_limit' => '64M', 'max_execution_time' => '20', 'pcre.jit' => '0']));
    }

    public function test_a_pdf_larger_than_the_memory_is_not_read(): void
    {
        $file = fopen($this->dir . '/scan.pdf', 'w');
        $this->assertNotFalse($file);
        fwrite($file, "%PDF-1.4\n");
        ftruncate($file, 100_000_000);
        fclose($file);

        $this->assertSame('null', $this->runPhp(
            "echo json_encode(ThumbnailGenerator::fromFile(\$dir . '/scan.pdf'));",
            ['memory_limit' => '64M'],
        ));
    }
}
