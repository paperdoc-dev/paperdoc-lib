<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * Decides which external converters ThumbnailGenerator finds: none until a
 * test installs a stand-in, whatever the machine has.
 *
 * PATH is reduced to a directory of the test; a stand-in is a shell script
 * that records how it was called.
 */
trait StubsThumbnailConverters
{
    private string $dir;

    private string|false $originalPath = false;

    #[Before]
    protected function hideConverters(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_thumb_' . bin2hex(random_bytes(8));
        mkdir($this->dir . '/bin', 0700, true);

        $this->originalPath = getenv('PATH');
        putenv('PATH=' . $this->dir . '/bin');
    }

    #[After]
    protected function restoreConverters(): void
    {
        $this->useSystemConverters();

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->dir);
    }

    private function useSystemConverters(): void
    {
        putenv($this->originalPath === false ? 'PATH' : 'PATH=' . $this->originalPath);
    }

    /**
     * Installs a stand-in for a command: its arguments go to calls(), then
     * the given shell script runs (`$DIR` is the directory of the test).
     */
    private function installCommand(string $name, string $script = ''): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The stand-ins are shell scripts.');
        }

        $file = $this->dir . '/bin/' . $name;
        file_put_contents($file, "#!/bin/sh\nPATH=/usr/bin:/bin\nDIR=" . escapeshellarg($this->dir) . "\n"
            . "{ for a in \"\$@\"; do printf '%s\\n' \"\$a\"; done; echo '--'; } >> \"\$DIR/{$name}.calls\"\n"
            . $script . "\n");
        chmod($file, 0700);
    }

    /**
     * @return list<list<string>> the arguments of every call of a stand-in
     */
    private function calls(string $name): array
    {
        $log = @file_get_contents($this->dir . "/{$name}.calls");

        if ($log === false) {
            return [];
        }

        return array_map(
            static fn (string $call): array => explode("\n", rtrim($call, "\n")),
            array_slice(explode("--\n", $log), 0, -1),
        );
    }

    /**
     * Runs a script (`$dir` is the directory of the test) in a PHP process
     * of its own.
     *
     * @param array<string, string> $settings php.ini settings
     */
    private function runPhp(string $script, array $settings): string
    {
        $file = $this->dir . '/script.php';
        file_put_contents($file, sprintf(
            "<?php\nrequire %s;\nuse Paperdoc\\Support\\ThumbnailGenerator;\n\$dir = __DIR__;\n%s",
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            $script,
        ));

        // PHP writes its errors to the standard output here. The other one only
        // has what the shell says of ImageMagick's own converters ("gs: not found").
        $command = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0'];

        foreach ($settings as $name => $value) {
            array_push($command, '-d', "{$name}={$value}");
        }

        exec(implode(' ', array_map(escapeshellarg(...), [...$command, $file])) . ' 2>/dev/null', $output);

        return implode("\n", $output);
    }

    /** @param array<string, string> $parts name of an entry => content */
    private function zip(string $file, array $parts): void
    {
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    /** A PNG of one colour, or of noise when it has to look like a picture. */
    private function png(int $width, int $height, bool $noise = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 70, 130, 180));

        for ($y = 0; $noise && $y < $height; $y++) {
            imageline($image, 0, $y, $width, $y, (int) imagecolorallocate($image, $y * 7 % 256, $y * 13 % 256, $y * 29 % 256));
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** The header of a PNG that declares a canvas, and nothing to fill it. */
    private function pngHeader(int $width, int $height): string
    {
        $ihdr = 'IHDR' . pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr))
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
    }

    /** A one-page PDF whose content stream is given. */
    private function pdf(string $content, string $streamEntries = '', string $mediaBox = '0 0 200 100'): string
    {
        $objects = [
            '<</Type /Catalog /Pages 2 0 R>>',
            '<</Type /Pages /Kids [3 0 R] /Count 1>>',
            "<</Type /Page /Parent 2 0 R /MediaBox [{$mediaBox}] /Contents 4 0 R /Resources <</Font <</F1 5 0 R>>>>>>",
            '<</Length ' . strlen($content) . " {$streamEntries}>>\nstream\n{$content}\nendstream",
            '<</Type /Font /Subtype /Type1 /BaseFont /Helvetica>>',
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";

        foreach ($objects as $i => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
        }

        return $pdf . "xref\n0 6\n{$xref}trailer\n<</Size 6 /Root 1 0 R>>\nstartxref\n" . strlen($pdf) . "\n%%EOF";
    }
}
