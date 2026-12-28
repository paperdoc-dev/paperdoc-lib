<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Enum\Format;
use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * A file whose name does not tell its format: an upload under the name PHP
 * gave it, an object of a storage.
 */
class ThumbnailGeneratorFormatTest extends TestCase
{
    use StubsThumbnailConverters;

    /** @return array<string, array{string}> */
    public static function formats(): array
    {
        return ['pdf' => ['pdf'], 'png' => ['png'], 'docx' => ['docx'], 'csv' => ['csv'], 'tsv' => ['tsv']];
    }

    #[RequiresPhpExtension('gd')]
    #[RequiresPhpExtension('zip')]
    #[DataProvider('formats')]
    public function test_a_file_without_an_extension_is_drawn_like_one_that_has_it(string $format): void
    {
        $named = "{$this->dir}/upload.{$format}";
        $upload = "{$this->dir}/phpAbC123";

        match ($format) {
            'pdf' => file_put_contents($named, $this->pdf('BT /F1 12 Tf (A line long enough to be worth a preview) Tj ET')),
            'png' => file_put_contents($named, $this->png(400, 200)),
            'docx' => $this->zip($named, ['word/document.xml' => '<document xmlns="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><body><p><r><t>Text</t></r></p></body></document>']),
            default => file_put_contents($named, "a,b\tc\n1,2\t3\n"),
        };
        copy($named, $upload);

        $expected = ThumbnailGenerator::fromFile($named);
        $this->assertNotNull($expected);
        $this->assertNull(ThumbnailGenerator::fromFile($upload));
        $this->assertSame($expected, ThumbnailGenerator::fromFile($upload, format: $format));
        $this->assertSame($expected, ThumbnailGenerator::fromFile($upload, format: '.' . strtoupper($format)));
        $this->assertSame(ThumbnailGenerator::fromFileDataUri($named), ThumbnailGenerator::fromFileDataUri($upload, format: $format));
        $this->assertSame(base64_encode($expected['data']), ThumbnailGenerator::fromFileBase64($upload, format: $format));
    }

    #[RequiresPhpExtension('gd')]
    public function test_the_format_can_be_a_case_of_the_enum(): void
    {
        file_put_contents($this->dir . '/phpAbC123', "a,b\n1,2\n");

        $this->assertNotNull(ThumbnailGenerator::fromFile($this->dir . '/phpAbC123', format: Format::CSV));
    }

    public function test_an_unknown_format_has_no_thumbnail(): void
    {
        file_put_contents($this->dir . '/data.csv', "a,b\n1,2\n");

        $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/data.csv', format: 'exe'));
        $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/data.csv', format: '../../x'));
    }

    /**
     * The import filter and the removal of what a page refers to go
     * together: one without the other would open the page as it is.
     *
     * @return array<string, array{string, string, string, bool}> name, format, filter, whether a cleaned copy is opened
     */
    public static function names(): array
    {
        return [
            'no extension' => ['phpAbC123', 'html', 'HTML (StarWriter)', true],
            'another extension' => ['page.txt', 'html', 'HTML (StarWriter)', true],
            'extension of a page' => ['page.html', 'txt', 'Text', false],
        ];
    }

    #[DataProvider('names')]
    public function test_libreoffice_is_told_the_same_format(string $name, string $format, string $filter, bool $cleaned): void
    {
        $this->installCommand('soffice', 'for document; do :; done; cp "$document" "$DIR/opened"');
        $page = '<body background="file:///srv/secret.png"><p>Text';
        file_put_contents("{$this->dir}/{$name}", $page);

        ThumbnailGenerator::fromFile("{$this->dir}/{$name}", format: $format);

        [$call] = $this->calls('soffice');
        $this->assertContains("--infilter={$filter}", $call);
        $this->assertSame($cleaned ? '<body><p>Text' : $page, file_get_contents($this->dir . '/opened'));
    }
}
