<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Paperdoc\Support\Xml;

class XmlTest extends TestCase
{
    public function test_escape_markup_characters(): void
    {
        $this->assertSame('a &lt; b &amp; c &gt; d &quot;e&quot; &apos;f&apos;', Xml::escape('a < b & c > d "e" \'f\''));
    }

    public function test_escape_removes_characters_xml_cannot_hold(): void
    {
        // Form feed and other C0 controls come out of PDF and OCR text;
        // one of them is enough to make Word refuse the whole file.
        $this->assertSame("page 1page 2\tcol\nline", Xml::escape("page 1\x0Cpage 2\tcol\nline\x00\x1F"));
        $this->assertSame('ab', Xml::escape("a\u{FFFE}b\u{FFFF}"));
    }

    public function test_escape_keeps_text_with_an_invalid_byte(): void
    {
        // htmlspecialchars() alone returns '' for the whole string.
        $this->assertSame("caf\u{FFFD} &amp; th\u{E9}", Xml::escape("caf\xE9 & th\u{E9}"));
    }

    public function test_escape_keeps_every_valid_character(): void
    {
        $text = "Ünïcødé 日本語 العربية 😀 \u{10FFFD} \u{E000}";

        $this->assertSame($text, Xml::escape($text));
        $this->assertSame('', Xml::escape(''));
    }

    public function test_escaped_text_is_well_formed_in_content_and_attributes(): void
    {
        $text = "<&>\"'\x01\x0B\xFF end";
        $escaped = Xml::escape($text);

        $dom = Xml::load("<r a=\"{$escaped}\" b='{$escaped}'>{$escaped}</r>");

        $this->assertNotNull($dom);
        $this->assertSame("<&>\"'\u{FFFD} end", $dom->documentElement?->textContent);
        $this->assertSame("<&>\"'\u{FFFD} end", $dom->documentElement?->getAttribute('a'));
    }

    public function test_load_parses_a_part(): void
    {
        $dom = Xml::load('<?xml version="1.0" encoding="UTF-8"?><a><b>text</b></a>');

        $this->assertNotNull($dom);
        $this->assertSame('text', $dom->getElementsByTagName('b')->item(0)?->textContent);
    }

    public function test_load_returns_null_for_what_is_not_xml(): void
    {
        $this->assertNull(Xml::load(''));
        $this->assertNull(Xml::load('not xml'));
        $this->assertNull(Xml::load('<a><b></a>'));
    }

    public function test_load_refuses_entity_expansion(): void
    {
        // "Billion laughs": 10 levels of 10 references would expand to
        // 10 GB as soon as textContent is read.
        $xml = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY a0 "lol">';

        for ($i = 1; $i <= 10; $i++) {
            $xml .= sprintf('<!ENTITY a%d "%s">', $i, str_repeat('&a' . ($i - 1) . ';', 10));
        }

        $this->assertNull(Xml::load($xml . ']><w>&a10;</w>'));
    }

    public function test_load_refuses_external_entities(): void
    {
        $secret = tempnam(sys_get_temp_dir(), 'paperdoc_xxe_');
        $this->assertIsString($secret);
        file_put_contents($secret, 'TOP-SECRET');

        try {
            $this->assertNull(Xml::load(
                '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file://' . $secret . '">]><r>&x;</r>'
            ));
        } finally {
            unlink($secret);
        }
    }

    public function test_load_refuses_a_document_type_in_utf_16(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r [<!ENTITY x "boom">]><r>&x;</r>';

        $this->assertNull(Xml::load("\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8')));
    }

    public function test_load_accepts_the_word_doctype_in_content(): void
    {
        $dom = Xml::load('<r><!-- <!DOCTYPE html> --><![CDATA[<!DOCTYPE html>]]></r>');

        $this->assertNotNull($dom);
        $this->assertSame('<!DOCTYPE html>', $dom->documentElement?->textContent);
    }

    public function test_load_leaves_the_libxml_error_state_as_it_was(): void
    {
        $before = libxml_use_internal_errors(false);

        try {
            Xml::load('<broken');

            $this->assertFalse(libxml_use_internal_errors(false));
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_use_internal_errors($before);
        }
    }

    /** libxml takes a time that grows with the square of their number. */
    public function test_load_refuses_a_tag_with_an_absurd_number_of_attributes(): void
    {
        $tag = static fn (int $count): string => '<r><c ' . implode(' ', array_map(
            static fn (int $i): string => $i % 2 === 0 ? "a{$i}=\"v>\"" : "a{$i} = 'v'",
            range(1, $count),
        )) . '/></r>';

        $this->assertNotNull(Xml::load($tag(200)));
        $this->assertNull(Xml::load($tag(300)));
        $this->assertNull(Xml::load(mb_convert_encoding($tag(300), 'UTF-16LE', 'UTF-8')));
        $this->assertNull(Xml::load("\xFE\xFF" . mb_convert_encoding($tag(300), 'UTF-16BE', 'UTF-8')));
        $this->assertNotNull(Xml::load('<r a="1">' . str_repeat(" b = 'c'", 1000) . '</r>'), 'text is not an attribute');
    }

    public function test_elements_are_those_of_get_elements_by_tag_name(): void
    {
        $dom = Xml::load('<a xmlns="urn:1" xmlns:o="urn:2"><b i="1"><b i="2"/>text<o:b i="3"/></b><!-- b --><c><d><b i="4"/></d></c><b i="5"/></a>');
        $this->assertNotNull($dom);
        $root = $dom->documentElement;
        $this->assertNotNull($root);
        $first = $root->firstChild;
        $this->assertNotNull($first);

        $ids = static fn (iterable $elements): array => array_map(
            static fn (\DOMElement $element): string => $element->getAttribute('i'),
            iterator_to_array($elements),
        );

        $this->assertSame(['1', '2', '3', '4', '5'], $ids(Xml::elements($dom, 'b')));
        $this->assertSame($ids($dom->getElementsByTagNameNS('*', 'b')), $ids(Xml::elements($dom, 'b')));
        $this->assertSame(['1', '2', '4', '5'], $ids(Xml::elements($root, 'b', 'urn:1')));
        $this->assertSame(['3'], $ids(Xml::elements($root, 'b', 'urn:2')));
        $this->assertSame(['2', '3'], $ids(Xml::elements($first, 'b')), 'Neither the node itself nor what follows it.');
        $this->assertCount(1, iterator_to_array(Xml::elements($dom, 'a')));
        $this->assertSame([], $ids(Xml::elements($dom, 'x')));
        $this->assertSame([], $ids(Xml::elements(new \DOMDocument(), 'b')));
    }

    /** Before PHP 8.3, the time taken by a loop over a DOMNodeList grows with the square of its length. */
    public function test_a_great_many_elements_are_gone_through_quickly(): void
    {
        $dom = Xml::load('<r>' . str_repeat('<c/>', 200_000) . '</r>');
        $this->assertNotNull($dom);
        $start = microtime(true);

        $this->assertSame(200_000, iterator_count(Xml::elements($dom, 'c')));
        $this->assertLessThan(5.0, microtime(true) - $start);
    }
}
