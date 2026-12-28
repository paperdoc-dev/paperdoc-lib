<?php

declare(strict_types=1);

namespace Paperdoc\Factory;

use Paperdoc\Contracts\BlockElementInterface;
use Paperdoc\Contracts\DocumentElementInterface;
use Paperdoc\Document\Blockquote;
use Paperdoc\Document\Bookmark;
use Paperdoc\Document\CodeBlock;
use Paperdoc\Document\Footnote;
use Paperdoc\Document\Heading;
use Paperdoc\Document\HorizontalRule;
use Paperdoc\Document\Image;
use Paperdoc\Document\Link\TextLink;
use Paperdoc\Document\ListBlock;
use Paperdoc\Document\ListItem;
use Paperdoc\Document\PageBreak;
use Paperdoc\Document\Paragraph;
use Paperdoc\Document\Style\PageSetup;
use Paperdoc\Document\Style\ParagraphStyle;
use Paperdoc\Document\Style\RunningElement;
use Paperdoc\Document\Style\TableStyle;
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Document\Style\Watermark;
use Paperdoc\Document\Table;
use Paperdoc\Document\TableCell;
use Paperdoc\Document\TableOfContents;
use Paperdoc\Document\TableRow;
use Paperdoc\Document\TextRun;
use Paperdoc\Document\TextZone;
use Paperdoc\Enum\Alignment;
use Paperdoc\Enum\BorderStyle;
use Paperdoc\Enum\PageSize;
use Paperdoc\Exceptions\InvalidDocumentException;
use Paperdoc\Support\Cast;

/**
 * Builds the elements and styles of a document from the arrays their
 * jsonSerialize() gives.
 *
 * The data is not trusted. {@see Payload} sets the rules: a missing key
 * gives the default of the model, a value the model cannot take is an
 * {@see InvalidDocumentException}.
 */
final class DocumentHydrator
{
    /**
     * @param array<string, mixed> $data
     */
    public static function elementFromArray(array $data): DocumentElementInterface
    {
        $type = Payload::string($data, 'type', '');

        return match ($type) {
            'heading' => self::headingFromArray($data),
            'paragraph' => self::paragraphFromArray($data),
            'list' => self::listFromArray($data),
            'blockquote' => self::blockquoteFromArray($data),
            'code_block' => self::codeBlockFromArray($data),
            'bookmark' => self::bookmarkFromArray($data),
            'table' => self::tableFromArray($data),
            'image' => self::imageFromArray($data),
            'page_break' => new PageBreak(),
            'horizontal_rule' => self::horizontalRuleFromArray($data),
            'text_zone' => self::textZoneFromArray($data),
            'toc' => self::tableOfContentsFromArray($data),
            default => throw new InvalidDocumentException(sprintf(
                'Unsupported document element type "%s".',
                $type
            )),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function headingFromArray(array $data): Heading
    {
        $heading = new Heading(
            Payload::int($data, 'level', 1),
            Payload::string($data, 'id', ''),
        );

        foreach (self::runsFromArray($data['runs'] ?? null, Payload::string($data, 'text', '')) as $run) {
            $heading->addRun($run);
        }

        return $heading;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function paragraphFromArray(array $data): Paragraph
    {
        $paragraph = new Paragraph(self::paragraphStyleFromArrayOrNull($data['style'] ?? null));

        foreach (self::runsFromArray($data['runs'] ?? null, Payload::string($data, 'text', '')) as $run) {
            $paragraph->addRun($run);
        }

        return $paragraph;
    }

    /**
     * @return TextRun[]
     */
    public static function runsFromArray(mixed $items, string $fallbackText = ''): array
    {
        $runs = [];

        foreach (Payload::maps('runs', $items) as $item) {
            $footnote = Payload::map('footnote', $item['footnote'] ?? null);

            $runs[] = new TextRun(
                Payload::string($item, 'text'),
                self::textStyleFromArrayOrNull($item['style'] ?? null),
                self::textLinkFromArrayOrNull($item['link'] ?? null),
                $footnote !== null ? Footnote::fromArray($footnote) : null,
            );
        }

        return $runs !== [] || $fallbackText === '' ? $runs : [new TextRun($fallbackText)];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function listFromArray(array $data): ListBlock
    {
        $list = new ListBlock(
            Payload::string($data, 'style', ListBlock::STYLE_BULLET),
            Payload::int($data, 'start', 1),
        );

        foreach (Payload::maps('items', $data['items'] ?? null) as $itemData) {
            $list->addItem(self::listItemFromArray($itemData));
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function listItemFromArray(array $data): ListItem
    {
        $item = new ListItem();

        foreach (self::runsFromArray($data['runs'] ?? null, Payload::string($data, 'text', '')) as $run) {
            $item->addRun($run);
        }

        foreach (Payload::maps('blocks', $data['blocks'] ?? null) as $blockData) {
            $block = self::elementFromArray($blockData);

            if (! $block instanceof BlockElementInterface) {
                throw new InvalidDocumentException('List item child must be a block element.');
            }

            $item->addBlock($block);
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function blockquoteFromArray(array $data): Blockquote
    {
        $quote = new Blockquote();

        foreach (Payload::maps('elements', $data['elements'] ?? null) as $elementData) {
            $quote->addElement(self::elementFromArray($elementData));
        }

        return $quote;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function codeBlockFromArray(array $data): CodeBlock
    {
        return new CodeBlock(
            Payload::string($data, 'code', ''),
            Payload::string($data, 'language', ''),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function bookmarkFromArray(array $data): Bookmark
    {
        return new Bookmark(Payload::string($data, 'id', ''));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function tableOfContentsFromArray(array $data): TableOfContents
    {
        return new TableOfContents(
            Payload::int($data, 'maxLevel', 3),
            Payload::string($data, 'title', 'Table of Contents'),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function tableFromArray(array $data): Table
    {
        $table = new Table(self::tableStyleFromArrayOrNull($data['style'] ?? null));
        $table->setColumnWidths(Payload::floats($data, 'columnWidths'));

        foreach (Payload::maps('rows', $data['rows'] ?? null) as $rowData) {
            $table->addRow(self::tableRowFromArray($rowData));
        }

        return $table;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function tableRowFromArray(array $data): TableRow
    {
        $row = new TableRow();
        $row->setHeader(Payload::bool($data, 'isHeader'));

        foreach (Payload::maps('cells', $data['cells'] ?? null) as $cellData) {
            $row->addCell(self::tableCellFromArray($cellData));
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function tableCellFromArray(array $data): TableCell
    {
        $cell = new TableCell();
        $cell->setColspan(Payload::int($data, 'colspan', 1));
        $cell->setRowspan(Payload::int($data, 'rowspan', 1));

        foreach (Payload::maps('elements', $data['elements'] ?? null) as $elementData) {
            $cell->addElement(self::elementFromArray($elementData));
        }

        // The same shorthand as the text of a paragraph without runs.
        $text = Payload::string($data, 'text', '');

        if ($text !== '' && $cell->getElements() === []) {
            $cell->addElement((new Paragraph())->addRun(new TextRun($text)));
        }

        return $cell;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function imageFromArray(array $data): Image
    {
        $dataUri = Payload::string($data, 'dataUri', '');

        $image = new Image(
            // An image is a source, embedded data, or both.
            Payload::string($data, 'src', $dataUri !== '' ? '' : null),
            Payload::pixels($data, 'width', 0),
            Payload::pixels($data, 'height', 0),
            Payload::string($data, 'alt', ''),
        );

        if ($dataUri !== '') {
            [$bytes, $mimeType] = self::decodeDataUri($dataUri);
            $image->setData($bytes, Payload::string($data, 'mimeType', $mimeType));
        }

        return $image;
    }

    /**
     * @return array{string, string} the data and its media type
     */
    private static function decodeDataUri(string $dataUri): array
    {
        $parts = explode(',', $dataUri, 2);
        $parameters = explode(';', strtolower($parts[0]));
        $bytes = false;

        if (isset($parts[1]) && str_starts_with($parameters[0], 'data:')) {
            $bytes = in_array('base64', $parameters, true) ? base64_decode($parts[1], true) : rawurldecode($parts[1]);
        }

        if ($bytes === false) {
            throw Payload::unexpected('dataUri', 'a data URI', $dataUri);
        }

        return [$bytes, substr($parameters[0], strlen('data:'))];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function horizontalRuleFromArray(array $data): HorizontalRule
    {
        return HorizontalRule::make()
            // A number of points, or a text such as '50%'.
            ->setWidth(is_int($data['width'] ?? null) || is_float($data['width'] ?? null)
                ? Payload::float($data, 'width', 0.0)
                : Payload::string($data, 'width', '100%'))
            ->setThickness(Payload::float($data, 'thickness', 0.5))
            ->setColor(Payload::string($data, 'color', '#999999'))
            ->setAlignment(Payload::enum($data, 'alignment', Alignment::CENTER))
            ->setMarginTop(Payload::float($data, 'marginTop', 6.0))
            ->setMarginBottom(Payload::float($data, 'marginBottom', 6.0));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function textZoneFromArray(array $data): TextZone
    {
        $zone = new TextZone(
            Payload::float($data, 'x', 0.0),
            Payload::float($data, 'y', 0.0),
            Payload::float($data, 'width', 200.0),
            Payload::float($data, 'height', 100.0),
        );

        $zone->setPadding(Payload::float($data, 'padding', 0.0));
        $zone->setBackgroundColor(Payload::nullableString($data, 'backgroundColor'));

        $borderColor = Payload::string($data, 'borderColor', '');
        $borderWidth = Payload::float($data, 'borderWidth', 0.5);

        if ($borderColor !== '') {
            $zone->setBorder($borderColor, $borderWidth);
        }

        try {
            $zone->setOverflow(Payload::string($data, 'overflow', TextZone::OVERFLOW_CLIP));
        } catch (\InvalidArgumentException $e) {
            throw new InvalidDocumentException($e->getMessage(), 0, $e);
        }

        foreach (Payload::maps('paragraphs', $data['paragraphs'] ?? null) as $paragraphData) {
            $zone->addParagraph(self::paragraphFromArray($paragraphData));
        }

        return $zone;
    }

    public static function textStyleFromArrayOrNull(mixed $data): ?TextStyle
    {
        $map = Payload::map('style', $data);

        if ($map === null) {
            return null;
        }

        return TextStyle::make()
            ->setFontFamily(Payload::string($map, 'fontFamily', 'Helvetica'))
            ->setFontSize(Payload::float($map, 'fontSize', 12.0))
            ->setColor(Payload::string($map, 'color', '#000000'))
            ->setBold(Payload::bool($map, 'bold'))
            ->setItalic(Payload::bool($map, 'italic'))
            ->setUnderline(Payload::bool($map, 'underline'))
            ->setStrikethrough(Payload::bool($map, 'strikethrough'))
            ->setHighlight(Payload::nullableString($map, 'highlight'))
            ->setLetterSpacing(Payload::float($map, 'letterSpacing', 0.0));
    }

    public static function paragraphStyleFromArrayOrNull(mixed $data): ?ParagraphStyle
    {
        $map = Payload::map('style', $data);

        if ($map === null) {
            return null;
        }

        return ParagraphStyle::make()
            ->setAlignment(Payload::enum($map, 'alignment', Alignment::LEFT))
            ->setSpaceBefore(Payload::float($map, 'spaceBefore', 0.0))
            ->setSpaceAfter(Payload::float($map, 'spaceAfter', 6.0))
            ->setLineSpacing(Payload::float($map, 'lineSpacing', 1.15))
            ->setHeadingLevel(isset($map['headingLevel']) ? Payload::int($map, 'headingLevel', 0) : null)
            ->setFirstLineIndent(Payload::float($map, 'firstLineIndent', 0.0));
    }

    public static function tableStyleFromArrayOrNull(mixed $data): ?TableStyle
    {
        $map = Payload::map('style', $data);

        if ($map === null) {
            return null;
        }

        return TableStyle::make()
            ->setAlignment(Payload::enum($map, 'alignment', Alignment::LEFT))
            ->setBorderStyle(Payload::enum($map, 'borderStyle', BorderStyle::SOLID))
            ->setBorderWidth(Payload::float($map, 'borderWidth', 0.5))
            ->setBorderColor(Payload::string($map, 'borderColor', '#000000'))
            ->setCellPadding(Payload::float($map, 'cellPadding', 4.0))
            ->setHeaderBg(Payload::nullableString($map, 'headerBg', '#f3f4f6'))
            ->setStripedBg(Payload::nullableString($map, 'stripedBg'));
    }

    public static function textLinkFromArrayOrNull(mixed $data): ?TextLink
    {
        $map = Payload::map('link', $data);

        if ($map === null) {
            return null;
        }

        return new TextLink(
            Payload::string($map, 'url', ''),
            Payload::string($map, 'anchor', ''),
            Payload::string($map, 'title', ''),
        );
    }

    public static function runningElementFromArrayOrNull(mixed $data): ?RunningElement
    {
        $map = Payload::map('header', $data);

        if ($map === null) {
            return null;
        }

        return RunningElement::make(Payload::string($map, 'template', ''))
            ->setAlignment(Payload::enum($map, 'alignment', Alignment::CENTER))
            ->setStyle(self::textStyleFromArrayOrNull($map['style'] ?? null) ?? TextStyle::make()->setFontSize(9.0)->setColor('#6B7280'))
            ->setHeight(Payload::float($map, 'height', 30.0));
    }

    public static function watermarkFromArrayOrNull(mixed $data): ?Watermark
    {
        $map = Payload::map('watermark', $data);

        if ($map === null) {
            return null;
        }

        return new Watermark(
            Payload::string($map, 'text'),
            Payload::float($map, 'fontSize', 60.0),
            Payload::string($map, 'color', '#C8C8C8'),
            Payload::float($map, 'opacity', 0.35),
            Payload::float($map, 'angle', -45.0),
            Payload::string($map, 'fontFamily', 'Helvetica'),
        );
    }

    public static function pageSetupFromArrayOrNull(mixed $data): ?PageSetup
    {
        $map = Payload::map('pageSetup', $data);

        if ($map === null) {
            return null;
        }

        $orientation = self::orientationFromArray($map);
        $isLandscape = $orientation === PageSetup::ORIENTATION_LANDSCAPE;

        // A missing dimension is the one of the default page, turned as asked.
        $width = Payload::float($map, 'width', $isLandscape ? 841.89 : 595.28);
        $height = Payload::float($map, 'height', $isLandscape ? 595.28 : 841.89);
        $setup = new PageSetup($width, $height);

        if (($map['size'] ?? '') !== '') {
            $setup->setSize(Payload::enum($map, 'size', PageSize::A4), $orientation);
        } elseif ($width === $height && $isLandscape) {
            // The dimensions tell the orientation, except on a square page.
            $setup->landscape();
        }

        $padding = Payload::map('padding', $map['padding'] ?? null);

        if ($padding !== null) {
            $setup->setPadding(
                Payload::float($padding, 'top', 40.0),
                Payload::float($padding, 'right', 40.0),
                Payload::float($padding, 'bottom', 40.0),
                Payload::float($padding, 'left', 40.0),
            );
        }

        $backgroundImage = Payload::map('backgroundImage', $map['backgroundImage'] ?? null);

        $setup->setBackgroundColor(Payload::nullableString($map, 'backgroundColor'));
        $setup->setBackgroundImage($backgroundImage !== null ? self::imageFromArray($backgroundImage) : null);
        $setup->setBackgroundSize(Payload::string($map, 'backgroundSize', PageSetup::BG_SIZE_COVER));
        $setup->setBackgroundPosition(Payload::string($map, 'backgroundPosition', 'center center'));
        $setup->setBackgroundRepeat(Payload::string($map, 'backgroundRepeat', 'no-repeat'));
        $setup->setColumnCount(Payload::int($map, 'columnCount', 1));
        $setup->setColumnGap(Payload::float($map, 'columnGap', 18.0));

        return $setup;
    }

    /**
     * @param array<string, mixed> $map
     */
    private static function orientationFromArray(array $map): string
    {
        $orientations = [PageSetup::ORIENTATION_PORTRAIT, PageSetup::ORIENTATION_LANDSCAPE];
        $written = Payload::string($map, 'orientation', PageSetup::ORIENTATION_PORTRAIT);

        if (in_array($written, $orientations, true)) {
            return $written;
        }

        // Up to v1.1.5, PageSetup::setSize() stored any text ("P", "Landscape")
        // and turned the page for the exact word "landscape" only. In a
        // document saved by these versions, the dimensions are the page that
        // was laid out, whatever the text says.
        if (isset($map['width'], $map['height'])) {
            return Payload::float($map, 'width', 0.0) > Payload::float($map, 'height', 0.0)
                ? PageSetup::ORIENTATION_LANDSCAPE
                : PageSetup::ORIENTATION_PORTRAIT;
        }

        $orientation = strtolower(trim($written));

        return in_array($orientation, $orientations, true)
            ? $orientation
            : throw Payload::unexpected('orientation', 'portrait or landscape', $written);
    }

    /**
     * @return list<mixed>
     */
    public static function asList(mixed $value): array
    {
        return Cast::asList($value);
    }

    /**
     * @return array<string, mixed>
     */
    public static function asMap(mixed $value): array
    {
        return Cast::asMap($value);
    }

    public static function asString(mixed $value, string $default = ''): string
    {
        return Cast::asString($value, $default);
    }

    public static function asInt(mixed $value, int $default = 0): int
    {
        return Cast::asInt($value, $default);
    }

    public static function asFloat(mixed $value, float $default = 0.0): float
    {
        return Cast::asFloat($value, $default);
    }

    public static function asBool(mixed $value, bool $default = false): bool
    {
        return Cast::asBool($value, $default);
    }
}
