<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Support\Archive;
use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Previews of DOCX, XLSX and PPTX packages that do not play by the rules.
 */
#[RequiresPhpExtension('gd')]
class ThumbnailGeneratorPackageTest extends TestCase
{
    use StubsThumbnailConverters;

    private const W = 'xmlns="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    private const S = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    private const A = 'xmlns="http://schemas.openxmlformats.org/drawingml/2006/main"';

    protected function tearDown(): void
    {
        Archive::setMaxEntryBytes(Archive::DEFAULT_MAX_ENTRY_BYTES);
    }

    /**
     * One package per format, `%s` being where its text goes.
     *
     * @return array<string, array{string, array<string, string>, string}> extension, parts, part with the text
     */
    public static function packages(): array
    {
        return [
            'docx' => ['docx', ['word/document.xml' => '<document ' . self::W . '><body><p><r><t>%s</t></r></p></body></document>'], 'word/document.xml'],
            'pptx' => ['pptx', ['ppt/slides/slide1.xml' => '<sld ' . self::A . '><p><r><t>%s</t></r></p></sld>'], 'ppt/slides/slide1.xml'],
            'xlsx, sheet' => ['xlsx', ['xl/worksheets/sheet1.xml' => '<worksheet ' . self::S . '><sheetData><row><c r="A1"><v>%s</v></c></row></sheetData></worksheet>'], 'xl/worksheets/sheet1.xml'],
            'xlsx, shared strings' => ['xlsx', [
                'xl/worksheets/sheet1.xml' => '<worksheet ' . self::S . '><sheetData><row><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>',
                'xl/sharedStrings.xml' => '<sst ' . self::S . '><si><t>%s</t></si></sst>',
            ], 'xl/sharedStrings.xml'],
        ];
    }

    /** @param array<string, string> $parts */
    #[DataProvider('packages')]
    public function test_an_oversized_part_is_not_read(string $extension, array $parts, string $part): void
    {
        $parts[$part] = str_replace('%s', str_repeat('text ', 1000), $parts[$part]);
        $file = $this->writePackage($extension, $parts);
        $this->assertNotNull(ThumbnailGenerator::fromFile($file));

        Archive::setMaxEntryBytes(1000);

        $this->assertNull(ThumbnailGenerator::fromFile($file));
    }

    /**
     * A few hundred bytes that expand to a gigabyte when the text is read.
     *
     * @param array<string, string> $parts
     */
    #[DataProvider('packages')]
    public function test_a_part_with_a_document_type_is_refused(string $extension, array $parts, string $part): void
    {
        $parts[$part] = '<!DOCTYPE x [<!ENTITY big "' . str_repeat('A', 50_000) . '">]>'
            . str_replace('%s', str_repeat('&big;', 20_000), $parts[$part]);
        $this->writePackage($extension, $parts);

        $this->assertSame('null', $this->runPhp(
            "echo json_encode(ThumbnailGenerator::fromFile(\$dir . '/upload.{$extension}'));",
            ['memory_limit' => '64M'],
        ));
    }

    /**
     * Fifty kilobytes that hold far more than a preview shows.
     *
     * @return array<string, array{string, string, string}> package, text, width of the preview
     */
    public static function endlessParts(): array
    {
        return [
            'paragraphs of a document' => ['docx', '%s</t></r></p>' . str_repeat('<p><r><t>ab</t></r></p>', 500_000) . '<p><r><t>', '300'],
            'text of a paragraph' => ['docx', str_repeat('a ', 6_000_000), '300'],
            'paragraphs of a slide' => ['pptx', '%s</t></r></p>' . str_repeat('<p><t>ab</t></p>', 600_000) . '<p><r><t>', '300'],
            'text of a slide' => ['pptx', str_repeat('a ', 6_000_000), '300'],
            'shared strings of a workbook' => ['xlsx, shared strings', '%s</t></si>' . str_repeat('<si/>', 2_400_000) . '<si><t>', '92'],
        ];
    }

    #[DataProvider('endlessParts')]
    public function test_only_what_a_preview_shows_is_kept(string $package, string $text, string $width): void
    {
        [$extension, $parts, $part] = self::packages()[$package];
        $parts[$part] = str_replace('%s', str_replace('%s', 'First', $text), $parts[$part]);
        $this->writePackage($extension, $parts);

        $this->assertSame($width, $this->runPhp(
            "echo json_encode(ThumbnailGenerator::fromFile(\$dir . '/upload.{$extension}')['width'] ?? null);",
            ['memory_limit' => '64M', 'max_execution_time' => '20'],
        ));
    }

    /** Eight characters are drawn, whatever the length of the text. */
    public function test_a_long_text_shown_in_every_cell_takes_no_time(): void
    {
        $row = '<row>' . implode('', array_map(static fn (string $c): string => "<c r=\"{$c}1\" t=\"s\"><v>0</v></c>", range('A', 'H'))) . '</row>';
        $this->writePackage('xlsx', [
            'xl/worksheets/sheet1.xml' => '<worksheet ' . self::S . '><sheetData>' . str_repeat($row, 20) . '</sheetData></worksheet>',
            'xl/sharedStrings.xml' => '<sst ' . self::S . '><si><t>' . str_repeat('word ', 5_000_000) . '</t></si></sst>',
        ]);

        $this->assertSame('300', $this->runPhp(
            "echo json_encode(ThumbnailGenerator::fromFile(\$dir . '/upload.xlsx')['width'] ?? null);",
            ['memory_limit' => '128M', 'max_execution_time' => '4'],
        ));
    }

    public function test_the_text_of_a_shared_string_is_shown(): void
    {
        $sheet = static fn (string $cells): string => '<worksheet ' . self::S . "><sheetData><row>{$cells}</row></sheetData></worksheet>";
        $strings = '<sst ' . self::S . '><si><t>no</t></si><si><r><t>yes</t></r><r><t> 1</t></r></si><si><t>no</t></si></sst>';

        $shared = ThumbnailGenerator::fromFile($this->writePackage('xlsx', [
            'xl/worksheets/sheet1.xml' => $sheet('<c r="A1" t="s"><v>1</v></c><c r="B1"><v>1</v></c><c r="C1" t="s"><v>7</v></c>'),
            'xl/sharedStrings.xml' => $strings,
        ]));
        $plain = ThumbnailGenerator::fromFile($this->writePackage('xlsx', [
            'xl/worksheets/sheet1.xml' => $sheet('<c r="A1"><v>yes 1</v></c><c r="B1"><v>1</v></c><c r="C1"><v>7</v></c>'),
        ]));

        $this->assertNotNull($shared);
        $this->assertSame($plain, $shared);
    }

    /** @return array<string, array{string, string}> targets of the first sheet and of the shared strings */
    public static function workbookTargets(): array
    {
        return [
            'relative' => ['worksheets/sheet7.xml', 'strings/table.xml'],
            'from the root of the package' => ['/xl/worksheets/sheet7.xml', '/xl/strings/table.xml'],
            'through another folder' => ['./worksheets/sheet7.xml', '../xl/strings/table.xml'],
        ];
    }

    /** The number in the name of a sheet is not its place among the tabs. */
    #[DataProvider('workbookTargets')]
    public function test_the_first_tab_of_a_workbook_is_shown(string $sheet, string $strings): void
    {
        $r = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $cells = static fn (string $cells): string => '<worksheet ' . self::S . "><sheetData><row>{$cells}</row></sheetData></worksheet>";
        $workbook = ThumbnailGenerator::fromFile($this->writePackage('xlsx', [
            'xl/workbook.xml' => '<workbook ' . self::S . " xmlns:r=\"{$r}\"><sheets><sheet name=\"Chart\" r:id=\"r4\"/>"
                . '<sheet name="Last made" r:id="r2"/><sheet name="First made" r:id="r1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . "<Relationship Id=\"r1\" Type=\"{$r}/worksheet\" Target=\"worksheets/sheet1.xml\"/>"
                . "<Relationship Id=\"r2\" Type=\"{$r}/worksheet\" Target=\"{$sheet}\"/>"
                . "<Relationship Id=\"r3\" Type=\"{$r}/sharedStrings\" Target=\"{$strings}\"/>"
                . "<Relationship Id=\"r4\" Type=\"{$r}/chartsheet\" Target=\"chartsheets/sheet1.xml\"/></Relationships>",
            'xl/worksheets/sheet1.xml' => $cells('<c r="A1"><v>other</v></c>'),
            'xl/worksheets/sheet7.xml' => $cells('<c r="A1" t="s"><v>0</v></c><c r="B1"><v>2</v></c>'),
            'xl/strings/table.xml' => '<sst ' . self::S . '><si><t>text</t></si></sst>',
        ]));
        $plain = ThumbnailGenerator::fromFile($this->writePackage('xlsx', [
            'xl/worksheets/sheet1.xml' => $cells('<c r="A1"><v>text</v></c><c r="B1"><v>2</v></c>'),
        ]));

        $this->assertNotNull($plain);
        $this->assertSame($plain, $workbook);
    }

    public function test_an_oversized_thumbnail_is_replaced_by_a_preview(): void
    {
        $file = $this->writePackage('docx', [
            'word/document.xml' => '<document ' . self::W . '><body><p><r><t>Text</t></r></p></body></document>',
            'docProps/thumbnail.png' => $this->png(200, 100, true),
        ]);
        $thumbnail = ThumbnailGenerator::fromFile($file);
        $this->assertSame(100, $thumbnail['height'] ?? null);

        Archive::setMaxEntryBytes(200);

        $preview = ThumbnailGenerator::fromFile($file);
        $this->assertSame(300, $preview['height'] ?? null);
    }

    public function test_a_thumbnail_is_found_through_the_relationships(): void
    {
        $file = $this->writePackage('docx', [
            '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/thumbnail" Target="/media/preview.png"/>'
                . '</Relationships>',
            'media/preview.png' => $this->png(200, 100, true),
        ]);

        $this->assertSame(100, ThumbnailGenerator::fromFile($file)['height'] ?? null);
    }

    /** The last column of a worksheet is XFD. */
    public function test_a_cell_outside_the_worksheet_is_left_out(): void
    {
        $file = $this->writePackage('xlsx', [
            'xl/worksheets/sheet1.xml' => '<worksheet ' . self::S . '><sheetData>'
                . '<row><c r="A1"><v>1</v></c><c r="B1"><v>2</v></c><c r="ZZZZZ1"><v>3</v></c><c r="ZZZZZZZZZZZZZZZZZ1"><v>4</v></c></row>'
                . '</sheetData></worksheet>',
        ]);

        // Two columns of 60 pixels between margins of 16.
        $this->assertSame(152, ThumbnailGenerator::fromFile($file)['width'] ?? null);
    }

    /** @param array<string, string> $parts */
    private function writePackage(string $extension, array $parts): string
    {
        $file = "{$this->dir}/upload.{$extension}";
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $file;
    }
}
