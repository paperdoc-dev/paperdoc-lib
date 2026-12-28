<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Image;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Parsers\XlsxParser;
use Paperdoc\Support\Archive;
use Paperdoc\Tests\Support\BuildsXlsxWorkbooks;

/**
 * How XlsxParser finds and reads the parts of the package: where the
 * sheets are, and what happens when a part cannot be trusted.
 */
class XlsxParserPackageTest extends TestCase
{
    use BuildsXlsxWorkbooks;

    private const ROWS = [['id', 'name'], ['1', 'Alice']];

    private const SHEET = '<row r="1"><c r="A1" t="inlineStr"><is><t>id</t></is></c><c r="B1" t="inlineStr"><is><t>name</t></is></c></row>'
        . '<row r="2"><c r="A2"><v>1</v></c><c r="B2" t="inlineStr"><is><t>Alice</t></is></c></row>';

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/paperdoc_xlsx_package_' . uniqid() . '.xlsx';
    }

    protected function tearDown(): void
    {
        Archive::setMaxEntryBytes(Archive::DEFAULT_MAX_ENTRY_BYTES);
        @unlink($this->path);
    }

    /* -------------------------------------------------------------
     | Relationship targets
     | ------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string}>
     */
    public static function sheetTargets(): iterable
    {
        yield 'relative to xl/' => ['worksheets/sheet1.xml'];
        // What openpyxl, and therefore pandas.to_excel(), writes.
        yield 'from the package root' => ['/xl/worksheets/sheet1.xml'];
        yield 'with a current-directory segment' => ['./worksheets/sheet1.xml'];
        yield 'with a parent segment' => ['../xl/worksheets/sheet1.xml'];
        yield 'from the root, with dot segments' => ['/xl/worksheets/../worksheets/./sheet1.xml'];
    }

    #[DataProvider('sheetTargets')]
    public function test_sheet_is_found_whatever_the_form_of_its_relationship_target(string $target): void
    {
        $this->writeWorkbook(['xl/_rels/workbook.xml.rels' => $this->relationshipTo($target)]);

        $document = (new XlsxParser())->parse($this->path);

        $this->assertSame(['Sales' => self::ROWS], $this->xlsxGrids($document));
    }

    public function test_sheet_whose_part_is_missing_is_skipped(): void
    {
        $this->writeWorkbook(['xl/_rels/workbook.xml.rels' => $this->relationshipTo('worksheets/elsewhere.xml')]);

        $this->assertSame([], (new XlsxParser())->parse($this->path)->getSections());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sharedStringsTargets(): iterable
    {
        yield 'the usual name' => ['sharedStrings.xml', 'xl/sharedStrings.xml'];
        yield 'another case' => ['SharedStrings.xml', 'xl/SharedStrings.xml'];
        yield 'another directory' => ['strings/table1.xml', 'xl/strings/table1.xml'];
        yield 'from the package root' => ['/xl/table1.xml', 'xl/table1.xml'];
    }

    #[DataProvider('sharedStringsTargets')]
    public function test_shared_strings_are_found_through_their_relationship(string $target, string $part): void
    {
        $this->writeWorkbook([
            'xl/_rels/workbook.xml.rels' => $this->xlsxRelationships(
                $this->xlsxSheetRelationship('rId1', 'worksheets/sheet1.xml')
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="' . $target . '"/>',
            ),
            $part => $this->sharedStrings('Name', 'Alice'),
            'xl/worksheets/sheet1.xml' => $this->xlsxSheet(self::TWO_SHARED_STRINGS),
        ]);

        $this->assertSame(['Sales' => [['Name'], ['Alice']]], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    public function test_shared_strings_without_a_relationship_are_found_under_their_usual_name(): void
    {
        $this->writeWorkbook([
            'xl/sharedStrings.xml' => $this->sharedStrings('Name', 'Alice'),
            'xl/worksheets/sheet1.xml' => $this->xlsxSheet(self::TWO_SHARED_STRINGS),
        ]);

        $this->assertSame(['Sales' => [['Name'], ['Alice']]], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    /**
     * Workbooks whose first tab is not the first part, as after a tab was
     * moved: only the relationships tell which data goes with which name.
     */
    public function test_sheets_keep_their_data_whatever_the_order_of_the_tabs(): void
    {
        $this->writeReorderedWorkbook();

        $this->assertSame(['Sales' => [['SALES']], 'Costs' => [['COSTS']]], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function uselessRelationships(): iterable
    {
        $sheets = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="worksheets/sheet2.xml"/>';

        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'cut short' => ['<?xml version="1.0"?>' . $sheets];
        yield 'with a document type' => ['<?xml version="1.0"?><!DOCTYPE Relationships>' . $sheets . '</Relationships>'];
        yield 'about none of the sheets' => ['<?xml version="1.0"?>' . str_replace('rId', 'other', $sheets) . '</Relationships>'];
    }

    #[DataProvider('uselessRelationships')]
    public function test_data_of_a_sheet_is_never_given_to_another(?string $relationships): void
    {
        $this->writeReorderedWorkbook($relationships);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('xl/_rels/workbook.xml.rels');

        (new XlsxParser())->parse($this->path);
    }

    public function test_sheet_without_a_relationship_does_not_borrow_the_data_of_another(): void
    {
        // A module sheet of Excel 5 is still listed, without any part.
        $this->writeXlsx($this->path, ['Costs' => self::costs(), 'Sales' => self::sales()], [
            'xl/workbook.xml' => $this->workbook('<sheet name="Costs" sheetId="1" r:id="rId1"/><sheet name="Module1" sheetId="3" r:id=""/><sheet name="Sales" sheetId="2" r:id="rId2"/>'),
        ]);

        $this->assertSame(['Costs' => [['COSTS']], 'Sales' => [['SALES']]], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    public function test_only_sheet_of_a_workbook_is_read_without_its_relationships(): void
    {
        $this->writeZip($this->path, [
            'xl/workbook.xml' => $this->workbook('<sheet name="Sales" sheetId="1" r:id="rId1"/>'),
            'xl/worksheets/sheet1.xml' => $this->xlsxSheet(self::SHEET),
        ]);

        $this->assertSame(['Sales' => self::ROWS], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    /* -------------------------------------------------------------
     | Parts that cannot be read
     | ------------------------------------------------------------- */

    public function test_shared_strings_declaring_an_entity_are_refused_instead_of_expanded(): void
    {
        // 100 kB entity referenced 4 000 times: 400 MB of text in a
        // package of a little more than 1 kB.
        $bomb = '<?xml version="1.0"?><!DOCTYPE sst [<!ENTITY big "' . str_repeat('A', 100_000) . '">]>'
            . '<sst xmlns="' . self::XLSX_NS . '"><si><t>' . str_repeat('&big;', 4_000) . '</t></si></sst>';

        $this->writeWorkbook([
            'xl/sharedStrings.xml' => $bomb,
            'xl/worksheets/sheet1.xml' => $this->xlsxSheet('<row r="1"><c r="A1" t="s"><v>0</v></c></row>'),
        ]);

        $this->assertLessThan(8_192, filesize($this->path));

        try {
            (new XlsxParser())->parse($this->path);
            $this->fail('A ParserException was expected.');
        } catch (ParserException $e) {
            $this->assertStringContainsString('xl/sharedStrings.xml', $e->getMessage());
        }
    }

    public function test_sheet_declaring_a_document_type_is_refused(): void
    {
        $this->writeWorkbook([
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><!DOCTYPE worksheet [<!ENTITY e "boom">]>'
                . '<worksheet xmlns="' . self::XLSX_NS . '"><sheetData><row r="1"><c r="A1" t="str"><v>&e;</v></c></row></sheetData></worksheet>',
        ]);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('xl/worksheets/sheet1.xml');

        (new XlsxParser())->parse($this->path);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableContent(): iterable
    {
        foreach (['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml'] as $part) {
            yield "{$part}: empty" => [$part, ''];
            yield "{$part}: cut short" => [$part, '<?xml version="1.0"?><worksheet xmlns="' . self::XLSX_NS . '"><sheetData><row r="1"><c r="A1"><v>4'];
        }
    }

    #[DataProvider('unreadableContent')]
    public function test_workbook_or_sheet_that_cannot_be_read_is_reported_not_skipped(string $part, string $content): void
    {
        $this->writeWorkbook([$part => $content]);

        try {
            (new XlsxParser())->parse($this->path);
            $this->fail('A ParserException was expected: the document would come back empty or wrong.');
        } catch (ParserException $e) {
            $this->assertStringContainsString($part, $e->getMessage());
        }
    }

    public function test_unreadable_shared_strings_are_reported_by_the_cell_that_needs_them(): void
    {
        $this->writeWorkbook([
            'xl/sharedStrings.xml' => '',
            'xl/worksheets/sheet1.xml' => $this->xlsxSheet('<row r="1"><c r="A1" t="s"><v>0</v></c></row>'),
        ]);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('xl/sharedStrings.xml');

        (new XlsxParser())->parse($this->path);
    }

    public function test_missing_shared_strings_are_reported_instead_of_showing_their_positions(): void
    {
        $this->writeWorkbook(['xl/worksheets/sheet1.xml' => $this->xlsxSheet(self::TWO_SHARED_STRINGS)]);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('xl/sharedStrings.xml');

        (new XlsxParser())->parse($this->path);
    }

    public function test_cell_that_refers_to_no_shared_string_is_empty(): void
    {
        $sheet = $this->xlsxSheet('<row r="1"><c r="A1"><v>1</v></c><c r="B1" t="s"><v></v></c></row>');

        foreach ([[], ['xl/sharedStrings.xml' => $this->sharedStrings('Name')]] as $strings) {
            $this->writeWorkbook(['xl/worksheets/sheet1.xml' => $sheet] + $strings);
            $this->assertSame(['Sales' => [['1', '']]], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
        }
    }

    public function test_unreadable_optional_parts_do_not_prevent_reading_the_sheets(): void
    {
        // No cell refers to the shared strings and the properties are
        // optional.
        $this->writeWorkbook([
            'xl/sharedStrings.xml' => '',
            'docProps/core.xml' => '',
        ]);

        $this->assertSame(['Sales' => self::ROWS], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    public function test_archive_that_is_not_a_workbook_is_reported(): void
    {
        $this->writeZip($this->path, ['word/document.xml' => '<?xml version="1.0"?><document/>']);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('xl/workbook.xml');

        (new XlsxParser())->parse($this->path);
    }

    public function test_sheets_are_found_by_name_when_the_workbook_part_is_missing(): void
    {
        $this->writeZip($this->path, ['xl/worksheets/sheet1.xml' => $this->xlsxSheet(self::SHEET)]);

        $this->assertSame(['Sheet1' => self::ROWS], $this->xlsxGrids((new XlsxParser())->parse($this->path)));
    }

    /* -------------------------------------------------------------
     | Parts larger than what may be read
     | ------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string}>
     */
    public static function inflatedParts(): iterable
    {
        yield 'shared strings' => ['xl/sharedStrings.xml'];
        yield 'workbook' => ['xl/workbook.xml'];
        yield 'relationships' => ['xl/_rels/workbook.xml.rels'];
        yield 'properties' => ['docProps/core.xml'];
        yield 'image' => ['xl/media/image1.png'];
    }

    #[DataProvider('inflatedParts')]
    public function test_part_over_the_size_limit_is_refused_before_being_inflated(string $part): void
    {
        // 2 MiB of spaces: about 2 kB in the archive.
        $this->writeWorkbook([$part => str_repeat(' ', 2 * 1024 * 1024)]);
        Archive::setMaxEntryBytes(1024 * 1024);

        $this->assertLessThan(16_384, filesize($this->path));

        try {
            (new XlsxParser())->parse($this->path);
            $this->fail('A ParserException was expected.');
        } catch (ParserException $e) {
            $this->assertStringContainsString($part, $e->getMessage());
        }
    }

    public function test_images_are_still_read(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
        $this->writeWorkbook(['xl/media/image1.png' => $png]);

        $images = array_values(array_filter(
            (new XlsxParser())->parse($this->path)->getSections()[0]->getElements(),
            static fn (object $element): bool => $element instanceof Image,
        ));

        $this->assertCount(1, $images);
        $this->assertSame($png, $images[0]->getData());
    }

    /* -------------------------------------------------------------
     | Fixtures
     | ------------------------------------------------------------- */

    /**
     * A one-sheet workbook ("Sales"); $parts replaces or adds parts.
     *
     * @param array<string, string> $parts
     */
    private function writeWorkbook(array $parts = []): void
    {
        $this->writeXlsx($this->path, ['Sales' => self::SHEET], $parts);
    }

    private const TWO_SHARED_STRINGS = '<row r="1"><c r="A1" t="s"><v>0</v></c></row><row r="2"><c r="A2" t="s"><v>1</v></c></row>';

    /**
     * The tab "Sales" comes first, its data is in the second part.
     *
     * @param string|null $relationships replaces the relationships, null
     *                                   to leave them out
     */
    private function writeReorderedWorkbook(?string $relationships = 'intact'): void
    {
        $parts = [
            'xl/workbook.xml' => $this->workbook('<sheet name="Sales" sheetId="2" r:id="rId2"/><sheet name="Costs" sheetId="1" r:id="rId1"/>'),
            'xl/worksheets/sheet1.xml' => $this->xlsxSheet(self::costs()),
            'xl/worksheets/sheet2.xml' => $this->xlsxSheet(self::sales()),
        ];

        if ($relationships !== null) {
            $parts['xl/_rels/workbook.xml.rels'] = $relationships !== 'intact' ? $relationships : $this->xlsxRelationships(
                $this->xlsxSheetRelationship('rId1', 'worksheets/sheet1.xml') . $this->xlsxSheetRelationship('rId2', 'worksheets/sheet2.xml'),
            );
        }

        $this->writeZip($this->path, $parts);
    }

    private static function costs(): string
    {
        return '<row r="1"><c r="A1" t="str"><v>COSTS</v></c></row>';
    }

    private static function sales(): string
    {
        return '<row r="1"><c r="A1" t="str"><v>SALES</v></c></row>';
    }

    private function workbook(string $sheets): string
    {
        return '<?xml version="1.0"?><workbook xmlns="' . self::XLSX_NS
            . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets></workbook>';
    }

    private function sharedStrings(string ...$texts): string
    {
        return '<?xml version="1.0"?><sst xmlns="' . self::XLSX_NS . '"><si><t>' . implode('</t></si><si><t>', $texts) . '</t></si></sst>';
    }

    private function relationshipTo(string $target): string
    {
        return $this->xlsxRelationships($this->xlsxSheetRelationship('rId1', $target));
    }
}
