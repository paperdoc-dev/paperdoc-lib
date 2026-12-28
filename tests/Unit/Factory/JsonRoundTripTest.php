<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{
    Blockquote,
    Bookmark,
    CodeBlock,
    Document,
    Footnote,
    Heading,
    HorizontalRule,
    Image,
    ListBlock,
    ListItem,
    Metadata,
    PageBreak,
    Paragraph,
    Section,
    Table,
    TableCell,
    TableOfContents,
    TableRow,
    TextRun,
    TextZone,
};
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\Style\{
    PageSetup,
    ParagraphStyle,
    PdfProtection,
    RunningElement,
    TableStyle,
    TextStyle,
    Watermark,
};
use Paperdoc\Enum\{Alignment, BorderStyle, PageSize, VerticalAlignment};

/**
 * A document re-opened from its own JSON is the same document. The
 * comparison is made on the objects: a property missing from the JSON is
 * missing from both sides of a JSON to JSON comparison.
 */
class JsonRoundTripTest extends TestCase
{
    /** @return iterable<string, array{Document}> */
    public static function documents(): iterable
    {
        yield 'defaults' => [new Document('pdf')];
        yield 'every element, every style, nothing left at its default' => [self::everything()];

        yield 'elements left at their defaults' => [(new Document('html'))->addSection(
            Section::make()
                ->addElement(new Heading())
                ->addElement(new Paragraph())
                ->addElement(new Paragraph(new ParagraphStyle()))
                ->addElement(Paragraph::make()->addRun(new TextRun('')))
                ->addElement(new ListBlock())
                ->addElement((new ListBlock())->addItem(new ListItem()))
                ->addElement(new Blockquote())
                ->addElement(new CodeBlock())
                ->addElement(new Table())
                ->addElement(Table::make(new TableStyle())->addRow(new TableRow())->addRow((new TableRow())->addCell(new TableCell())))
                ->addElement(new Image(''))
                ->addElement(new HorizontalRule())
                ->addElement(new TextZone())
                ->addElement(new TableOfContents())
                ->addElement(new PageBreak())
                ->setPageSetup(new PageSetup())
                ->setHeader(new RunningElement())
        )];

        // Kept for a later setStyle(ListBlock::STYLE_ORDERED).
        yield 'a bullet list with a first number' => [(new Document('pdf'))->addSection(
            Section::make()->addElement(ListBlock::make(ListBlock::STYLE_BULLET, 4))
        )];

        yield 'colours switched off' => [(new Document('pdf'))->addSection(
            Section::make()->addElement(Table::make(TableStyle::make()->setHeaderBg(null)->setStripedBg(null)))
        )];

        $numericKeys = (new Document('pdf'))->setMetadata('2024', 'total')->setMetadata('0', ['nested' => [1, 2]]);
        $numericKeys->openSection()->setMetadata('0', 'first')->setMetadata('1', 'second');
        yield 'metadata keys made of digits' => [$numericKeys];

        yield 'a square page turned to landscape' => [(new Document('pdf'))->addSection(
            Section::make()->setPageSetup(PageSetup::custom(500.0, 500.0)->landscape())
        )];

        yield 'a wide page of custom size' => [(new Document('pdf'))->addSection(
            Section::make()->setPageSetup(PageSetup::custom(800.0, 600.0))
        )];

        yield 'an image without a single byte' => [(new Document('pdf'))->addSection(
            Section::make()->addElement(Image::fromData('', 'image/png'))
        )];
    }

    #[DataProvider('documents')]
    public function test_the_document_is_the_same_after_a_round_trip(Document $document): void
    {
        $json = json_encode($document, JSON_THROW_ON_ERROR);
        $copy = Document::fromJson($json);

        $this->assertEquals($document, $copy);
        $this->assertSame($json, json_encode($copy, JSON_THROW_ON_ERROR));
    }

    /**
     * The document of the test above really covers the model: an element or
     * a style added without being hydrated is caught.
     */
    public function test_the_full_document_holds_every_class_of_the_model(): void
    {
        $seen = [];
        self::collectObjects(self::everything(), $seen);

        $classes = [];
        foreach (['', 'Style/', 'Link/'] as $directory) {
            foreach (glob(dirname(__DIR__, 3) . '/src/Document/' . $directory . '*.php') ?: [] as $file) {
                $classes[] = 'Paperdoc\\Document\\' . strtr($directory, '/', '\\') . basename($file, '.php');
            }
        }

        foreach ($classes as $class) {
            // Not part of the document tree: nothing holds a Protection.
            if ($class === \Paperdoc\Document\Style\Protection::class) {
                continue;
            }

            $this->assertArrayHasKey($class, $seen, "{$class} is missing from the document under test");
        }
    }

    public function test_the_watermark_is_kept(): void
    {
        $document = new Document('pdf');
        $document->setWatermark(
            Watermark::make('CONFIDENTIEL')->setFontSize(48.0)->setColor('#FF0000')
                ->setOpacity(0.5)->setAngle(30.0)->setFontFamily('Courier')
        );

        $copy = Document::fromJson(json_encode($document, JSON_THROW_ON_ERROR));

        $this->assertEquals($document->getWatermark(), $copy->getWatermark());
        $this->assertArrayNotHasKey('watermark', (array) (new Document('pdf'))->jsonSerialize());
    }

    public function test_the_table_of_contents_is_kept(): void
    {
        $document = new Document('pdf');
        $document->openSection()->addTableOfContents(2, 'Sommaire');

        $element = Document::fromJson(json_encode($document, JSON_THROW_ON_ERROR))
            ->getSections()[0]->getElements()[0];

        $this->assertInstanceOf(TableOfContents::class, $element);
        $this->assertSame(2, $element->getMaxLevel());
        $this->assertSame('Sommaire', $element->getTitle());
    }

    public static function everything(): Document
    {
        $text = TextStyle::make()->setFontFamily('Times')->setFontSize(13.5)->setColor('#112233')
            ->setBold()->setItalic()->setUnderline()->setStrikethrough()
            ->setHighlight('#FFFF00')->setLetterSpacing(1.5);
        $run = TextRun::make('Texte', $text, TextLink::make('https://example.com', 'intro', 'Example'), Footnote::make('Note'));
        $paragraph = Paragraph::make(
            ParagraphStyle::make()->setAlignment(Alignment::JUSTIFY)->setSpaceBefore(3.0)->setSpaceAfter(9.0)
                ->setLineSpacing(1.5)->setHeadingLevel(2)->setFirstLineIndent(18.0)
        )->addRun($run);

        $list = ListBlock::ordered(3);
        $list->addItem(ListItem::make('Item', $text)->addList(ListBlock::bullet()->addItem(ListItem::make('Nested'))));

        $table = Table::make(
            TableStyle::make()->setAlignment(Alignment::CENTER)->setBorderStyle(BorderStyle::DASHED)
                ->setBorderWidth(1.25)->setBorderColor('#445566')->setCellPadding(7.0)
                ->setHeaderBg('#EEEEEE')->setStripedBg('#F7F7F7')
        )->setColumnWidths([40.0, 60.0])->addRow(
            TableRow::make()->setHeader()->addCell(
                TableCell::make()->setColspan(2)->setRowspan(3)->addElement($paragraph)
            )
        );

        $section = Section::make('intro')
            ->setMetadata('ocr_processed', true)
            ->setVerticalAlignment(VerticalAlignment::BOTTOM)
            ->setHeader(RunningElement::make('Section')->setAlignment(Alignment::RIGHT)->setStyle($text)->setHeight(25.0))
            ->setFooter(RunningElement::make('Page {page}'))
            ->setPageSetup(
                PageSetup::fromSize(PageSize::A5, PageSetup::ORIENTATION_LANDSCAPE)
                    ->setPadding(24.0, 30.0, 36.0, 42.0)
                    ->setBackgroundColor('#FAFAFA')
                    ->setBackgroundImage(Image::fromData('png', 'image/png', 10, 20))
                    ->setBackgroundSize(PageSetup::BG_SIZE_CONTAIN)
                    ->setBackgroundPosition('top left')
                    ->setBackgroundRepeat('repeat')
                    ->setColumnCount(2)
                    ->setColumnGap(12.0)
            )
            ->addElement(TableOfContents::make(2, 'Sommaire'))
            ->addElement(Heading::make('Titre', 2, 'titre', $text))
            ->addElement($paragraph)
            ->addElement($list)
            ->addElement(Blockquote::make()->addElement($paragraph)->addElement(Blockquote::make()->addText('Quote')))
            ->addElement(CodeBlock::make("<?php\n\techo 1;", 'php'))
            ->addElement(Bookmark::make('here'))
            ->addElement($table)
            ->addElement(Image::make('/images/logo.png', 64, 32, 'Logo'))
            ->addElement(Image::fromData("\x89PNG\x00\xFF", 'image/png', 64, 32, 'Embedded'))
            ->addElement(new PageBreak())
            ->addElement(
                HorizontalRule::make()->setWidth(70.0)->setThickness(2.0)->setColor('#ABCDEF')
                    ->setAlignment(Alignment::RIGHT)->setMargins(1.0, 2.0)
            )
            ->addElement(HorizontalRule::make()->setWidth('50%'))
            ->addElement(
                TextZone::make(20.0, 30.0, 150.0, 60.0)->setPadding(8.0)->setBackgroundColor('#FFFFFF')
                    ->setBorder('#000000', 1.5)->setOverflow(TextZone::OVERFLOW_ELLIPSIS)->addParagraph($paragraph)
            );

        return (new Document('docx', 'Complet'))
            ->setMetadata('custom', ['a' => 1, 'b' => [true, null, 1.5]])
            ->setProperties(new Metadata(
                'Alice',
                'Sujet',
                'Description',
                'un, deux',
                new \DateTimeImmutable('2024-01-02T03:04:05+02:00'),
                new \DateTimeImmutable('2025-06-07T08:09:10-05:00'),
                'fr-FR',
            ))
            ->setDefaultTextStyle($text)
            ->setHeader(RunningElement::make('Top {title}')->setAlignment(Alignment::LEFT)->setHeight(40.0))
            ->setFooter(RunningElement::make('{page}/{pages}')->setStyle($text))
            ->setWatermark(new Watermark('BROUILLON', 48.0, '#FF0000', 0.5, 30.0, 'Courier'))
            ->setProtection(new PdfProtection('user', 'owner', false, false, false, false))
            ->addSection($section)
            ->addSection(Section::make('cover')->hideHeader()->hideFooter());
    }

    /** @param array<string, true> $seen */
    private static function collectObjects(mixed $value, array &$seen): void
    {
        if (is_object($value)) {
            $seen[$value::class] = true;
        }

        if (is_object($value) || is_array($value)) {
            foreach ((array) $value as $child) {
                self::collectObjects($child, $seen);
            }
        }
    }
}
