<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{
    Blockquote,
    CodeBlock,
    Document,
    Footnote,
    Heading,
    HorizontalRule,
    ListBlock,
    Paragraph,
    Section,
    Table,
    TableCell,
    TableRow,
    TextRun,
};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{ParagraphStyle, RunningElement, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Renderers\DocxRenderer;

/**
 * The property containers of WordprocessingML are sequences: Word expects
 * their children in the order of the schema (ECMA-376 Part 1, §17.3.1.26
 * pPr, §17.3.2.28 rPr, §17.4.42 tcPr, §17.4.60 tblPr, §17.6.17 sectPr),
 * and colour attributes are ST_HexColor (`auto` or six hex digits).
 */
class DocxRendererSchemaValidityTest extends TestCase
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const SEQUENCES = [
        'pPr' => [
            'pStyle', 'keepNext', 'keepLines', 'pageBreakBefore', 'framePr', 'widowControl', 'numPr',
            'suppressLineNumbers', 'pBdr', 'shd', 'tabs', 'suppressAutoHyphens', 'kinsoku', 'wordWrap',
            'overflowPunct', 'topLinePunct', 'autoSpaceDE', 'autoSpaceDN', 'bidi', 'adjustRightInd',
            'snapToGrid', 'spacing', 'ind', 'contextualSpacing', 'mirrorIndents', 'suppressOverlap', 'jc',
            'textDirection', 'textAlignment', 'textboxTightWrap', 'outlineLvl', 'divId', 'cnfStyle', 'rPr',
            'sectPr', 'pPrChange',
        ],
        'rPr' => [
            'rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike', 'outline',
            'shadow', 'emboss', 'imprint', 'noProof', 'snapToGrid', 'vanish', 'webHidden', 'color', 'spacing',
            'w', 'kern', 'position', 'sz', 'szCs', 'highlight', 'u', 'effect', 'bdr', 'shd', 'fitText',
            'vertAlign', 'rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath',
        ],
        'tcPr' => [
            'cnfStyle', 'tcW', 'gridSpan', 'hMerge', 'vMerge', 'tcBorders', 'shd', 'noWrap', 'tcMar',
            'textDirection', 'tcFitText', 'vAlign', 'hideMark',
        ],
        'tblPr' => [
            'tblStyle', 'tblpPr', 'tblOverlap', 'bidiVisual', 'tblStyleRowBandSize', 'tblStyleColBandSize',
            'tblW', 'jc', 'tblCellSpacing', 'tblInd', 'tblBorders', 'shd', 'tblLayout', 'tblCellMar', 'tblLook',
        ],
        'sectPr' => [
            'headerReference', 'footerReference', 'footnotePr', 'endnotePr', 'type', 'pgSz', 'pgMar',
            'paperSrc', 'pgBorders', 'lnNumType', 'pgNumType', 'cols', 'formProt', 'vAlign', 'noEndnote',
            'titlePg', 'textDirection', 'bidi', 'rtlGutter', 'docGrid', 'printerSettings', 'sectPrChange',
        ],
    ];

    /** @return array<string, string> part name => content */
    private function parts(Document $document): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdoc_docx_schema_');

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

    /**
     * Every property container of the part, as "container: child child …"
     * for those whose children are not in schema order.
     *
     * @return list<string>
     */
    private function orderViolations(string $xml): array
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $violations = [];

        foreach (self::SEQUENCES as $container => $sequence) {
            $rank = array_flip($sequence);
            // Header and footer references are one repeated choice.
            if ($container === 'sectPr') {
                $rank['footerReference'] = $rank['headerReference'];
            }

            foreach ($dom->getElementsByTagNameNS(self::NS_W, $container) as $node) {
                $names = [];
                $last = -1;
                $ordered = true;

                foreach ($node->childNodes as $child) {
                    if (! $child instanceof \DOMElement) {
                        continue;
                    }

                    $names[] = (string) $child->localName;
                    $this->assertArrayHasKey((string) $child->localName, $rank, "unknown child of w:{$container}");
                    $position = $rank[(string) $child->localName];

                    if ($position < $last) {
                        $ordered = false;
                    }
                    $last = $position;
                }

                if (! $ordered) {
                    $violations[] = $container . ': ' . implode(' ', $names);
                }
            }
        }

        return $violations;
    }

    /** @return list<string> every colour value written in the part */
    private function colourValues(string $xml): array
    {
        preg_match_all('/<w:color w:val="([^"]*)"|w:fill="([^"]*)"|w:color="([^"]*)"/', $xml, $m, PREG_SET_ORDER);

        $values = [];
        foreach ($m as $match) {
            $values[] = (string) end($match);
        }

        return $values;
    }

    private function kitchenSink(): Document
    {
        $doc = Document::make('docx', 'Kitchen sink');
        $doc->setHeader(RunningElement::make('{title}')->setStyle(TextStyle::make()->setItalic()->setColor('#336699')->setFontSize(9)));
        $doc->setFooter(RunningElement::make('{page} / {pages}')->setAlignment(Alignment::CENTER));

        $section = Section::make('main')->setColumnCount(2);

        $section->addElement(
            (new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::CENTER)->setSpaceBefore(12)->setSpaceAfter(6)))
                ->addRun(new TextRun('Centred title line'))
        );
        $section->addElement(
            (new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::JUSTIFY)->setLineSpacing(1.5)))
                ->addRun(new TextRun('Justified body text'))
        );
        // Right-to-left paragraph carrying a style, spacing and an alignment.
        $section->addElement(
            (new Paragraph(ParagraphStyle::make()->setHeadingLevel(2)->setSpaceAfter(8)->setAlignment(Alignment::RIGHT)))
                ->addRun(new TextRun('مرحبا بالعالم', TextStyle::make()
                    ->setFontFamily('Arial')->setBold()->setItalic()->setUnderline()->setStrikethrough()
                    ->setHighlight('#FFFF00')->setColor('#C00000')->setFontSize(14)))
        );
        $section->addElement(
            (new Paragraph())->addRun(new TextRun('noted', TextStyle::make()->setUnderline()->setFontSize(10), null, Footnote::make('A note')))
        );
        $section->addElement(
            (new Paragraph())->addRun(new TextRun('link', TextStyle::make()->setBold(), TextLink::make('https://example.com')))
        );
        $section->addElement((new HorizontalRule())->setColor('#336699')->setThickness(1.0)->setMargins(6.0, 6.0));
        $section->addElement(Heading::make('Indented heading', 3, 'h-3'));

        $quote = Blockquote::make();
        $quote->addElement((new Paragraph())->addRun(new TextRun('Quoted')));
        $list = ListBlock::ordered(3);
        $list->addText('first')->addBlock(CodeBlock::make("a\nb"))->addBlock(Heading::make('In item', 4));
        $quote->addElement($list);
        $section->addElement($quote);

        $table = new Table();
        $table->setHeaders(['A', 'B', 'C']);
        $row = new TableRow();
        $row->addCell((new TableCell())->setColspan(2)->addElement((new Paragraph())->addRun(new TextRun('wide'))));
        $row->addCell((new TableCell())->addElement((new Paragraph())->addRun(new TextRun('narrow'))));
        $table->addRow($row);
        $section->addElement($table);

        $doc->addSection($section);

        return $doc;
    }

    public function test_property_containers_keep_their_children_in_schema_order(): void
    {
        $parts = $this->parts($this->kitchenSink());

        foreach (['word/document.xml', 'word/styles.xml', 'word/numbering.xml', 'word/header1.xml', 'word/footer1.xml'] as $part) {
            $this->assertSame([], $this->orderViolations($parts[$part]), "{$part} has children out of schema order");
        }
    }

    public function test_alignment_comes_after_spacing_and_indent(): void
    {
        $doc = Document::make('docx');
        $doc->openSection()->addElement(
            (new Paragraph(ParagraphStyle::make()->setAlignment(Alignment::CENTER)->setSpaceBefore(12)->setSpaceAfter(6)->setLineSpacing(1.0)))
                ->addRun(new TextRun('Centred'))
        );

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertStringContainsString(
            '<w:pPr><w:spacing w:before="240" w:after="120"/><w:jc w:val="center"/></w:pPr>',
            $xml,
        );
    }

    public function test_paragraph_style_comes_before_the_bidi_flag(): void
    {
        $doc = Document::make('docx');
        $doc->openSection()->addElement(
            (new Paragraph(ParagraphStyle::make()->setHeadingLevel(1)->setSpaceAfter(0)->setLineSpacing(1.0)))
                ->addRun(new TextRun('مرحبا بالعالم'))
        );

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertStringContainsString('<w:pPr><w:pStyle w:val="Heading1"/><w:bidi/></w:pPr>', $xml);
    }

    public function test_horizontal_rule_border_comes_before_its_spacing(): void
    {
        $doc = Document::make('docx');
        $doc->openSection()->addElement((new HorizontalRule())->setMargins(6.0, 3.0));

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertMatchesRegularExpression(
            '#<w:pPr><w:pBdr><w:bottom [^>]*/></w:pBdr><w:spacing w:before="120" w:after="60"/></w:pPr>#',
            $xml,
        );
    }

    public function test_code_style_shading_comes_before_its_spacing(): void
    {
        $styles = $this->parts(Document::make('docx'))['word/styles.xml'];

        $this->assertStringContainsString(
            '<w:pPr><w:shd w:val="clear" w:color="auto" w:fill="F3F4F6"/><w:spacing w:before="0" w:after="0"/></w:pPr>',
            $styles,
        );
    }

    public function test_css_colours_are_written_as_six_hex_digits(): void
    {
        $doc = Document::make('docx');
        $section = Section::make('main');

        $paragraph = new Paragraph();
        foreach (['red', '#f00', 'rgb(255, 0, 0)', 'RGB(100%, 0%, 0%)', '#ff0000', 'ff0000', '#FF0000CC'] as $red) {
            $paragraph->addRun(new TextRun('red ', TextStyle::make()->setColor($red)));
        }
        $paragraph->addRun(new TextRun('marked', TextStyle::make()->setHighlight('yellow')));
        $paragraph->addRun(new TextRun('navy', TextStyle::make()->setColor('#1a2b3c')->setHighlight('rgb(0,255,0)')));
        $section->addElement($paragraph);
        $section->addElement((new HorizontalRule())->setColor('silver'));
        $doc->addSection($section);

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertSame(7, substr_count($xml, '<w:color w:val="FF0000"/>'));
        $this->assertStringContainsString('<w:color w:val="1A2B3C"/>', $xml);
        $this->assertStringContainsString('w:fill="FFFF00"', $xml);
        $this->assertStringContainsString('w:fill="00FF00"', $xml);
        $this->assertStringContainsString('w:color="C0C0C0"', $xml);

        foreach ($this->colourValues($xml) as $value) {
            $this->assertMatchesRegularExpression('/^(auto|[0-9A-F]{6})$/', $value);
        }
    }

    public function test_value_that_is_not_a_colour_is_left_out(): void
    {
        $doc = Document::make('docx');
        $section = Section::make('main');
        $section->addElement((new Paragraph())->addRun(
            new TextRun('odd', TextStyle::make()->setBold()->setColor('inherit')->setHighlight('var(--mark)'))
        ));
        $section->addElement((new HorizontalRule())->setColor('currentColor'));
        $doc->addSection($section);

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertStringContainsString('<w:rPr><w:b/><w:bCs/></w:rPr><w:t>odd</w:t>', $xml);
        $this->assertStringNotContainsString('<w:color', $xml);
        $this->assertStringNotContainsString('w:fill=', $xml);
        // The rule keeps its default grey.
        $this->assertStringContainsString('w:color="999999"', $xml);
    }

    public function test_black_in_any_notation_is_the_default_colour(): void
    {
        $doc = Document::make('docx');
        $section = Section::make('main');
        $paragraph = new Paragraph();
        $paragraph->addRun(new TextRun('plain', TextStyle::make()->setColor('black')));
        $paragraph->addRun(new TextRun('plain', TextStyle::make()->setColor('#000')));
        $paragraph->addRun(new TextRun('linked', TextStyle::make()->setColor('#000'), TextLink::make('https://example.com')));
        $section->addElement($paragraph);
        $doc->addSection($section);

        $xml = $this->parts($doc)['word/document.xml'];

        $this->assertSame(['0563C1'], $this->colourValues($xml));
    }
}
