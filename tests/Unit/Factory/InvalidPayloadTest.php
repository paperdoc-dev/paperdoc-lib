<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Document, Image, Paragraph, Table};
use Paperdoc\Document\Style\ParagraphStyle;
use Paperdoc\Enum\{Alignment, Format};
use Paperdoc\Exceptions\InvalidDocumentException;
use Paperdoc\Factory\DocumentHydrator;

/**
 * Document JSON comes from databases, front-ends and language models: a
 * payload the model cannot take is reported as InvalidDocumentException,
 * never as a native error, a PHP warning or a document that silently
 * differs from what the payload says.
 */
class InvalidPayloadTest extends TestCase
{
    /**
     * Values put, one at a time, in place of every single value of a
     * document that uses the whole model.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function intruders(): iterable
    {
        yield 'null' => [null];
        yield 'text' => ["not \u{0}expected"];
        yield 'empty text' => [''];
        yield 'true' => [true];
        yield 'negative number' => [-7];
        yield 'fraction' => [2.5];
        yield 'number out of the integer range' => [1.0e30];
        yield 'infinite number' => [INF];
        yield 'not a number' => [NAN];
        yield 'infinite number in a string' => ['1e999'];
        yield 'empty array' => [[]];
        yield 'list' => [['a', 2, null]];
        yield 'object' => [['unexpected' => ['type' => 'paragraph']]];
        yield 'PHP object' => [new \stdClass()];
    }

    #[DataProvider('intruders')]
    public function test_any_value_in_any_place_is_accepted_or_reported(mixed $intruder): void
    {
        $payload = json_decode(
            json_encode(JsonRoundTripTest::everything(), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertIsArray($payload);

        $diagnostics = [];
        set_error_handler(static function (int $level, string $message) use (&$diagnostics): bool {
            $diagnostics[$message] = true;

            return true;
        });

        $escaped = [];
        $count = 0;

        try {
            foreach (self::pathsOf($payload) as $path) {
                $count++;

                try {
                    Document::fromArray(self::replace($payload, $path, $intruder));
                } catch (InvalidDocumentException) {
                    // Reported, as expected.
                } catch (\Throwable $e) {
                    $escaped[] = implode('.', $path) . ' -> ' . $e::class . ': ' . $e->getMessage();
                }
            }
        } finally {
            restore_error_handler();
        }

        $this->assertGreaterThan(200, $count);
        $this->assertSame([], $escaped);
        $this->assertSame([], array_keys($diagnostics));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'syntax error' => ['{"format": "pdf",', 'JSON'];
        yield 'a string' => ['"hello"', 'object'];
        yield 'null' => ['null', 'object'];
        yield 'a number' => ['42', 'object'];
        yield 'a list' => ['[1, 2]', 'object'];
        yield 'format' => ['{"format": ["pdf"]}', '"format"'];
        yield 'title' => ['{"title": {"text": "x"}}', '"title"'];
        yield 'metadata' => ['{"metadata": "x"}', '"metadata"'];
        yield 'header' => ['{"header": "Page {page}"}', '"header"'];
        yield 'header alignment' => ['{"header": {"alignment": "centre"}}', 'centre'];
        yield 'default style' => ['{"defaultTextStyle": 12}', '"defaultTextStyle"'];
        yield 'watermark without text' => ['{"watermark": {"angle": 45}}', '"text"'];
        yield 'protection' => ['{"protection": {"allowPrint": "never"}}', '"allowPrint"'];
        yield 'creation date' => ['{"properties": {"createdAt": "not a date"}}', '"createdAt"'];
        yield 'creation date as a number' => ['{"properties": {"createdAt": 1700000000}}', '"createdAt"'];
        yield 'sections' => ['{"sections": "none"}', '"sections"'];
        yield 'one section' => ['{"sections": ["intro"]}', '"sections"'];
        yield 'vertical alignment' => ['{"sections": [{"verticalAlignment": "middle"}]}', 'middle'];
        yield 'page size' => ['{"sections": [{"pageSetup": {"size": "b5"}}]}', 'b5'];
        yield 'page orientation' => ['{"sections": [{"pageSetup": {"size": "a4", "orientation": "sideways"}}]}', 'sideways'];
        yield 'fractional column count' => ['{"sections": [{"pageSetup": {"columnCount": 1.5}}]}', '"columnCount"'];
        yield 'page width' => ['{"sections": [{"pageSetup": {"width": "wide"}}]}', '"width"'];
        yield 'page padding' => ['{"sections": [{"pageSetup": {"padding": 40}}]}', '"padding"'];
    }

    #[DataProvider('invalidDocuments')]
    public function test_an_invalid_document_names_the_culprit(string $json, string $expected): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage($expected);

        Document::fromJson($json);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidElements(): iterable
    {
        yield 'no type' => ['{"text": "x"}', 'type'];
        yield 'not an object' => ['"paragraph"', '"elements"'];
        yield 'paragraph style' => ['{"type": "paragraph", "style": "bold"}', '"style"'];
        yield 'paragraph alignment' => ['{"type": "paragraph", "style": {"alignment": "start"}}', 'start'];
        yield 'line spacing' => ['{"type": "paragraph", "style": {"lineSpacing": "double"}}', '"lineSpacing"'];
        yield 'runs' => ['{"type": "paragraph", "text": "x", "runs": "x"}', '"runs"'];
        yield 'a run' => ['{"type": "paragraph", "text": "x", "runs": ["x"]}', '"runs"'];
        yield 'a run without text' => ['{"type": "paragraph", "runs": [{"style": {}}]}', '"text"'];
        yield 'a run with a list as text' => ['{"type": "paragraph", "runs": [{"text": ["x"]}]}', '"text"'];
        yield 'font size' => ['{"type": "paragraph", "runs": [{"text": "x", "style": {"fontSize": "big"}}]}', '"fontSize"'];
        yield 'infinite font size' => ['{"type": "paragraph", "runs": [{"text": "x", "style": {"fontSize": 1e999}}]}', '"fontSize"'];
        yield 'bold' => ['{"type": "paragraph", "runs": [{"text": "x", "style": {"bold": "very"}}]}', '"bold"'];
        yield 'link' => ['{"type": "paragraph", "runs": [{"text": "x", "link": "https://example.com"}]}', '"link"'];
        yield 'footnote' => ['{"type": "paragraph", "runs": [{"text": "x", "footnote": {}}]}', '"text"'];
        yield 'heading level' => ['{"type": "heading", "level": 9, "text": "x"}', '9'];
        yield 'heading level as a word' => ['{"type": "heading", "level": "one", "text": "x"}', '"level"'];
        yield 'fractional heading level' => ['{"type": "heading", "level": 2.9, "text": "x"}', '"level"'];
        yield 'fractional paragraph level' => ['{"type": "paragraph", "text": "x", "style": {"headingLevel": 1.5}}', '"headingLevel"'];
        yield 'fractional colspan' => ['{"type": "table", "rows": [{"cells": [{"colspan": "2.5"}]}]}', '"colspan"'];
        yield 'fractional rowspan' => ['{"type": "table", "rows": [{"cells": [{"rowspan": 1.01}]}]}', '"rowspan"'];
        yield 'fractional list start' => ['{"type": "list", "style": "ordered", "start": 0.5}', '"start"'];
        yield 'fractional table of contents depth' => ['{"type": "toc", "maxLevel": 2.5}', '"maxLevel"'];
        yield 'image size out of the integer range' => ['{"type": "image", "src": "a.png", "width": 1e30}', '"width"'];
        yield 'image size as a word' => ['{"type": "image", "src": "a.png", "height": "auto"}', '"height"'];
        yield 'list items' => ['{"type": "list", "items": ["One", "Two"]}', '"items"'];
        yield 'list start' => ['{"type": "list", "style": "ordered", "start": 1e30}', '"start"'];
        yield 'table rows' => ['{"type": "table", "rows": [["A", "B"]]}', '"rows"'];
        yield 'table cells' => ['{"type": "table", "rows": [{"cells": ["A", "B"]}]}', '"cells"'];
        yield 'column widths' => ['{"type": "table", "columnWidths": ["30%", "70%"]}', '"columnWidths"'];
        yield 'border style' => ['{"type": "table", "style": {"borderStyle": "double"}}', 'double'];
        yield 'colspan' => ['{"type": "table", "rows": [{"cells": [{"colspan": "all"}]}]}', '"colspan"'];
        yield 'rule alignment' => ['{"type": "horizontal_rule", "alignment": "middle"}', 'middle'];
        yield 'rule width' => ['{"type": "horizontal_rule", "width": [50]}', '"width"'];
        yield 'zone overflow' => ['{"type": "text_zone", "overflow": "hidden"}', 'hidden'];
        yield 'image without a source' => ['{"type": "image", "alt": "Logo"}', '"src"'];
        yield 'image data that is not base64' => ['{"type": "image", "dataUri": "data:image/png;base64,%%%"}', '"dataUri"'];
        yield 'image data that is not a data URI' => ['{"type": "image", "dataUri": "iVBORw0KGgo="}', '"dataUri"'];
    }

    #[DataProvider('invalidElements')]
    public function test_an_invalid_element_names_the_culprit(string $json, string $expected): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage($expected);

        Document::fromJson('{"sections": [{"elements": [' . $json . ']}]}');
    }

    public function test_the_native_error_is_kept_as_the_previous_one(): void
    {
        $previous = [];

        foreach (['{', '{"properties": {"modifiedAt": "not a date"}}'] as $json) {
            try {
                Document::fromJson($json);
                $this->fail('The payload was accepted.');
            } catch (InvalidDocumentException $e) {
                $previous[] = $e->getPrevious();
            }
        }

        $this->assertInstanceOf(\JsonException::class, $previous[0]);
        $this->assertInstanceOf(\Exception::class, $previous[1]);
    }

    /**
     * What a missing key means: the default of the model. JSON written by
     * an older version of the library has no letterSpacing, no height…
     */
    public function test_missing_and_null_keys_take_the_default_of_the_model(): void
    {
        $document = Document::fromJson('{
            "title": null,
            "properties": {"author": "Alice", "createdAt": "", "modifiedAt": null},
            "sections": [{"elements": [
                {"type": "paragraph", "text": "Hello", "style": {"alignment": null}},
                {"type": "table", "rows": [{"cells": [{"elements": []}]}], "style": {}}
            ]}]
        }');

        $this->assertSame('pdf', $document->getFormat());
        $this->assertSame('', $document->getTitle());
        $this->assertNull($document->getProperties()?->getCreatedAt());

        [$paragraph, $table] = $document->getSections()[0]->getElements();
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertInstanceOf(Table::class, $table);
        $this->assertSame('Hello', $paragraph->getPlainText());
        $this->assertEquals(new ParagraphStyle(), $paragraph->getStyle());
        $this->assertSame('#f3f4f6', $table->getStyle()?->getHeaderBg());
        $this->assertSame(1, $table->getRows()[0]->getCells()[0]->getColspan());
    }

    /**
     * Forms and languages without number types send "12" for 12.
     */
    public function test_scalars_that_carry_the_right_value_are_accepted(): void
    {
        $document = Document::fromJson('{"title": 2024, "sections": [{"headerHidden": 1, "elements": [
            {"type": "paragraph", "runs": [{"text": 12.5, "style": {"fontSize": "14.5", "bold": "true", "italic": 0}}]},
            {"type": "heading", "level": "2", "text": "Title"}
        ]}]}');

        [$paragraph] = $document->getSections()[0]->getElements();
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $run = $paragraph->getRuns()[0];

        $this->assertSame('2024', $document->getTitle());
        $this->assertTrue($document->getSections()[0]->isHeaderHidden());
        $this->assertSame('12.5', $run->getText());
        $this->assertSame(14.5, $run->getStyle()?->getFontSize());
        $this->assertTrue($run->getStyle()->isBold());
        $this->assertFalse($run->getStyle()->isItalic());
    }

    /**
     * Languages with a single number type write 2 as 2.0. A picture scaled
     * by a front-end has fractions of a pixel.
     */
    public function test_whole_floats_and_fractions_of_a_pixel_are_accepted(): void
    {
        [$table, $image] = Document::fromJson('{"sections": [{"elements": [
            {"type": "table", "rows": [{"cells": [{"colspan": 2.0, "rowspan": "3.0"}]}]},
            {"type": "image", "src": "a.png", "width": 64.7, "height": "32.2"}
        ]}]}')->getSections()[0]->getElements();

        $this->assertInstanceOf(Table::class, $table);
        $this->assertInstanceOf(Image::class, $image);
        $cell = $table->getRows()[0]->getCells()[0];

        $this->assertSame([2, 3], [$cell->getColspan(), $cell->getRowspan()]);
        $this->assertSame([64, 32], [$image->getWidth(), $image->getHeight()]);
    }

    /**
     * A float cannot hold it: it has to stay an integer all along.
     */
    public function test_the_largest_integer_is_kept(): void
    {
        foreach ([PHP_INT_MAX, PHP_INT_MIN, (string) PHP_INT_MAX] as $number) {
            $image = DocumentHydrator::imageFromArray(['src' => 'a.png', 'width' => $number]);
            $cell = DocumentHydrator::tableCellFromArray(['colspan' => $number]);

            $this->assertSame((int) $number, $image->getWidth());
            $this->assertSame((int) $number, $cell->getColspan());
        }
    }

    public function test_enum_instances_are_accepted_in_arrays(): void
    {
        $document = Document::fromArray([
            'format'   => Format::DOCX,
            'sections' => [['elements' => [['type' => 'paragraph', 'style' => ['alignment' => Alignment::RIGHT]]]]],
        ]);

        [$paragraph] = $document->getSections()[0]->getElements();
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame('docx', $document->getFormat());
        $this->assertSame(Alignment::RIGHT, $paragraph->getStyle()?->getAlignment());
    }

    /**
     * jsonSerialize() returns the sections as objects; they used to be
     * skipped, which gave an empty document.
     */
    public function test_sections_that_are_not_arrays_are_not_skipped(): void
    {
        $document = new Document('pdf');
        $document->openSection()->addText('Hello');

        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('"sections"');

        Document::fromArray(['sections' => $document->getSections()]);
    }

    public function test_the_text_of_a_cell_is_used_when_it_has_no_elements(): void
    {
        $table = DocumentHydrator::tableFromArray(['rows' => [['cells' => [['text' => 'A'], ['text' => '']]]]]);
        $cells = $table->getRows()[0]->getCells();

        $this->assertSame('A', $cells[0]->getPlainText());
        $this->assertSame([], $cells[1]->getElements());
    }

    #[TestWith(['data:image/png;base64,UE5H', 'PNG', 'image/png'])]
    #[TestWith(['data:image/svg+xml;charset=utf-8;base64,PHN2Zy8+', '<svg/>', 'image/svg+xml'])]
    #[TestWith(['data:image/svg+xml,%3Csvg%2F%3E', '<svg/>', 'image/svg+xml'])]
    public function test_image_data_needs_nothing_but_its_data_uri(string $uri, string $bytes, string $mimeType): void
    {
        $image = DocumentHydrator::elementFromArray(['type' => 'image', 'dataUri' => $uri]);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($bytes, $image->getData());
        $this->assertSame($mimeType, $image->getMimeType());
    }

    /**
     * @param  array<mixed> $payload
     * @param  list<int|string> $prefix
     * @return iterable<list<int|string>>
     */
    private static function pathsOf(array $payload, array $prefix = []): iterable
    {
        foreach ($payload as $key => $value) {
            yield [...$prefix, $key];

            if (is_array($value)) {
                yield from self::pathsOf($value, [...$prefix, $key]);
            }
        }
    }

    /**
     * @param  array<mixed> $payload
     * @param  list<int|string> $path
     * @return array<string, mixed>
     */
    private static function replace(array $payload, array $path, mixed $value): array
    {
        $node = &$payload;

        foreach ($path as $key) {
            $node = &$node[$key];
        }

        $node = $value;

        /** @var array<string, mixed> $payload */
        return $payload;
    }
}
