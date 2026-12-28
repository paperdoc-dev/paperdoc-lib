<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * Looking for the charset declaration costs the document nothing: badly
 * quoted <meta> tags keep the text that follows them, and a declaration that
 * is not the first one changes nothing.
 */
class HtmlParserCharsetDeclarationTest extends TestCase
{
    use ParsesHtml;

    /**
     * @return iterable<string, array{string}>
     */
    public static function badlyQuotedTags(): iterable
    {
        yield 'apostrophe in a single-quoted value' => ["<meta name='description' content='Let's talk about prices'>"];
        yield 'apostrophe in a bare value' => ['<meta name=author content=O\'Brien>'];
        yield 'inch mark in a double-quoted value' => ['<meta name="description" content="A 6" ruler">'];
        yield 'half a tag in a comment' => ["<!-- <meta name='x -->"];
        yield 'half a tag in a script' => ["<script>if (h.indexOf(\"<meta name='a\") > 0) {}</script>"];
    }

    #[DataProvider('badlyQuotedTags')]
    public function test_text_after_a_badly_quoted_tag_is_kept(string $tag): void
    {
        $document = $this->parseHtml(
            "<!DOCTYPE html>\n<html><head><title>Prices</title>{$tag}</head><body><h1>Prices</h1><p>First “paragraph”.</p>"
            . "<table><tr><td>10</td></tr></table><p class='x'>It's the \"second\" one.</p><p>End.</p></body></html>",
        );

        $this->assertSame('Prices', $document->getTitle());
        $this->assertCount(1, $document->getSections());
        $this->assertSame(
            ['Prices', 'First “paragraph”.', 'table[10]', "It's the \"second\" one.", 'End.'],
            $this->describe($document->getSections()[0]->getElements()),
        );
    }

    public function test_title_after_a_badly_quoted_tag_is_kept(): void
    {
        $document = $this->parseHtml(
            "<html><head><meta name=author content=O'Brien><title>Report</title></head><body><p>It's here.</p></body></html>",
        );

        $this->assertSame('Report', $document->getTitle());
    }

    public function test_declaration_after_a_badly_quoted_tag_is_read(): void
    {
        $document = $this->parseHtml(mb_convert_encoding(
            "<html><head><title>Résumé</title><meta name=author content=O'Brien><meta name='d' content='Let's go'>"
            . "<meta charset='windows-1252'></head><body><p>It's “5 €”</p></body></html>",
            'Windows-1252',
            'UTF-8',
        ));

        $this->assertSame('Résumé', $document->getTitle());
        $this->assertSame(['It\'s “5 €”'], $this->describe($document->getSections()[0]->getElements()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wordsThatDeclareNothing(): iterable
    {
        yield 'a script that writes a tag' => ["<script>document.write('<meta charset=\"iso-8859-1\">')</script>"];
        yield 'a description cut by an apostrophe' => ["<meta name='description' content='Here's how to set charset=latin1'>"];
        yield 'a label that cannot be one' => ['<meta charset="{{ charset }}">'];
        yield 'a comment after a large script' => [
            '<script>' . str_repeat('if (a < b) { c(); } ', 100000) . '</script><!-- <meta charset="windows-1252"> -->',
        ];
        yield 'an endless tag' => ['<meta ' . str_repeat('a=b ', 1000000) . '>'];
    }

    #[DataProvider('wordsThatDeclareNothing')]
    public function test_only_a_meta_tag_declares_a_charset(string $head): void
    {
        $document = $this->parseHtml("<html><head>{$head}<title>Résumé</title></head><body><p>5 €</p></body></html>");

        $this->assertSame('Résumé', $document->getTitle());
        $this->assertSame(['5 €'], $this->describe($document->getSections()[0]->getElements()));
    }

    public function test_declaration_between_comments_and_scripts_is_read(): void
    {
        $document = $this->parseHtml(mb_convert_encoding(
            '<html><head><!-- <script> --><script>var open = "<!--";</script><title>Résumé</title>'
            . '<META charset=windows-1252/><script></script><!-- x --></head><body><p>5 €</p></body></html>',
            'Windows-1252',
            'UTF-8',
        ));

        $this->assertSame('Résumé', $document->getTitle());
        $this->assertSame(['5 €'], $this->describe($document->getSections()[0]->getElements()));
    }

    /**
     * A mail client quotes the whole page it forwards, <meta> included.
     */
    public function test_declaration_in_the_body_changes_nothing(): void
    {
        $forwarded = '<div><meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1"><p>Café “5 €”</p></div>';

        foreach (['', '<meta charset="utf-8">'] as $head) {
            $document = $this->parseHtml("<html><head>{$head}<title>Résumé</title></head><body><p>Déjà</p>{$forwarded}</body></html>");

            $this->assertSame('Résumé', $document->getTitle());
            $this->assertSame(['Déjà', 'Café “5 €”'], $this->describe($document->getSections()[0]->getElements()));
        }
    }

    public function test_charset_mbstring_does_not_know_covers_the_title_too(): void
    {
        $document = $this->parseHtml(
            "<html><head><title>P\xF8\xEDli\x9A</title><meta charset=\"windows-1250\"></head><body><p>\x8Elu\x9Dou\xE8k\xFD k\xF9\xF2</p></body></html>",
        );

        $this->assertSame('Příliš', $document->getTitle());
        $this->assertSame(['Žluťoučký kůň'], $this->describe($document->getSections()[0]->getElements()));
    }

    /**
     * What a fragment starts with decides whether libxml opens a <body>.
     */
    public function test_fragments_are_read_whatever_they_start_with(): void
    {
        foreach (['<section><p>é</p></section>', '<main>é</main>', 'é', '<b>é</b>', '<!-- é --><label>é</label>'] as $fragment) {
            foreach (['', '<title>é</title>', '<style>p { color: red }</style>', "<!DOCTYPE html>\n<html lang=\"fr\">"] as $before) {
                $sections = $this->parseHtml($before . $fragment)->getSections();

                $this->assertCount(1, $sections, $before . $fragment);
                $this->assertSame(['é'], $this->describe($sections[0]->getElements()), $before . $fragment);
            }
        }
    }
}
