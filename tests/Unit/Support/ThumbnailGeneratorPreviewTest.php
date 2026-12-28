<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Previews drawn without LibreOffice.
 */
#[RequiresPhpExtension('gd')]
class ThumbnailGeneratorPreviewTest extends TestCase
{
    use StubsThumbnailConverters;

    /** Width of a grid of two columns: 2 × 60 pixels and a margin of 16 on each side. */
    private const TWO_COLUMNS = 152;

    /* ---------------------------------------------------------------
     | Embedded thumbnail
     |--------------------------------------------------------------- */

    /** @return array<string, array{int, int, bool, array{int, int}}> size, palette, expected size */
    public static function usableThumbnails(): array
    {
        return [
            'page' => [256, 362, false, [212, 300]],
            'slide' => [256, 144, false, [256, 144]],
            'page with a palette' => [256, 362, true, [212, 300]],
        ];
    }

    /**
     * The top of a page is a blank margin.
     *
     * @param positive-int    $width
     * @param positive-int    $height
     * @param array{int, int} $expected
     */
    #[DataProvider('usableThumbnails')]
    public function test_the_thumbnail_of_a_package_is_used(int $width, int $height, bool $palette, array $expected): void
    {
        $page = imagecreatetruecolor($width, $height);
        imagefill($page, 0, 0, 0xFFFFFF);

        for ($y = intdiv($height, 5); $y < $height - 30; $y += 9) {
            imagefilledrectangle($page, 30, $y, $width - 40 - $y % 25, $y + 3, $y % 2 === 0 ? 0x333333 : 0x3366AA);
        }

        if ($palette) {
            imagetruecolortopalette($page, false, 16);
        }

        $result = $this->thumbnailOfDocxWith($this->encode($page));

        $this->assertSame($expected, [$result['width'] ?? null, $result['height'] ?? null]);
    }

    /** @return array<string, array{int}> */
    public static function blankThumbnails(): array
    {
        return ['white' => [0xFFFFFF], 'black' => [0x000000]];
    }

    #[DataProvider('blankThumbnails')]
    public function test_a_blank_thumbnail_is_replaced_by_a_preview(int $color): void
    {
        $page = imagecreatetruecolor(256, 362);
        imagefill($page, 0, 0, $color);

        $result = $this->thumbnailOfDocxWith($this->encode($page));

        $this->assertSame([300, 300], [$result['width'] ?? null, $result['height'] ?? null]);
    }

    /* ---------------------------------------------------------------
     | CSV
     |--------------------------------------------------------------- */

    /** @return array<string, array{string, int}> content, rows drawn */
    public static function twoColumnFiles(): array
    {
        $utf16 = static fn (string $encoding): string => mb_convert_encoding("a,b\n1,2\n", $encoding, 'UTF-8');

        return [
            'few lines' => ["a,b\n1,2\n", 2],
            'more lines than are drawn' => [str_repeat("a,b\n", 500), 20],
            'line break in a cell' => ["\"a\nb,c,d\",b\n1,2\n", 2],
            'blank lines' => ["\n\na,b\n\n1,2\n\n", 2],
            'byte order mark before a quote' => ["\xEF\xBB\xBF\"a,z\",b\n1,2\n", 2],
            'UTF-16 little endian' => ["\xFF\xFE" . $utf16('UTF-16LE'), 2],
            'UTF-16 big endian' => ["\xFE\xFF" . $utf16('UTF-16BE'), 2],
            'carriage returns only' => ["a,b\r1,2\r", 2],
            'carriage returns, and a line feed in a cell' => ["a,\"b\nc\"\r1,2\r3,4\r", 3],
            'line feeds, and a carriage return in a cell' => ["a,\"b\rc\"\n1,2\n", 2],
        ];
    }

    #[DataProvider('twoColumnFiles')]
    public function test_a_csv_preview_has_the_columns_and_rows_of_the_file(string $content, int $rows): void
    {
        $result = $this->previewCsv($content);

        // Header (24), two margins (16) and rows of 18 pixels.
        $this->assertSame(
            [self::TWO_COLUMNS, 56 + $rows * 18],
            [$result['width'] ?? null, $result['height'] ?? null],
        );
    }

    /** The sample that is read ends in the middle of a letter. */
    public function test_a_long_csv_with_carriage_returns_is_drawn_like_a_short_one(): void
    {
        $row = "été,çà,là\r";
        $this->assertNotTrue(mb_check_encoding(substr(str_repeat($row, 40_000), 0, 262_144), 'UTF-8'));

        $this->assertSamePicture(
            $this->previewCsv(str_repeat($row, 30))['data'] ?? 'no preview',
            $this->previewCsv(str_repeat($row, 40_000))['data'] ?? 'no preview',
        );
    }

    public function test_a_csv_without_a_line_break_is_not_read_whole(): void
    {
        $this->assertSame('152x74', $this->runPhp(
            <<<'PHP'
                $file = fopen($dir . '/data.csv', 'w');
                fwrite($file, 'a,"');
                for ($i = 0; $i < 40; $i++) {
                    fwrite($file, str_repeat('x,', 500_000));
                }
                fclose($file);
                $size = ThumbnailGenerator::fromFile($dir . '/data.csv');
                echo $size['width'], 'x', $size['height'];
                PHP,
            ['memory_limit' => '16M'],
        ));
    }

    public function test_a_csv_preview_raises_no_diagnostic(): void
    {
        $diagnostics = [];
        set_error_handler(static function (int $level, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });

        try {
            $this->assertNotNull($this->previewCsv("a,b\n1,2\n"));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $diagnostics);
    }

    /* ---------------------------------------------------------------
     | Text
     |--------------------------------------------------------------- */

    /** @return array<string, array{string, string}> text, the text it is drawn like */
    public static function transliteratedTexts(): array
    {
        return [
            'letters the font lacks' => ['Où était la forêt, là ? Sa sœur Ñuñez, Ærø', 'Ou était la foret, la ? Sa soeur Nunez, AEro'],
            'punctuation' => ['L’été « ici » – “là”…', 'L\'été " ici " - "la"...'],
            'decomposed accents' => ["De\u{301}ja\u{300} vu", 'Deja vu'],
            'invisible characters' => ["co\u{AD}ope\u{200B}ration", 'cooperation'],
            'another script' => ['日本 ok', '?? ok'],
        ];
    }

    #[DataProvider('transliteratedTexts')]
    public function test_what_the_font_lacks_is_drawn_with_what_it_has(string $text, string $likeText): void
    {
        $this->assertSamePicture($this->previewText($likeText), $this->previewText($text));
        $this->assertSamePicture($this->previewCell($likeText), $this->previewCell($text));
    }

    public function test_an_accented_letter_takes_one_character(): void
    {
        $plain = $this->previewText('Societe Generale');
        $accented = $this->previewText('Société Générale');

        $this->assertNotSame(md5($plain), md5($accented));
        $this->assertNotSame(md5($this->previewText('Soci?t? G?n?rale')), md5($accented));
        $this->assertSame($this->inkWidth($plain), $this->inkWidth($accented));
    }

    public function test_a_line_is_wrapped_by_characters(): void
    {
        // 44 characters fit on a line of a preview 300 pixels wide.
        $this->assertSame(1, $this->inkLines($this->previewText(str_repeat('é', 44))));
        $this->assertSame(2, $this->inkLines($this->previewText(str_repeat('é', 45))));
    }

    /** The limit falls in the middle of a letter of two bytes. */
    public function test_a_text_is_not_cut_in_the_middle_of_a_character(): void
    {
        $this->assertSamePicture($this->previewText('a' . str_repeat('é', 3000)), $this->previewText('a' . str_repeat('é', 6000)));
        $this->assertSamePicture($this->previewCell('a' . str_repeat('é', 20)), $this->previewCell('a' . str_repeat('é', 200)));
    }

    /** @return array<string, array{string}> the same file in other encodings */
    public static function encodedFiles(): array
    {
        return [
            'Windows-1252' => ["\xE9t\xE9,b\n"],
            'UTF-8 with a mark' => ["\xEF\xBB\xBFété,b\n"],
            'UTF-16 little endian' => ["\xFF\xFE" . mb_convert_encoding("été,b\n", 'UTF-16LE', 'UTF-8')],
            'UTF-16 big endian' => ["\xFE\xFF" . mb_convert_encoding("été,b\n", 'UTF-16BE', 'UTF-8')],
        ];
    }

    #[DataProvider('encodedFiles')]
    public function test_a_csv_is_drawn_the_same_whatever_its_encoding(string $content): void
    {
        $this->assertSamePicture(
            $this->previewCsv("été,b\n")['data'] ?? 'no preview',
            $this->previewCsv($content)['data'] ?? 'no preview',
        );
    }

    public function test_the_substitute_character_of_the_application_is_kept(): void
    {
        $previous = mb_substitute_character();

        try {
            mb_substitute_character('none');
            $drawn = $this->previewText('日本 ok');
            $this->assertSame('none', mb_substitute_character());
        } finally {
            mb_substitute_character($previous);
        }

        $this->assertSamePicture($this->previewText('?? ok'), $drawn);
    }

    /* ---------------------------------------------------------------
     | Fixtures
     |--------------------------------------------------------------- */

    /** @return array{data: string, mimeType: string, width: int, height: int}|null */
    private function thumbnailOfDocxWith(string $thumbnail): ?array
    {
        $this->writeDocx('A paragraph.', ['docProps/thumbnail.jpeg' => $thumbnail]);

        return ThumbnailGenerator::fromFile($this->dir . '/document.docx');
    }

    private function previewText(string $text): string
    {
        $this->writeDocx($text);

        return ThumbnailGenerator::fromFile($this->dir . '/document.docx')['data'] ?? 'no preview';
    }

    private function previewCell(string $text): string
    {
        return $this->previewCsv("{$text};\n")['data'] ?? 'no preview';
    }

    private function assertSamePicture(string $expected, string $actual): void
    {
        // Two hashes: a difference between two files is not readable.
        $this->assertSame(md5($expected), md5($actual));
    }

    /** @return array{data: string, mimeType: string, width: int, height: int}|null */
    private function previewCsv(string $content): ?array
    {
        file_put_contents($this->dir . '/data.csv', $content);

        return ThumbnailGenerator::fromFile($this->dir . '/data.csv', 1000, 1000);
    }

    /** @param array<string, string> $parts */
    private function writeDocx(string $text, array $parts = []): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->dir . '/document.docx', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t>' . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p></w:body></w:document>');

        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    private function encode(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** Lines of text of 14 pixels that are not blank, under the header of the preview. */
    private function inkLines(string $png): int
    {
        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);
        $lines = 0;

        for ($top = 40; $top + 14 < imagesy($image) - 3; $top += 14) {
            for ($i = 0; $i < 14 * 260; $i++) {
                if ((imagecolorat($image, 16 + $i % 260, $top + intdiv($i, 260)) & 0xFF) < 200) {
                    $lines++;

                    break;
                }
            }
        }

        return $lines;
    }

    /** Right-most pixel column with text, under the header of the preview. */
    private function inkWidth(string $png): int
    {
        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);

        for ($x = imagesx($image) - 3; $x > 2; $x--) {
            for ($y = 30; $y < imagesy($image) - 3; $y++) {
                if ((imagecolorat($image, $x, $y) & 0xFF) < 200) {
                    return $x;
                }
            }
        }

        return 0;
    }
}
