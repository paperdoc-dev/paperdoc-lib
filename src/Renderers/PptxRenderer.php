<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Image, Paragraph, Section, Table, TableCell, TextRun};
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\{Cast, ImageSource, Xml};

/**
 * Renderer PPTX natif utilisant ZipArchive + XML.
 *
 * Génère des fichiers Office Open XML (PresentationML) valides
 * sans aucune dépendance tierce. Chaque section devient une slide : ses
 * textes, tableaux et images y sont empilés dans l'ordre du document, et
 * réduits ensemble quand ils dépassent la hauteur de la slide.
 *
 * @phpstan-type Picture array{name: string, alt: string, cx: int, cy: int}
 * @phpstan-type Block array{kind: 'text', paragraphs: list<Paragraph>}|array{kind: 'table', table: Table}|array{kind: 'picture', picture: Picture}
 */
class PptxRenderer extends AbstractRenderer
{
    private const SLIDE_WIDTH  = 9144000; // 10" in EMUs
    private const SLIDE_HEIGHT = 6858000; // 7.5" in EMUs
    private const MARGIN       = 457200;  // 0.5" in EMUs

    private const CONTENT_WIDTH  = self::SLIDE_WIDTH - 2 * self::MARGIN;
    private const CONTENT_HEIGHT = self::SLIDE_HEIGHT - 2 * self::MARGIN;

    private const EMU_PER_PIXEL = 9525;
    private const EMU_PER_POINT = 12700;

    private const BLOCK_GAP      = 91440;  // 0.1", between two stacked blocks
    private const TEXT_INSET_X   = 182880; // default left + right insets of a text body
    private const TEXT_INSET_Y   = 91440;  // default top + bottom insets of a text body
    private const ROW_HEIGHT     = 370840;
    private const CELL_FONT_SIZE = 1400;   // hundredths of a point

    /**
     * Largest position or size of a shape, so that their sum fits in 32
     * bits too: LibreOffice takes a coordinate that does not for 0, which
     * puts what follows a very long table back on top of the slide.
     */
    private const MAX_COORDINATE = 0x3FFFFFFF;

    /** Smallest percentage a slide is reduced to; what still does not fit runs off the bottom. */
    private const MIN_SCALE = 25;

    /** Average width of a character relative to the font size (a wide one counts for two). */
    private const CHAR_WIDTH = 0.55;

    /** Columns a single cell may span, whatever the source document asks for. */
    private const MAX_CELL_SPAN = 75;

    /** ST_TextFontSize, in hundredths of a point. */
    private const MIN_FONT_SIZE = 100;
    private const MAX_FONT_SIZE = 400000;

    /**
     * Extension carrying the level of a heading. PresentationML has no
     * such notion outside the title placeholder, and the size of the text
     * is not a reliable hint; applications ignore an extension they do not
     * know. PptxParser reads it back.
     */
    private const HEADING_EXT_URI = '{6A1E5D0C-3F0B-4C52-9B7E-52D1A7C0E9F4}';
    private const HEADING_EXT_NS  = 'https://paperdoc.dev/ns/pptx';

    /** Picture formats PowerPoint displays, by media type => extension declared in [Content_Types].xml. */
    private const MEDIA_EXTENSIONS = [
        'image/png'      => 'png',
        'image/jpeg'     => 'jpeg',
        'image/gif'      => 'gif',
        'image/bmp'      => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/tiff'     => 'tiff',
    ];

    /** @var array<string, array{name: string, data: string}> hash of the bytes => part of ppt/media */
    private array $media = [];

    public function getFormat(): string { return 'pptx'; }

    public function render(DocumentInterface $document): string
    {
        // Silenced: it falls back to another directory with a notice.
        $tmp = @tempnam(sys_get_temp_dir(), 'paperdoc_pptx_');

        if ($tmp === false) {
            throw new RendererException('Impossible de créer un fichier temporaire pour le PPTX');
        }

        try {
            $this->buildPptx($document, $tmp);

            $bytes = @file_get_contents($tmp);

            if ($bytes === false) {
                throw new RendererException("Impossible de relire le fichier PPTX : {$tmp}");
            }

            return $bytes;
        } finally {
            @unlink($tmp);
        }
    }

    public function save(DocumentInterface $document, string $filename): void
    {
        $this->ensureDirectoryWritable($filename);
        $this->buildPptx($document, $filename);
    }

    private function buildPptx(DocumentInterface $document, string $filename): void
    {
        try {
            $parts = $this->buildParts($document);
        } finally {
            $this->media = [];
        }

        // Only now that everything is rendered: a document that cannot be
        // must not cost the file it was to replace.
        $zip = new \ZipArchive();

        if ($zip->open($filename, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RendererException("Impossible de créer le fichier PPTX : {$filename}");
        }

        foreach ($parts as $name => $content) {
            if ($zip->addFromString($name, $content) !== true) {
                // Closing would write the parts added so far: a package
                // with a part missing must not be left behind.
                @$zip->close();
                @unlink($filename);

                throw new RendererException("Impossible d'écrire {$name} dans le fichier PPTX : {$filename}");
            }
        }

        // Silenced: the failure is reported by the exception, the PHP
        // warning would say it a second time.
        if (@$zip->close() !== true) {
            throw new RendererException("Impossible de finaliser le fichier PPTX : {$filename}");
        }
    }

    /**
     * @return array<string, string> part name => content
     */
    private function buildParts(DocumentInterface $document): array
    {
        $this->media = [];
        $sections = $document->getSections();

        if (empty($sections)) {
            $sections = [new Section('slide-1')];
        }

        $slideCount = count($sections);

        $parts = [
            '[Content_Types].xml' => $this->buildContentTypes($slideCount),
            '_rels/.rels' => $this->buildRootRels(),
            'ppt/presentation.xml' => $this->buildPresentation($slideCount),
            'ppt/_rels/presentation.xml.rels' => $this->buildPresentationRels($slideCount),
            'ppt/slideMasters/slideMaster1.xml' => $this->buildSlideMaster(),
            'ppt/slideLayouts/slideLayout1.xml' => $this->buildSlideLayout(),
            'ppt/slideMasters/_rels/slideMaster1.xml.rels' => $this->buildSlideMasterRels(),
            'ppt/slideLayouts/_rels/slideLayout1.xml.rels' => $this->buildSlideLayoutRels(),
            'ppt/theme/theme1.xml' => $this->buildTheme(),
            'docProps/core.xml' => $this->buildCoreMeta($document),
        ];

        $slideNum = 0;

        foreach ($sections as $section) {
            $slideNum++;
            $pictures = [];
            $parts["ppt/slides/slide{$slideNum}.xml"] = $this->buildSlide($section, $pictures);
            $parts["ppt/slides/_rels/slide{$slideNum}.xml.rels"] = $this->buildSlideRels($pictures);
        }

        foreach ($this->media as $file) {
            $parts["ppt/media/{$file['name']}"] = $file['data'];
        }

        return $parts;
    }

    /* =============================================================
     | Slide Building
     |============================================================= */

    /**
     * @param array<string, string> $pictures filled with the pictures of the slide: relationship id => file name in ppt/media
     */
    private function buildSlide(Section $section, array &$pictures): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
              . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
              . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">';
        $xml .= '<p:cSld><p:spTree>';
        $xml .= '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>';
        $xml .= '<p:grpSpPr/>';

        $blocks = $this->fitPictures($this->collectBlocks($section));
        $scale = $this->fittingScale($blocks);
        $y = self::MARGIN;

        foreach ($blocks as $i => $block) {
            $shapeId = $i + 2; // 1 is the shape tree
            $height = min($this->blockHeight($block, $scale), self::MAX_COORDINATE);

            if ($block['kind'] === 'text') {
                // Text alone keeps the whole slide to grow into.
                $boxHeight = count($blocks) === 1 ? self::CONTENT_HEIGHT : $height;
                $body = implode('', array_map($this->renderParagraphXml(...), $block['paragraphs']));
                $xml .= $this->wrapInTextBox($body, $shapeId, $y, $boxHeight, $scale);
            } elseif ($block['kind'] === 'table') {
                $xml .= $this->wrapInGraphicFrame($this->renderTableXml($block['table'], $scale), $shapeId, $y, $height);
            } else {
                $relId = 'rId' . (count($pictures) + 2); // rId1 is the layout
                $pictures[$relId] = $block['picture']['name'];
                $xml .= $this->renderPictureXml($block['picture'], $shapeId, $relId, $y);
            }

            $y = min($y + $height + self::BLOCK_GAP, self::MAX_COORDINATE);
        }

        $xml .= '</p:spTree></p:cSld>';
        $xml .= '</p:sld>';

        return $xml;
    }

    /* =============================================================
     | Slide Layout
     |============================================================= */

    /**
     * What the slide shows, in document order: consecutive paragraphs
     * share a text box, each table and each picture is a shape of its own.
     *
     * @return list<Block>
     */
    private function collectBlocks(Section $section): array
    {
        $blocks = [];
        $paragraphs = [];

        foreach ($this->flattenBlocks($section->getElements()) as $element) {
            if ($element instanceof Paragraph) {
                $paragraphs[] = $element;

                continue;
            }

            $block = null;

            if ($element instanceof Table && $element->getColumnCount() > 0) {
                $block = ['kind' => 'table', 'table' => $element];
            } elseif ($element instanceof Image && ($picture = $this->embedPicture($element)) !== null) {
                $block = ['kind' => 'picture', 'picture' => $picture];
            }

            if ($block === null) {
                continue;
            }

            if ($paragraphs !== []) {
                $blocks[] = ['kind' => 'text', 'paragraphs' => $paragraphs];
                $paragraphs = [];
            }

            $blocks[] = $block;
        }

        if ($paragraphs !== []) {
            $blocks[] = ['kind' => 'text', 'paragraphs' => $paragraphs];
        }

        return $blocks;
    }

    /**
     * Reduces the pictures of a slide that is too full before its text is
     * touched, down to a third of the slide altogether.
     *
     * @param  list<Block> $blocks
     * @return list<Block>
     */
    private function fitPictures(array $blocks): array
    {
        $pictures = 0;
        $others = self::BLOCK_GAP * (count($blocks) - 1);

        foreach ($blocks as $block) {
            if ($block['kind'] === 'picture') {
                $pictures += $block['picture']['cy'];
            } else {
                $others += $this->blockHeight($block, 100);
            }
        }

        $room = max(self::CONTENT_HEIGHT - $others, intdiv(self::CONTENT_HEIGHT, 3));

        if ($pictures <= $room) {
            return $blocks;
        }

        $fitted = [];

        foreach ($blocks as $block) {
            if ($block['kind'] === 'picture') {
                $picture = $block['picture'];
                $picture['cx'] = max(1, intdiv($picture['cx'] * $room, $pictures));
                $picture['cy'] = max(1, intdiv($picture['cy'] * $room, $pictures));
                $block = ['kind' => 'picture', 'picture' => $picture];
            }

            $fitted[] = $block;
        }

        return $fitted;
    }

    /**
     * Largest percentage at which the text and tables of the slide are
     * estimated to fit in its height.
     *
     * @param list<Block> $blocks
     */
    private function fittingScale(array $blocks): int
    {
        // Decided first: measuring thousands of rows at every step to end
        // up here would be a waste.
        if ($this->slideHeight($blocks, self::MIN_SCALE) > self::CONTENT_HEIGHT) {
            return self::MIN_SCALE;
        }

        $scale = 100;

        while ($scale > self::MIN_SCALE && $this->slideHeight($blocks, $scale) > self::CONTENT_HEIGHT) {
            $scale -= 5;
        }

        return $scale;
    }

    /**
     * @param list<Block> $blocks
     */
    private function slideHeight(array $blocks, int $scale): int
    {
        $height = self::BLOCK_GAP * (count($blocks) - 1);

        foreach ($blocks as $block) {
            $height += $this->blockHeight($block, $scale);
        }

        return $height;
    }

    /**
     * Height a block takes, in EMUs.
     *
     * @param Block $block
     */
    private function blockHeight(array $block, int $scale): int
    {
        if ($block['kind'] === 'picture') {
            return $block['picture']['cy'];
        }

        if ($block['kind'] === 'table') {
            return array_sum($this->rowHeights($block['table'], $scale));
        }

        $height = self::TEXT_INSET_Y;

        foreach ($block['paragraphs'] as $paragraph) {
            $size = 0;

            foreach ($paragraph->getRuns() as $run) {
                $size = max($size, $this->runFontSize($run, $paragraph->getStyle()?->getHeadingLevel()));
            }

            $height += $this->textHeight(
                $paragraph->getPlainText(),
                ($size > 0 ? $size : 1800) * $scale / 100,
                self::CONTENT_WIDTH - self::TEXT_INSET_X,
            );
        }

        return $height;
    }

    /**
     * Estimated height of a text once wrapped. There are no font metrics
     * to rely on (the font is the reader's), so characters are given an
     * average width, on the generous side.
     *
     * @param float $size  font size, in hundredths of a point
     * @param int   $width width available, in EMUs
     */
    private function textHeight(string $text, float $size, int $width): int
    {
        $em = $size / 100 * self::EMU_PER_POINT;
        $lines = 0;

        foreach ($this->splitLines($text) as $line) {
            $wrapped = (int) ceil(mb_strwidth($line, 'UTF-8') * self::CHAR_WIDTH * $em / max(1, $width));
            // However narrow the column, a line holds a character.
            $lines += max(1, min($wrapped, mb_strlen($line, 'UTF-8')));
        }

        return (int) ceil($lines * 1.2 * $em);
    }

    /**
     * Line breaks inside a paragraph, vertical tab (the soft return of
     * PowerPoint) and form feed included.
     *
     * @return list<string>
     */
    private function splitLines(string $text): array
    {
        return preg_split('/\r\n|[\r\n\x0B\x0C]/', $text) ?: [$text];
    }

    /* =============================================================
     | Text
     |============================================================= */

    private function renderParagraphXml(Paragraph $paragraph): string
    {
        $xml = '<a:p>';

        $style = $paragraph->getStyle();
        $headingLevel = $style?->getHeadingLevel();

        if ($headingLevel !== null) {
            $xml .= '<a:pPr lvl="0"><a:extLst><a:ext uri="' . self::HEADING_EXT_URI . '">'
                  . '<pd:heading xmlns:pd="' . self::HEADING_EXT_NS . "\" level=\"{$headingLevel}\"/>"
                  . '</a:ext></a:extLst></a:pPr>';
        }

        foreach ($paragraph->getRuns() as $run) {
            $xml .= $this->renderRunXml($run, $headingLevel);
        }

        $xml .= '</a:p>';

        return $xml;
    }

    private function renderRunXml(TextRun $run, ?int $headingLevel = null): string
    {
        $style = $run->getStyle();

        $bold = $headingLevel !== null || $style?->isBold() === true;
        $italic = $style?->isItalic() === true;
        $underline = $style?->isUnderline() === true;

        $rPr = '<a:rPr lang="fr-FR" dirty="0"';
        if ($bold) {
            $rPr .= ' b="1"';
        }
        if ($italic) {
            $rPr .= ' i="1"';
        }
        if ($underline) {
            $rPr .= ' u="sng"';
        }
        $rPr .= " sz=\"{$this->runFontSize($run, $headingLevel)}\"";
        $rPr .= '/>';

        return $this->renderTextXml($run->getText(), $rPr);
    }

    /**
     * Font size of a run, in hundredths of a point.
     */
    private function runFontSize(TextRun $run, ?int $headingLevel): int
    {
        $size = (int) (($run->getStyle()?->getFontSize() ?? 0.0) * 100);

        if ($size > 0) {
            return max(self::MIN_FONT_SIZE, min(self::MAX_FONT_SIZE, $size));
        }

        return match ($headingLevel) {
            null => 1800,
            1 => 3200,
            2 => 2600,
            3 => 2200,
            default => 2000,
        };
    }

    /**
     * A line feed inside `a:t` is not a line break: each line is a run of
     * its own, separated by `a:br`.
     *
     * @param string $rPr the `a:rPr` element of the runs
     */
    private function renderTextXml(string $text, string $rPr): string
    {
        $xml = '';

        foreach ($this->splitLines($text) as $i => $line) {
            if ($i > 0) {
                $xml .= "<a:br>{$rPr}</a:br>";
            }

            if ($line !== '') {
                $xml .= "<a:r>{$rPr}<a:t>{$this->escapeXml($line)}</a:t></a:r>";
            }
        }

        return $xml;
    }

    /* =============================================================
     | Tables
     |============================================================= */

    /**
     * Columns each cell covers, row by row. Every row ends up as wide as
     * the grid: PowerPoint does not open a table whose rows have fewer
     * cells than it has columns.
     *
     * The grid is as wide as the shortest row in which every cell still
     * has a column to start in: a last cell reaching further (`colspan="100"`,
     * the usual way to write "the whole row") stops at the edge.
     *
     * @return array{int, list<list<int>>} number of columns, spans of the cells of each row
     */
    private function tableGrid(Table $table): array
    {
        $rows = [];
        $needed = 0;

        foreach ($table->getRows() as $row) {
            $spans = [];

            foreach ($row->getCells() as $cell) {
                $spans[] = max(1, min(self::MAX_CELL_SPAN, $cell->getColspan()));
            }

            $rows[] = $spans;
            $needed = max($needed, array_sum(array_slice($spans, 0, -1)) + 1);
        }

        $columns = null;

        foreach ($rows as $spans) {
            $width = array_sum($spans);

            if ($width >= $needed && ($columns === null || $width < $columns)) {
                $columns = $width;
            }
        }

        $columns ??= $needed;
        $grid = [];

        foreach ($rows as $spans) {
            $last = array_pop($spans);

            if ($last !== null) {
                $spans[] = min($last, $columns - array_sum($spans));
            }

            $grid[] = $spans;
        }

        return [$columns, $grid];
    }

    /**
     * @return list<int> height of each row, in EMUs
     */
    private function rowHeights(Table $table, int $scale): array
    {
        [$columns, $grid] = $this->tableGrid($table);
        $columnWidth = intdiv(self::CONTENT_WIDTH, max(1, $columns));
        $insetX = $this->cellInsetX($columnWidth);
        $minimum = intdiv(self::ROW_HEIGHT * $scale, 100);
        $heights = [];

        foreach ($table->getRows() as $r => $row) {
            $height = $minimum;

            foreach ($row->getCells() as $c => $cell) {
                $width = $columnWidth * ($grid[$r][$c] ?? 1) - $insetX;
                $cellHeight = intdiv(self::TEXT_INSET_Y * $scale, 100);

                foreach ($this->cellTexts($cell) as $text) {
                    $cellHeight += $this->textHeight($text, self::CELL_FONT_SIZE * $scale / 100, max(1, $width));
                }

                $height = max($height, $cellHeight);
            }

            // A least height: the reader extends the row to its text. A row
            // as high as the slide is enough to leave the next block out.
            $heights[] = min($height, self::SLIDE_HEIGHT);
        }

        return $heights;
    }

    /**
     * Left and right insets of a cell together. The default ones are as
     * wide as a column of a table that has 45 of them.
     */
    private function cellInsetX(int $columnWidth): int
    {
        return min(self::TEXT_INSET_X, intdiv($columnWidth, 4));
    }

    /**
     * @return list<string> text of each paragraph of the cell, lists and other blocks included
     */
    private function cellTexts(TableCell $cell): array
    {
        $texts = [];

        foreach ($this->flattenBlocks($cell->getElements()) as $element) {
            if ($element instanceof Paragraph) {
                $texts[] = $element->getPlainText();
            }
        }

        return $texts;
    }

    private function renderTableXml(Table $table, int $scale): string
    {
        [$columns, $grid] = $this->tableGrid($table);
        $heights = $this->rowHeights($table, $scale);
        $colW = intdiv(self::CONTENT_WIDTH, max(1, $columns));
        $insetX = $this->cellInsetX($colW);
        $emptyCell = $this->renderCellXml([], $scale, $insetX);
        $mergedCell = $this->renderCellXml([], $scale, $insetX, ' hMerge="1"');

        $xml = '<a:tbl>';
        $xml .= '<a:tblPr firstRow="1" bandRow="1"/>';
        $xml .= '<a:tblGrid>';

        for ($c = 0; $c < $columns; $c++) {
            $xml .= "<a:gridCol w=\"{$colW}\"/>";
        }

        $xml .= '</a:tblGrid>';

        foreach ($table->getRows() as $r => $row) {
            $xml .= '<a:tr h="' . ($heights[$r] ?? self::ROW_HEIGHT) . '">';
            $filled = 0;

            foreach ($row->getCells() as $c => $cell) {
                $span = $grid[$r][$c] ?? 1;
                $xml .= $this->renderCellXml($this->cellTexts($cell), $scale, $insetX, $span > 1 ? " gridSpan=\"{$span}\"" : '');
                $xml .= str_repeat($mergedCell, $span - 1);
                $filled += $span;
            }

            $xml .= str_repeat($emptyCell, max(0, $columns - $filled));
            $xml .= '</a:tr>';
        }

        $xml .= '</a:tbl>';

        return $xml;
    }

    /**
     * @param list<string> $texts  one per paragraph
     * @param int          $insetX left and right insets together, in EMUs
     */
    private function renderCellXml(array $texts, int $scale, int $insetX, string $attributes = ''): string
    {
        $fontSize = max(self::MIN_FONT_SIZE, intdiv(self::CELL_FONT_SIZE * $scale, 100));
        $rPr = "<a:rPr lang=\"fr-FR\" dirty=\"0\" sz=\"{$fontSize}\"/>";
        $body = '';

        foreach ($texts as $text) {
            $body .= '<a:p>' . $this->renderTextXml($text, $rPr) . '</a:p>';
        }

        // A text body holds at least one paragraph; its end mark sets the
        // height of an empty cell.
        if ($body === '') {
            $body = "<a:p><a:endParaRPr lang=\"fr-FR\" dirty=\"0\" sz=\"{$fontSize}\"/></a:p>";
        }

        $insets = '';

        if ($insetX !== self::TEXT_INSET_X) {
            $inset = intdiv($insetX, 2);
            $insets .= " marL=\"{$inset}\" marR=\"{$inset}\"";
        }

        // A table has no automatic fit: the insets are reduced here too.
        if ($scale !== 100) {
            $inset = intdiv(self::TEXT_INSET_Y * $scale, 200);
            $insets .= " marT=\"{$inset}\" marB=\"{$inset}\"";
        }

        return "<a:tc{$attributes}><a:txBody><a:bodyPr/>{$body}</a:txBody><a:tcPr{$insets}/></a:tc>";
    }

    /* =============================================================
     | Pictures
     |============================================================= */

    /**
     * Adds the bytes of an image to the package, once however many times
     * it is shown.
     *
     * @return Picture|null null when the image cannot be read or is not one PowerPoint displays
     */
    private function embedPicture(Image $image): ?array
    {
        // The source may come from a parsed document: only a local file
        // that is an image by content is copied into the package.
        $data = $image->getData() ?? ImageSource::read($image->getSrc());
        $extension = $data === null ? null : self::MEDIA_EXTENSIONS[ImageSource::mimeType($data) ?? ''] ?? null;

        if ($data === null || $extension === null) {
            return null;
        }

        $hash = hash('sha256', $data);
        $this->media[$hash] ??= [
            'name' => 'image' . (count($this->media) + 1) . ".{$extension}",
            'data' => $data,
        ];

        [$width, $height] = $this->pictureSize($image, $data);

        return ['name' => $this->media[$hash]['name'], 'alt' => $image->getAlt(), 'cx' => $width, 'cy' => $height];
    }

    /**
     * Size of a picture in EMUs, within the margins of the slide and with
     * the proportions asked for (those of the file for a missing side).
     *
     * @return array{int, int}
     */
    private function pictureSize(Image $image, string $data): array
    {
        $info = @getimagesizefromstring($data);
        $naturalWidth = max(1, $info === false ? 1 : $info[0]);
        $naturalHeight = max(1, $info === false ? 1 : $info[1]);

        $width = $image->getWidth();
        $height = $image->getHeight();

        if ($width <= 0) {
            $width = $height > 0 ? $height * $naturalWidth / $naturalHeight : $naturalWidth;
        }

        if ($height <= 0) {
            $height = $width * $naturalHeight / $naturalWidth;
        }

        $width *= self::EMU_PER_PIXEL;
        $height *= self::EMU_PER_PIXEL;
        $ratio = min(1, self::CONTENT_WIDTH / $width, self::CONTENT_HEIGHT / $height);

        return [max(1, (int) ($width * $ratio)), max(1, (int) ($height * $ratio))];
    }

    /**
     * @param Picture $picture
     */
    private function renderPictureXml(array $picture, int $shapeId, string $relId, int $y): string
    {
        $x = self::MARGIN;
        $alt = $this->escapeXml($picture['alt']);

        return '<p:pic>'
            . "<p:nvPicPr><p:cNvPr id=\"{$shapeId}\" name=\"Picture {$shapeId}\" descr=\"{$alt}\"/>"
            . '<p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr>'
            . "<p:blipFill><a:blip r:embed=\"{$relId}\"/><a:stretch><a:fillRect/></a:stretch></p:blipFill>"
            . "<p:spPr><a:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$picture['cx']}\" cy=\"{$picture['cy']}\"/></a:xfrm>"
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>'
            . '</p:pic>';
    }

    /* =============================================================
     | Shapes
     |============================================================= */

    private function wrapInTextBox(string $bodyContent, int $shapeId, int $y, int $cy, int $scale): string
    {
        $x = self::MARGIN;
        $cx = self::CONTENT_WIDTH;
        $bodyPr = $scale === 100
            ? '<a:bodyPr wrap="square" rtlCol="0"/>'
            : '<a:bodyPr wrap="square" rtlCol="0"><a:normAutofit fontScale="' . $scale * 1000 . '"/></a:bodyPr>';

        return '<p:sp>'
            . "<p:nvSpPr><p:cNvPr id=\"{$shapeId}\" name=\"TextBox\"/><p:cNvSpPr txBox=\"1\"/><p:nvPr/></p:nvSpPr>"
            . "<p:spPr><a:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></a:xfrm>"
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>'
            . "<p:txBody>{$bodyPr}<a:lstStyle/>{$bodyContent}</p:txBody>"
            . '</p:sp>';
    }

    private function wrapInGraphicFrame(string $tableContent, int $shapeId, int $y, int $cy): string
    {
        $x = self::MARGIN;
        $cx = self::CONTENT_WIDTH;

        return '<p:graphicFrame>'
            . "<p:nvGraphicFramePr><p:cNvPr id=\"{$shapeId}\" name=\"Table\"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp=\"1\"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>"
            . "<p:xfrm><a:off x=\"{$x}\" y=\"{$y}\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></p:xfrm>"
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table">'
            . $tableContent
            . '</a:graphicData></a:graphic>'
            . '</p:graphicFrame>';
    }

    /* =============================================================
     | Package Structure
     |============================================================= */

    private function buildContentTypes(int $slideCount): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $xml .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $xml .= '<Default Extension="xml" ContentType="application/xml"/>';
        $xml .= '<Default Extension="png" ContentType="image/png"/>';
        $xml .= '<Default Extension="jpeg" ContentType="image/jpeg"/>';
        $xml .= '<Default Extension="gif" ContentType="image/gif"/>';
        $xml .= '<Default Extension="bmp" ContentType="image/bmp"/>';
        $xml .= '<Default Extension="tiff" ContentType="image/tiff"/>';
        $xml .= '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>';
        $xml .= '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>';
        $xml .= '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>';
        $xml .= '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>';
        $xml .= '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>';

        for ($i = 1; $i <= $slideCount; $i++) {
            $xml .= "<Override PartName=\"/ppt/slides/slide{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.presentationml.slide+xml\"/>";
        }

        $xml .= '</Types>';

        return $xml;
    }

    private function buildRootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '</Relationships>';
    }

    private function buildPresentation(int $slideCount): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
              . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
              . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">';
        $xml .= '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rIdMaster"/></p:sldMasterIdLst>';
        $xml .= '<p:sldIdLst>';

        for ($i = 1; $i <= $slideCount; $i++) {
            $sldId = 255 + $i;
            $xml .= "<p:sldId id=\"{$sldId}\" r:id=\"rId{$i}\"/>";
        }

        $xml .= '</p:sldIdLst>';
        $xml .= "<p:sldSz cx=\"" . self::SLIDE_WIDTH . "\" cy=\"" . self::SLIDE_HEIGHT . "\"/>";
        $xml .= '<p:notesSz cx="6858000" cy="9144000"/>'; // required by the schema (CT_Presentation)
        $xml .= '</p:presentation>';

        return $xml;
    }

    private function buildPresentationRels(int $slideCount): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        for ($i = 1; $i <= $slideCount; $i++) {
            $xml .= "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide\" Target=\"slides/slide{$i}.xml\"/>";
        }

        $xml .= '<Relationship Id="rIdMaster" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="slideMasters/slideMaster1.xml"/>';
        $xml .= '<Relationship Id="rIdTheme" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="theme/theme1.xml"/>';
        $xml .= '</Relationships>';

        return $xml;
    }

    /**
     * @param array<string, string> $pictures relationship id => file name in ppt/media
     */
    private function buildSlideRels(array $pictures): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>';

        foreach ($pictures as $id => $name) {
            $xml .= "<Relationship Id=\"{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/image\" Target=\"../media/{$name}\"/>";
        }

        return $xml . '</Relationships>';
    }

    private function buildSlideMaster(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<p:sldMaster xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld><p:bg><p:bgPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>'
            . '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/></p:spTree></p:cSld>'
            . '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            . '<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>'
            . '</p:sldMaster>';
    }

    private function buildSlideMasterRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="../theme/theme1.xml"/>'
            . '</Relationships>';
    }

    private function buildSlideLayout(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<p:sldLayout xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" type="blank">'
            . '<p:cSld><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/></p:spTree></p:cSld>'
            . '</p:sldLayout>';
    }

    private function buildSlideLayoutRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/>'
            . '</Relationships>';
    }

    private function buildTheme(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="Paperdoc">'
            . '<a:themeElements>'
            . '<a:clrScheme name="Default">'
            . '<a:dk1><a:srgbClr val="000000"/></a:dk1>'
            . '<a:lt1><a:srgbClr val="FFFFFF"/></a:lt1>'
            . '<a:dk2><a:srgbClr val="44546A"/></a:dk2>'
            . '<a:lt2><a:srgbClr val="E7E6E6"/></a:lt2>'
            . '<a:accent1><a:srgbClr val="4472C4"/></a:accent1>'
            . '<a:accent2><a:srgbClr val="ED7D31"/></a:accent2>'
            . '<a:accent3><a:srgbClr val="A5A5A5"/></a:accent3>'
            . '<a:accent4><a:srgbClr val="FFC000"/></a:accent4>'
            . '<a:accent5><a:srgbClr val="5B9BD5"/></a:accent5>'
            . '<a:accent6><a:srgbClr val="70AD47"/></a:accent6>'
            . '<a:hlink><a:srgbClr val="0563C1"/></a:hlink>'
            . '<a:folHlink><a:srgbClr val="954F72"/></a:folHlink>'
            . '</a:clrScheme>'
            . '<a:fontScheme name="Default"><a:majorFont><a:latin typeface="Calibri Light"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont><a:minorFont><a:latin typeface="Calibri"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>'
            . '<a:fmtScheme name="Default"><a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst><a:lnStyleLst><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst><a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst><a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst></a:fmtScheme>'
            . '</a:themeElements>'
            . '</a:theme>';
    }

    private function buildCoreMeta(DocumentInterface $document): string
    {
        $title = $this->escapeXml($document->getTitle());
        $author = $this->escapeXml(Cast::asString($document->getMetadata()['author'] ?? null, 'Paperdoc'));

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . "<dc:title>{$title}</dc:title>"
            . "<dc:creator>{$author}</dc:creator>"
            . '</cp:coreProperties>';
    }

    private function escapeXml(string $text): string
    {
        return Xml::escape($text);
    }
}
