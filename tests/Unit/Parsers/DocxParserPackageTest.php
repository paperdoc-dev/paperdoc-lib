<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Image;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Archive;
use Paperdoc\Tests\Support\BuildsDocxPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How DocxParser finds and reads the parts of the package: where the main
 * part and the pictures are, and what happens when a part is damaged or
 * hostile.
 */
class DocxParserPackageTest extends TestCase
{
    use BuildsDocxPackages;

    private const REL_TYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    protected function tearDown(): void
    {
        Archive::setMaxEntryBytes(Archive::DEFAULT_MAX_ENTRY_BYTES);
    }

    /* -------------------------------------------------------------
     | Hostile parts
     |------------------------------------------------------------- */

    public function test_main_part_declaring_an_entity_is_refused_instead_of_expanded(): void
    {
        $xml = str_replace(
            '<w:document ',
            '<!DOCTYPE w:document [<!ENTITY big "AAAAAAAAAA">]><w:document ',
            $this->documentXml('<w:p><w:r><w:t>&big;&big;&big;</w:t></w:r></w:p>'),
        );

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('word/document.xml');

        $this->parsePackage(['word/document.xml' => $xml]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function partsWithEntities(): iterable
    {
        yield 'metadata' => ['docProps/core.xml'];
        yield 'styles' => ['word/styles.xml'];
    }

    #[DataProvider('partsWithEntities')]
    public function test_optional_part_declaring_an_entity_is_ignored(string $name): void
    {
        $parts = [
            'docProps/core.xml' => '<!DOCTYPE c [<!ENTITY t "EXPANDED">]><c xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>&t;</dc:title></c>',
            'word/styles.xml' => '<!DOCTYPE s [<!ENTITY t "x">]><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . '<w:style w:type="paragraph" w:styleId="Any"><w:name w:val="title"/></w:style></w:styles>',
        ];

        $document = $this->parseBody($this->p($this->r('body'), '<w:pStyle w:val="Any"/>'), [$name => $parts[$name]]);

        $this->assertSame('', $document->getTitle());
        $this->assertSame(['body'], $this->outline($document));
    }

    public function test_main_part_larger_than_the_limit_is_refused(): void
    {
        Archive::setMaxEntryBytes(2_000);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('word/document.xml');

        $this->parseBody($this->p($this->r(str_repeat('a', 5_000))));
    }

    public function test_picture_larger_than_the_limit_is_refused(): void
    {
        Archive::setMaxEntryBytes(2_000);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('word/media/image1.png');

        $this->parseBody($this->p($this->picture('rId1')), [
            'word/_rels/document.xml.rels' => $this->imageRelationships(['rId1' => 'media/image1.png']),
            'word/media/image1.png' => str_repeat("\0", 5_000),
        ]);
    }

    /* -------------------------------------------------------------
     | Damaged parts
     |------------------------------------------------------------- */

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableMainParts(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated' => ['<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>cut'];
        yield 'not XML' => ["PK\x03\x04 not XML at all"];
        yield 'another vocabulary' => ['<html><body><p>not a Word document</p></body></html>'];
        yield 'document of another vocabulary' => ['<document xmlns="urn:other"><body><p>not a Word document</p></body></document>'];
    }

    #[DataProvider('unreadableMainParts')]
    public function test_unreadable_main_part_is_reported_instead_of_giving_an_empty_document(string $xml): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('word/document.xml');

        $this->parsePackage(['word/document.xml' => $xml]);
    }

    public function test_package_without_a_main_part_is_reported(): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Fichier word/document.xml introuvable dans le DOCX');

        $this->parsePackage(['word/styles.xml' => '<styles/>']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function optionalParts(): iterable
    {
        yield 'package relationships' => ['_rels/.rels'];
        yield 'document relationships' => ['word/_rels/document.xml.rels'];
        yield 'styles' => ['word/styles.xml'];
        yield 'numbering' => ['word/numbering.xml'];
        yield 'metadata' => ['docProps/core.xml'];
    }

    #[DataProvider('optionalParts')]
    public function test_empty_or_truncated_optional_part_does_not_prevent_reading_the_text(string $name): void
    {
        foreach (['', '<truncated attribute="'] as $content) {
            $document = $this->parseBody($this->p($this->r('body')), [$name => $content]);

            $this->assertSame(['body'], $this->outline($document));
        }
    }

    public function test_document_without_a_body_is_empty(): void
    {
        $document = $this->parsePackage([
            'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>',
        ]);

        $this->assertSame([], $document->getSections());
    }

    /* -------------------------------------------------------------
     | Where the parts are
     |------------------------------------------------------------- */

    public function test_main_part_is_the_one_the_package_designates(): void
    {
        $document = $this->parsePackage([
            '_rels/.rels' => $this->relationships('officeDocument', '/content/main.xml'),
            'content/main.xml' => $this->documentXml(
                $this->p($this->r('Chapter'), '<w:pStyle w:val="Chapter"/>') . $this->p($this->picture('rIdImg')),
            ),
            'content/_rels/main.xml.rels' => str_replace(
                '</Relationships>',
                '<Relationship Id="rIdStyles" Type="' . self::REL_TYPE . 'styles" Target="look/styles1.xml"/></Relationships>',
                $this->imageRelationships(['rIdImg' => '../media/picture.png']),
            ),
            'content/look/styles1.xml' => '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . '<w:style w:type="paragraph" w:styleId="Chapter"><w:name w:val="heading 2"/></w:style></w:styles>',
            'media/picture.png' => 'PICTURE',
        ]);

        $this->assertSame(['H2 Chapter', '<image ../media/picture.png>'], $this->outline($document));
    }

    public function test_usual_main_part_is_read_when_the_designated_one_does_not_exist(): void
    {
        $document = $this->parseBody($this->p($this->r('body')), [
            '_rels/.rels' => $this->relationships('officeDocument', 'word/missing.xml'),
        ]);

        $this->assertSame(['body'], $this->outline($document));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function targetsThatNameNoPart(): iterable
    {
        yield 'dangling' => ['styles1.xml', 'numbering1.xml'];
        yield 'other capitals' => ['Styles.xml', 'Numbering.xml'];
    }

    #[DataProvider('targetsThatNameNoPart')]
    public function test_styles_and_numbering_are_found_when_their_relationship_names_no_part(string $styles, string $numbering): void
    {
        $document = $this->parseBody(
            $this->p($this->r('Chapter'), '<w:pStyle w:val="Chapter"/>')
            . $this->p($this->r('step'), '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>'),
            [
                'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    . '<Relationship Id="rId1" Type="' . self::REL_TYPE . 'styles" Target="' . $styles . '"/>'
                    . '<Relationship Id="rId2" Type="' . self::REL_TYPE . 'numbering" Target="' . $numbering . '"/></Relationships>',
                'word/styles.xml' => '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                    . '<w:style w:type="paragraph" w:styleId="Chapter"><w:name w:val="heading 2"/></w:style></w:styles>',
                'word/numbering.xml' => '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                    . '<w:abstractNum w:abstractNumId="7"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum>'
                    . '<w:num w:numId="1"><w:abstractNumId w:val="7"/></w:num></w:numbering>',
            ],
        );

        $this->assertSame(['H2 Chapter', '1. step'], $this->outline($document));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pictureTargets(): iterable
    {
        yield 'relative to the main part' => ['media/image1.png'];
        yield 'from the package root' => ['/word/media/image1.png'];
        yield 'from the package root, for a part next to the main one' => ['/media/image1.png'];
        yield 'with dot segments' => ['./../word/media/image1.png'];
    }

    #[DataProvider('pictureTargets')]
    public function test_picture_is_found_whatever_the_form_of_its_target(string $target): void
    {
        $document = $this->parseBody($this->p($this->picture('rId1')), [
            'word/_rels/document.xml.rels' => $this->imageRelationships(['rId1' => $target]),
            'word/media/image1.png' => 'PICTURE',
        ]);

        $image = $document->getSections()[0]->getElements()[0] ?? null;

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame('PICTURE', $image->getData());
        $this->assertSame('image/png', $image->getMimeType());
    }

    public function test_picture_outside_the_package_is_not_looked_up_inside_it(): void
    {
        $document = $this->parseBody($this->p($this->picture('rId1')), [
            'word/_rels/document.xml.rels' => str_replace(
                '/></Relationships>',
                ' TargetMode="External"/></Relationships>',
                $this->imageRelationships(['rId1' => 'media/image1.png']),
            ),
            'word/media/image1.png' => 'PICTURE',
        ]);

        $this->assertSame([], $this->outline($document));
    }

    /** Word's "Strict Open XML Document" uses namespaces of its own. */
    public function test_text_of_a_strict_open_xml_document_is_read(): void
    {
        $document = $this->parsePackage([
            'word/document.xml' => str_replace(
                'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
                'http://purl.oclc.org/ooxml/wordprocessingml/main',
                $this->documentXml(
                    $this->p('<w:r><w:t>a</w:t><w:tab/><w:t>b</w:t></w:r>')
                    . '<w:tbl><w:tr><w:tc>' . $this->p($this->r('cell')) . '</w:tc></w:tr></w:tbl>',
                ),
            ),
        ]);

        $this->assertSame(["a\tb", '[cell]'], $this->outline($document));
    }

    /** The prefix is up to the producer, whichever the vocabulary. */
    public function test_text_is_read_whatever_prefix_the_vocabulary_has(): void
    {
        foreach (['http://purl.oclc.org/ooxml/wordprocessingml/main', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'] as $namespace) {
            $document = $this->parsePackage([
                'word/document.xml' => '<ns0:document xmlns:ns0="' . $namespace . '"><ns0:body>'
                    . '<ns0:p><ns0:r><ns0:t>text</ns0:t></ns0:r></ns0:p>'
                    . '<ns0:sdt><ns0:sdtContent><ns0:p><ns0:r><ns0:t>control</ns0:t></ns0:r></ns0:p></ns0:sdtContent></ns0:sdt>'
                    . '</ns0:body></ns0:document>',
            ]);

            $this->assertSame(['text', 'control'], $this->outline($document));
        }
    }

    private function relationships(string $type, string $target): string
    {
        return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . self::REL_TYPE . $type . '" Target="' . $target . '"/></Relationships>';
    }
}
