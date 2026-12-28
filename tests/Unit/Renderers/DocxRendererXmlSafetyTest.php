<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{CodeBlock, Document, Footnote, Image, Paragraph, Section, TextRun};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\RunningElement;
use Paperdoc\Renderers\DocxRenderer;

/**
 * Whatever the text of the document contains, every XML part of the
 * package is well-formed and no text is silently emptied.
 */
class DocxRendererXmlSafetyTest extends TestCase
{
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** @return array<string, string> part name => content */
    private function parts(Document $document): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_xml_');

        try {
            file_put_contents($tmp, (new DocxRenderer())->render($document));

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);

            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $parts[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
            }
            $zip->close();

            return $parts;
        } finally {
            @unlink($tmp);
        }
    }

    private function load(string $xml, string $part): \DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($xml);
        $error = libxml_get_last_error();

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertTrue($loaded, $part . ' is not well-formed: ' . ($error === false ? '' : trim($error->message)));

        return $dom;
    }

    /** @param array<string, string> $parts */
    private function assertEveryXmlPartIsWellFormed(array $parts): void
    {
        foreach ($parts as $name => $content) {
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $this->load($content, $name);
            }
        }
    }

    public function test_control_characters_never_make_a_part_ill_formed(): void
    {
        $doc = Document::make('docx', "Build\x0C log\x01");
        $doc->setHeader(RunningElement::make("{title} \x02 header"));
        $doc->setFooter(RunningElement::make("footer \x1F {page}"));

        $section = Section::make('main');
        $section->addElement((new Paragraph())->addRun(new TextRun("ESC\x1B[32m and NUL\x00 and BEL\x07")));
        $section->addElement(CodeBlock::make("\x1B[32mPASS\x1B[0m tests/FooTest.php"));
        $section->addElement((new Paragraph())->addRun(
            new TextRun("link\x08", null, TextLink::make("https://example.com/?a=1&b=\x05", '', "tip\x0B"))
        ));
        $section->addElement((new Paragraph())->addRun(
            new TextRun('noted', null, null, Footnote::make("note \x0E body"))
        ));
        $section->addElement(Image::fromData((string) base64_decode(self::PNG_1X1, true), 'image/png', 1, 1, "alt\x0C text"));
        $section->addTableOfContents(3, "Contents\x03");
        $doc->addSection($section);

        $parts = $this->parts($doc);

        $this->assertEveryXmlPartIsWellFormed($parts);

        $text = $this->load($parts['word/document.xml'], 'word/document.xml')->textContent;
        $this->assertStringContainsString('ESC[32m and NUL and BEL', $text);
        $this->assertStringContainsString('[32mPASS[0m tests/FooTest.php', $text);
        $this->assertStringContainsString('[1] note  body', $text);
        $this->assertStringContainsString('Build log', $parts['docProps/core.xml']);
    }

    public function test_vertical_tab_and_form_feed_in_a_run_become_line_breaks(): void
    {
        $doc = Document::make('docx');
        $section = Section::make('main');
        $section->addElement((new Paragraph())->addRun(new TextRun("Line one\x0BLine two")));
        $section->addElement((new Paragraph())->addRun(new TextRun("Page 1\x0CPage 2")));
        $doc->addSection($section);

        $xml = $this->parts($doc)['word/document.xml'];

        $this->load($xml, 'word/document.xml');
        $this->assertStringContainsString('<w:t>Line one</w:t><w:br/><w:t>Line two</w:t>', $xml);
        $this->assertStringContainsString('<w:t>Page 1</w:t><w:br/><w:t>Page 2</w:t>', $xml);
    }

    public function test_form_feed_in_a_code_block_becomes_a_line_break(): void
    {
        $doc = Document::make('docx');
        $doc->openSection()->addElement(CodeBlock::make("end of page 1\x0Cpage 2"));

        $xml = $this->parts($doc)['word/document.xml'];

        $this->load($xml, 'word/document.xml');
        $this->assertStringContainsString(
            '<w:t xml:space="preserve">end of page 1</w:t><w:br/><w:t xml:space="preserve">page 2</w:t>',
            $xml,
        );
    }

    public function test_tabs_are_written_as_tab_elements(): void
    {
        // A tab left as a character is white space to the consumer: it is
        // shown as a single space.
        $doc = Document::make('docx');
        $section = Section::make('main');
        $section->addElement((new Paragraph())->addRun(new TextRun("Invoice no.\t2024-0042")));
        $section->addElement((new Paragraph())->addRun(new TextRun("\tindented\t\ttwice ")));
        $section->addElement(CodeBlock::make("if x:\n\treturn  1\n\nend"));
        $doc->addSection($section);

        $xml = $this->parts($doc)['word/document.xml'];

        $this->load($xml, 'word/document.xml');
        $this->assertStringNotContainsString("\t", $xml);
        $this->assertStringContainsString('<w:r><w:t>Invoice no.</w:t><w:tab/><w:t>2024-0042</w:t></w:r>', $xml);
        $this->assertStringContainsString(
            '<w:r><w:tab/><w:t>indented</w:t><w:tab/><w:tab/><w:t xml:space="preserve">twice </w:t></w:r>',
            $xml,
        );
        $this->assertStringContainsString(
            '<w:t xml:space="preserve">if x:</w:t><w:br/><w:tab/><w:t xml:space="preserve">return  1</w:t>'
            . '<w:br/><w:br/><w:t xml:space="preserve">end</w:t>',
            $xml,
        );
    }

    public function test_breaks_and_tabs_outside_the_body_text_are_written_as_elements(): void
    {
        $doc = Document::make('docx', 'Report');
        $doc->setHeader(RunningElement::make("Left\t{title}\x0BBelow {page}"));
        $doc->setFooter(RunningElement::make("one\ntwo\x0Cthree"));

        $section = Section::make('main');
        $section->addElement((new Paragraph())->addRun(
            new TextRun('noted', null, null, Footnote::make("a\tb\nc\x0Bd\x0Ce"))
        ));
        $section->addTableOfContents(3, "Contents\x0Bof\tthis");
        $doc->addSection($section);

        $parts = $this->parts($doc);
        $this->assertEveryXmlPartIsWellFormed($parts);

        $text = static fn (string $t): string => '<w:t xml:space="preserve">' . $t . '</w:t>';

        $this->assertStringContainsString(
            $text('Left') . '<w:tab/>' . $text('Report') . '<w:br/>' . $text('Below '),
            $parts['word/header1.xml'],
        );
        $this->assertStringContainsString(
            $text('one') . '<w:br/>' . $text('two') . '<w:br/>' . $text('three'),
            $parts['word/footer1.xml'],
        );
        $this->assertStringContainsString(
            $text('[1] a') . '<w:tab/>' . $text('b') . '<w:br/>' . $text('c') . '<w:br/>' . $text('d') . '<w:br/>' . $text('e'),
            $parts['word/document.xml'],
        );
        $this->assertStringContainsString(
            $text('Contents') . '<w:br/>' . $text('of') . '<w:tab/>' . $text('this'),
            $parts['word/document.xml'],
        );
    }

    public function test_space_next_to_a_removed_character_is_preserved(): void
    {
        $doc = Document::make('docx');
        $section = Section::make('main');
        $section->addElement(
            (new Paragraph())->addRun(new TextRun('one'))->addRun(new TextRun("\x01 two"))
        );
        $doc->addSection($section);

        $this->assertStringContainsString(
            '<w:t xml:space="preserve"> two</w:t>',
            $this->parts($doc)['word/document.xml'],
        );
    }

    public function test_invalid_utf8_is_replaced_instead_of_emptying_the_text(): void
    {
        // ISO-8859-1 bytes that were never transcoded.
        $doc = Document::make('docx', "D\xE9penses 2024");
        $section = Section::make('main');
        $section->addElement((new Paragraph())->addRun(new TextRun("Total d\xE9penses : 12 500 EUR")));
        $section->addElement(CodeBlock::make("caf\xE9"));
        $doc->addSection($section);

        $parts = $this->parts($doc);

        $this->assertEveryXmlPartIsWellFormed($parts);

        $text = $this->load($parts['word/document.xml'], 'word/document.xml')->textContent;
        $this->assertStringContainsString("Total d\u{FFFD}penses : 12 500 EUR", $text);
        $this->assertStringContainsString("caf\u{FFFD}", $text);

        $core = $this->load($parts['docProps/core.xml'], 'docProps/core.xml');
        $this->assertSame("D\u{FFFD}penses 2024", $core->getElementsByTagName('title')->item(0)?->textContent);
    }

    public function test_noncharacters_u_fffe_and_u_ffff_are_removed(): void
    {
        $doc = Document::make('docx');
        $doc->openSection()->addParagraph("a\u{FFFE}b\u{FFFF}c");

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertSame('abc', $this->load($xml, 'word/document.xml')->textContent);
    }

    public function test_valid_text_is_written_unchanged(): void
    {
        $doc = Document::make('docx');
        $doc->openSection()->addParagraph("Text: é ü 漢字 😀 & <tag> \"q\" 'a'");

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertSame(
            "Text: é ü 漢字 😀 & <tag> \"q\" 'a'",
            $this->load($xml, 'word/document.xml')->textContent,
        );
    }
}
