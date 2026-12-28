<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * Character encoding of the source: byte order mark, then declaration, then
 * UTF-8 — wherever the declaration sits.
 */
class HtmlParserEncodingTest extends TestCase
{
    use ParsesHtml;

    private const TITLE = 'Résumé';
    private const TEXT  = 'Café crème — 5 € “spécial”';

    private static function page(string $beforeTitle = '', string $afterTitle = '', string $prefix = ''): string
    {
        return $prefix . '<!DOCTYPE html><html><head>' . $beforeTitle . '<title>' . self::TITLE . '</title>' . $afterTitle
            . '</head><body><p>' . self::TEXT . '</p></body></html>';
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function utf8Documents(): iterable
    {
        $bom = "\xEF\xBB\xBF";

        yield 'no declaration' => [self::page()];
        yield 'meta first' => [self::page('<meta charset="utf-8">')];
        yield 'meta after the title' => [self::page('', '<meta charset="utf-8">')];
        yield 'http-equiv after the title' => [self::page('', '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">')];
        yield 'content before http-equiv' => [self::page('', "<META content='text/html;charset=utf8' http-equiv=content-type>")];
        yield 'meta after an accented comment' => [self::page('<!-- généré --><meta charset=utf-8>')];
        yield 'charset only in a description' => [self::page('<meta name="description" content="How to set charset=latin1 in HTML">')];
        yield 'charset only in a comment' => [self::page('<!-- <meta charset="windows-1252"> -->')];
        yield 'greater-than sign in a meta' => [self::page('<meta name="x" content="a > b"><meta charset="utf-8">')];
        yield 'xml declaration' => [self::page('', '', '<?xml version="1.0" encoding="UTF-8"?>')];
        yield 'BOM' => [self::page('', '', $bom)];
        yield 'BOM and meta' => [self::page('', '<meta charset="utf-8">', $bom)];
        yield 'BOM wins over the meta' => [self::page('<meta charset="iso-8859-1">', '', $bom)];
        yield 'first meta wins' => [self::page('<meta charset="utf-8"><meta charset="iso-8859-1">')];
        yield 'charset nobody knows' => [self::page('<meta charset="x-unknown">')];
        yield 'utf-16 cannot be declared in ASCII' => [self::page('<meta charset="utf-16le">')];
        yield 'UTF-16LE' => ["\xFF\xFE" . mb_convert_encoding(self::page(), 'UTF-16LE', 'UTF-8')];
        yield 'UTF-16BE' => ["\xFE\xFF" . mb_convert_encoding(self::page(), 'UTF-16BE', 'UTF-8')];
        yield 'UTF-16LE that says so' => ["\xFF\xFE" . mb_convert_encoding(self::page('<meta charset="utf-16le">'), 'UTF-16LE', 'UTF-8')];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function legacyDocuments(): iterable
    {
        foreach (['windows-1252', 'iso-8859-1'] as $charset) {
            $meta = "<meta charset=\"{$charset}\">";

            yield "{$charset}, meta first" => [mb_convert_encoding(self::page($meta), 'Windows-1252', 'UTF-8')];
            yield "{$charset}, meta last" => [mb_convert_encoding(self::page('', $meta), 'Windows-1252', 'UTF-8')];
        }

        yield 'windows-1252, xml declaration' => [
            mb_convert_encoding(self::page('', '', '<?xml version="1.0" encoding="windows-1252"?>'), 'Windows-1252', 'UTF-8'),
        ];
    }

    #[DataProvider('utf8Documents')]
    #[DataProvider('legacyDocuments')]
    public function test_title_and_body_are_decoded(string $html): void
    {
        $document = $this->parseHtml($html);

        $this->assertSame(self::TITLE, $document->getTitle());
        $this->assertCount(1, $document->getSections());
        $this->assertSame([self::TEXT], $this->describe($document->getSections()[0]->getElements()));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function otherCharsets(): iterable
    {
        yield 'Shift_JIS' => ['Shift_JIS', 'SJIS-win', '日本語の表'];
        yield 'EUC-KR' => ['euc-kr', 'UHC', '한국어'];
        yield 'GB2312' => ['gb2312', 'CP936', '简体中文'];
        yield 'Big5' => ['big5', 'CP950', '繁體中文'];
        yield 'windows-1251' => ['windows-1251', 'Windows-1251', 'Отчёт'];
        yield 'KOI8-R' => ['koi8-r', 'KOI8-R', 'Отчёт'];
        yield 'ISO-8859-2' => ['iso-8859-2', 'ISO-8859-2', 'Žluťoučký kůň'];
    }

    #[DataProvider('otherCharsets')]
    public function test_declaration_after_the_title_covers_the_title(string $charset, string $encoding, string $text): void
    {
        $document = $this->parseHtml(mb_convert_encoding(
            "<html><head><title>{$text}</title><meta charset=\"{$charset}\"></head><body><p>{$text}</p></body></html>",
            $encoding,
            'UTF-8',
        ));

        $this->assertSame($text, $document->getTitle());
        $this->assertSame([$text], $this->describe($document->getSections()[0]->getElements()));
    }

    public function test_undeclared_latin1_bytes_are_still_read(): void
    {
        $this->assertSame(
            ['Café crème'],
            $this->describe($this->elementsOf("<p>Caf\xE9 cr\xE8me</p>")),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function utf8Declarations(): iterable
    {
        yield 'none' => [''];
        yield 'meta' => ['<meta charset="utf-8">'];
        yield 'other spelling' => ['<meta charset="UTF8">'];
        yield 'BOM' => ["\xEF\xBB\xBF"];
    }

    /** One byte out of place costs neither its letter nor those of the rest. */
    #[DataProvider('utf8Declarations')]
    public function test_bytes_that_are_not_utf8_do_not_change_the_others(string $declaration): void
    {
        $this->assertSame(
            ['Café – crème €', '日本 “à”'],
            $this->describe($this->parseHtml("{$declaration}<p>Caf\xE9 – crème \x80</p><p>日本 \x93\xE0\x94</p>")->getSections()[0]->getElements()),
        );
    }
}
