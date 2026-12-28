<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Paragraph, Section, Table};
use Paperdoc\Support\Ole2\Ole2Writer;
use Paperdoc\Support\Xml;

/**
 * Renderer PPT natif (PowerPoint 97-2003 Binary File Format).
 *
 * Produit des fichiers .ppt conformes à [MS-PPT]
 * en utilisant des records binaires dans un flux OLE2
 * « PowerPoint Document ». Pas de dépendance tierce.
 *
 * Chaque section devient une slide, chaque paragraphe et chaque ligne de
 * tableau une zone de texte ; elles sont empilées du haut vers le bas et
 * réduites ensemble quand elles dépassent la hauteur de la slide.
 *
 * Un lecteur part du flux « Current User », qui donne la position du
 * UserEditAtom ; celui-ci mène au PersistDirectoryAtom, table des positions
 * du document, du masque et des slides, qui ne se référencent entre eux que
 * par leur numéro dans cette table.
 */
class PptRenderer extends AbstractRenderer
{
    // Container record types
    private const RT_DOCUMENT              = 0x03E8;
    private const RT_SLIDE                 = 0x03EE;
    private const RT_ENVIRONMENT           = 0x03F2;
    private const RT_MAIN_MASTER           = 0x03F8;
    private const RT_DRAWING_GROUP         = 0x040B;
    private const RT_DRAWING               = 0x040C;
    private const RT_FONT_COLLECTION       = 0x07D5;
    private const RT_KINSOKU               = 0x0FC8;
    private const RT_SLIDE_LIST_WITH_TEXT  = 0x0FF0;

    // Atom record types
    private const RT_DOCUMENT_ATOM         = 0x03E9;
    private const RT_END_DOCUMENT_ATOM     = 0x03EA;
    private const RT_SLIDE_ATOM            = 0x03EF;
    private const RT_SLIDE_PERSIST_ATOM    = 0x03F3;
    private const RT_COLOR_SCHEME_ATOM     = 0x07F0;
    private const RT_TEXT_HEADER_ATOM      = 0x0F9F;
    private const RT_TEXT_CHARS_ATOM       = 0x0FA0;
    private const RT_STYLE_TEXT_PROP_ATOM  = 0x0FA1;
    private const RT_TEXT_MASTER_STYLE_ATOM = 0x0FA3;
    private const RT_TEXT_BYTES_ATOM       = 0x0FA8;
    private const RT_TEXT_SI_DEFAULTS_ATOM = 0x0FA9;
    private const RT_FONT_ENTITY_ATOM      = 0x0FB7;
    private const RT_KINSOKU_ATOM          = 0x0FD2;
    private const RT_USER_EDIT_ATOM        = 0x0FF5;
    private const RT_CURRENT_USER_ATOM     = 0x0FF6;
    private const RT_PERSIST_DIR           = 0x1772;

    // Office Art ([MS-ODRAW]) record types
    private const RT_ART_DGG_CONTAINER     = 0xF000;
    private const RT_ART_DG_CONTAINER      = 0xF002;
    private const RT_ART_SPGR_CONTAINER    = 0xF003;
    private const RT_ART_SP_CONTAINER      = 0xF004;
    private const RT_ART_FDGG              = 0xF006;
    private const RT_ART_FDG               = 0xF008;
    private const RT_ART_FSPGR             = 0xF009;
    private const RT_ART_FSP               = 0xF00A;
    private const RT_ART_FOPT              = 0xF00B;
    private const RT_ART_CLIENT_TEXTBOX    = 0xF00D;
    private const RT_ART_CLIENT_ANCHOR     = 0xF010;

    private const TEXTTYPE_OTHER = 4;

    private const PERSIST_DOCUMENT    = 1;
    private const PERSIST_MASTER      = 2;
    private const PERSIST_FIRST_SLIDE = 3;

    private const MASTER_ID      = 0x80000000;
    private const FIRST_SLIDE_ID = 256;

    // Master units: 576 per inch, 8 per point. On-screen 4:3 slide.
    private const SLIDE_WIDTH     = 5760;
    private const SLIDE_HEIGHT    = 4320;
    private const MARGIN          = 288;
    private const UNITS_PER_POINT = 8;
    private const CONTENT_WIDTH   = self::SLIDE_WIDTH - 2 * self::MARGIN;
    private const CONTENT_HEIGHT  = self::SLIDE_HEIGHT - 2 * self::MARGIN;
    private const TEXT_INSET      = 115; // default left + right insets of a text box (2 × 0.1")
    private const BOX_GAP         = 24;

    /**
     * Largest coordinate of an anchor. There is a form with 32-bit ones,
     * which LibreOffice reads in another order (left, top, right, bottom)
     * than [MS-PPT] gives: the box would end up over the slide.
     */
    private const MAX_COORDINATE = 0x7FFF;

    private const BODY_FONT_SIZE = 18;

    /** Smallest percentage a slide is reduced to; what still does not fit runs off the bottom. */
    private const MIN_SCALE = 25;

    /** Average width of a character relative to the font size (a wide one counts for two). */
    private const CHAR_WIDTH = 0.55;

    /** Shape identifiers are handed out to the drawings by clusters of this many. */
    private const SHAPES_PER_CLUSTER = 1024;

    /** Largest number of offsets one persist directory entry can list (12 bits). */
    private const MAX_PERSIST_RUN = 0xFFF;

    public function getFormat(): string { return 'ppt'; }

    public function render(DocumentInterface $document): string
    {
        $sections = $document->getSections();

        if (empty($sections)) {
            $sections = [new Section('slide-1')];
        }

        [$stream, $userEditOffset] = $this->buildPowerPointDocument($sections);

        $writer = new Ole2Writer();
        $writer->addStream('PowerPoint Document', $stream);
        $writer->addStream('Current User', $this->buildCurrentUserStream($userEditOffset));

        return $writer->build();
    }

    /* =============================================================
     | PowerPoint Document Stream
     |============================================================= */

    /**
     * @param Section[] $sections
     *
     * @return array{string, int} the stream and the position of its UserEditAtom
     */
    private function buildPowerPointDocument(array $sections): array
    {
        // Drawing 1 belongs to the master; its two shapes fit in cluster 1.
        $clusters = [1 => [1, 2]];
        $shapeCount = 2;

        $objects = [self::PERSIST_MASTER => $this->buildMainMaster()];
        $persistId = self::PERSIST_FIRST_SLIDE;

        foreach ($sections as $section) {
            $drawingId = $persistId - self::PERSIST_FIRST_SLIDE + 2;
            $texts = $this->collectSlideTexts($section);
            $objects[$persistId++] = $this->buildSlide($texts, $drawingId, count($clusters) + 1);

            // Group and background shapes included.
            $slideShapes = count($texts) + 2;
            $shapeCount += $slideShapes;

            for ($left = $slideShapes; $left > 0; $left -= self::SHAPES_PER_CLUSTER) {
                $clusters[count($clusters) + 1] = [$drawingId, min($left, self::SHAPES_PER_CLUSTER)];
            }
        }

        $objects[self::PERSIST_DOCUMENT] = $this->buildDocument(count($sections), $clusters, $shapeCount);

        $stream = '';
        $offsets = [];

        foreach ($objects as $id => $record) {
            $offsets[$id] = strlen($stream);
            $stream .= $record;
        }

        ksort($offsets);

        $persistDirectoryOffset = strlen($stream);
        $stream .= $this->atom(self::RT_PERSIST_DIR, $this->persistDirectory($offsets));

        $userEditOffset = strlen($stream);
        $stream .= $this->atom(self::RT_USER_EDIT_ATOM,
            pack('V', self::FIRST_SLIDE_ID) // lastSlideIdRef
            . pack('v', 0)              // version
            . pack('C', 0x00)           // minorVersion
            . pack('C', 0x03)           // majorVersion
            . pack('V', 0)              // offsetLastEdit (no earlier edit)
            . pack('V', $persistDirectoryOffset)
            . pack('V', self::PERSIST_DOCUMENT) // docPersistIdRef
            . pack('V', count($offsets) + 1) // persistIdSeed
            . pack('v', 1)              // lastView (slide)
            . pack('v', 0)              // unused
        );

        return [$stream, $userEditOffset];
    }

    /**
     * @param array<int, int> $offsets persist id (consecutive, from 1) => position in the stream
     */
    private function persistDirectory(array $offsets): string
    {
        $data = '';

        foreach (array_chunk($offsets, self::MAX_PERSIST_RUN, true) as $run) {
            // persistId in the 20 low bits, cPersist in the 12 high ones
            $data .= pack('V', (int) array_key_first($run) | (count($run) << 20));

            foreach ($run as $offset) {
                $data .= pack('V', $offset);
            }
        }

        return $data;
    }

    /**
     * @param array<int, array{int, int}> $clusters   cluster number => drawing it belongs to, identifiers used
     * @param int                         $shapeCount shapes of the whole file
     */
    private function buildDocument(int $slideCount, array $clusters, int $shapeCount): string
    {
        $documentAtom = $this->atom(self::RT_DOCUMENT_ATOM,
            pack('V2', self::SLIDE_WIDTH, self::SLIDE_HEIGHT)
            . pack('V2', self::SLIDE_HEIGHT, self::SLIDE_WIDTH) // notes page
            . pack('V2', 1, 2)          // serverZoom
            . pack('V', 0)              // notesMasterPersistIdRef
            . pack('V', 0)              // handoutMasterPersistIdRef
            . pack('v', 1)              // firstSlideNumber
            . pack('v', 0x0000)         // slideSizeType (on-screen 4:3)
            . pack('C', 0)              // fSaveWithFonts
            . pack('C', 0)              // fOmitTitlePlace
            . pack('C', 0)              // fRightToLeft
            . pack('C', 1),             // fShowComments
            0, 1);

        $masterList = $this->slidePersist(self::PERSIST_MASTER, 0, self::MASTER_ID);
        $slideList = '';

        for ($i = 0; $i < $slideCount; $i++) {
            // 0x04: the slide has text outside of its placeholders
            $slideList .= $this->slidePersist(self::PERSIST_FIRST_SLIDE + $i, 0x04, self::FIRST_SLIDE_ID + $i);
        }

        return $this->container(self::RT_DOCUMENT,
            $documentAtom
            . $this->buildEnvironment()
            . $this->container(self::RT_DRAWING_GROUP, $this->container(
                self::RT_ART_DGG_CONTAINER,
                $this->drawingGroupAtom($slideCount + 1, $clusters, $shapeCount),
            ))
            . $this->container(self::RT_SLIDE_LIST_WITH_TEXT, $masterList, 1)
            . $this->container(self::RT_SLIDE_LIST_WITH_TEXT, $slideList, 0)
            . $this->atom(self::RT_END_DOCUMENT_ATOM, ''),
        );
    }

    private function slidePersist(int $persistId, int $flags, int $slideId): string
    {
        return $this->atom(self::RT_SLIDE_PERSIST_ATOM,
            pack('V', $persistId)       // persistIdRef
            . pack('V', $flags)
            . pack('V', 0)              // cTexts (the text is in the slide itself)
            . pack('V', $slideId)
            . pack('V', 0)              // reserved
        );
    }

    /**
     * Text defaults of the document: line-breaking rules, font, language
     * and style.
     */
    private function buildEnvironment(): string
    {
        $font = str_pad(mb_convert_encoding('Arial', 'UTF-16LE', 'UTF-8'), 64, "\x00")
            . pack('C4', 0, 0, 0x04, 0x22); // charset, flags, TrueType, swiss variable pitch

        return $this->container(self::RT_ENVIRONMENT,
            $this->container(self::RT_KINSOKU, $this->atom(self::RT_KINSOKU_ATOM, pack('V', 0), 3), 2)
            . $this->container(self::RT_FONT_COLLECTION, $this->atom(self::RT_FONT_ENTITY_ATOM, $font))
            . $this->atom(self::RT_TEXT_SI_DEFAULTS_ATOM, pack('V', 0x07) . pack('v3', 2, 0x0409, 0)) // spelling, language
            . $this->textMasterStyle(self::TEXTTYPE_OTHER, self::BODY_FONT_SIZE),
        );
    }

    /**
     * Default style of the texts of a type: one level, in the first font
     * and the text colour of the scheme.
     */
    private function textMasterStyle(int $textType, int $fontSize): string
    {
        $level = $textType >= 5 ? pack('v', 0) : '';

        return $this->atom(self::RT_TEXT_MASTER_STYLE_ATOM,
            pack('v', 1)                // cLevels
            . $level
            . pack('V', 0)              // paragraph: nothing set
            . pack('V', 0x00070000)     // characters: font, size, colour
            . pack('v', 0)
            . pack('v', $fontSize)
            . pack('C4', 0, 0, 0, 0x01), // scheme colour 1 (text)
            $textType);
    }

    private function buildMainMaster(): string
    {
        $textStyles = '';

        foreach ([0 => 44, 1 => 32, 2 => 12, 4 => 18, 5 => 32, 6 => 44, 7 => 32, 8 => 32] as $textType => $fontSize) {
            $textStyles .= $this->textMasterStyle($textType, $fontSize);
        }

        return $this->container(self::RT_MAIN_MASTER,
            $this->slideAtom(0, 0)
            . $this->colorScheme()
            . $textStyles
            . $this->drawing('', 0, 1, 1)
            . $this->colorScheme(),
        );
    }

    /**
     * @param list<array{text: string, size: int, bold: bool}> $texts
     */
    private function buildSlide(array $texts, int $drawingId, int $firstCluster): string
    {
        $scale = $this->fittingScale($texts);
        $gap = intdiv(self::BOX_GAP * $scale, 100);
        $firstShapeId = $firstCluster * self::SHAPES_PER_CLUSTER;
        $top = self::MARGIN;
        $shapes = '';

        foreach ($texts as $i => $text) {
            $height = $this->boxHeight($text, $scale);
            $shapes .= $this->textBox($text, $firstShapeId + 2 + $i, $scale, $top, $height);
            $top += $height + $gap;
        }

        return $this->container(self::RT_SLIDE,
            $this->slideAtom(self::MASTER_ID, 0x0007) // follow the objects, scheme and background of the master
            . $this->drawing($shapes, count($texts), $drawingId, $firstCluster)
            . $this->colorScheme(),
        );
    }

    private function slideAtom(int $masterIdRef, int $flags): string
    {
        return $this->atom(self::RT_SLIDE_ATOM,
            pack('V', 0x10)             // geom (blank layout)
            . str_repeat("\x00", 8)     // rgPlaceholderTypes
            . pack('V', $masterIdRef)
            . pack('V', 0)              // notesIdRef
            . pack('v', $flags)
            . pack('v', 0),             // unused
            0, 2);
    }

    private function colorScheme(): string
    {
        // Background, text, shadow, title text, fill, accents (0x00BBGGRR)
        return $this->atom(self::RT_COLOR_SCHEME_ATOM, pack('V8',
            0x00FFFFFF, 0x00000000, 0x00808080, 0x00000000, 0x00996633, 0x00CC9933, 0x00FF9933, 0x00FFCC99,
        ), 1);
    }

    /* =============================================================
     | Shapes ([MS-ODRAW])
     |============================================================= */

    /**
     * Drawings of the file and the clusters of shape identifiers they own.
     *
     * @param array<int, array{int, int}> $clusters
     */
    private function drawingGroupAtom(int $drawingCount, array $clusters, int $shapeCount): string
    {
        $data = pack('V4',
            (count($clusters) + 1) * self::SHAPES_PER_CLUSTER, // spidMax
            count($clusters) + 1,       // cidcl
            $shapeCount,                // cspSaved
            $drawingCount,              // cdgSaved
        );

        foreach ($clusters as [$drawingId, $used]) {
            $data .= pack('V2', $drawingId, $used);
        }

        return $this->atom(self::RT_ART_FDGG, $data);
    }

    /**
     * @param string $shapes     the shape containers
     * @param int    $shapeCount how many there are
     */
    private function drawing(string $shapes, int $shapeCount, int $drawingId, int $firstCluster): string
    {
        $firstShapeId = $firstCluster * self::SHAPES_PER_CLUSTER;

        $group = $this->container(self::RT_ART_SP_CONTAINER,
            $this->atom(self::RT_ART_FSPGR, str_repeat("\x00", 16), 0, 1)
            . $this->atom(self::RT_ART_FSP, pack('V2', $firstShapeId, 0x0005), 0, 2)); // group, patriarch
        $background = $this->container(self::RT_ART_SP_CONTAINER,
            $this->atom(self::RT_ART_FSP, pack('V2', $firstShapeId + 1, 0x0C00), 1, 2)); // background rectangle

        return $this->container(self::RT_DRAWING, $this->container(self::RT_ART_DG_CONTAINER,
            $this->atom(self::RT_ART_FDG, pack('V2', $shapeCount + 2, $firstShapeId + 1 + $shapeCount), $drawingId)
            . $this->container(self::RT_ART_SPGR_CONTAINER, $group . $shapes)
            . $background,
        ));
    }

    /**
     * @param array{text: string, size: int, bold: bool} $text
     */
    private function textBox(array $text, int $shapeId, int $scale, int $top, int $height): string
    {
        // Shape properties: no inset above and below, no fill, no line
        // (a shape has both unless told otherwise).
        $properties = [0x0082 => 0, 0x0084 => 0, 0x01BF => 0x00100000, 0x01FF => 0x00080000];
        $fopt = '';

        foreach ($properties as $id => $value) {
            $fopt .= pack('v', $id) . pack('V', $value);
        }

        // A box too far down for an anchor is moved up, but not onto the
        // slide: wherever it is below it, it does not show.
        $bottom = min($top + $height, self::MAX_COORDINATE);
        $top = min($top, max(self::SLIDE_HEIGHT, $bottom - $height));
        $anchor = pack('v4', $top, self::MARGIN, self::SLIDE_WIDTH - self::MARGIN, $bottom);

        return $this->container(self::RT_ART_SP_CONTAINER,
            $this->atom(self::RT_ART_FSP, pack('V2', $shapeId, 0x0A00), 202, 2) // text box with an anchor
            . $this->atom(self::RT_ART_FOPT, $fopt, count($properties), 3)
            . $this->atom(self::RT_ART_CLIENT_ANCHOR, $anchor)
            . $this->container(self::RT_ART_CLIENT_TEXTBOX, $this->textRecords($text, $scale)),
        );
    }

    /**
     * @param array{text: string, size: int, bold: bool} $text
     */
    private function textRecords(array $text, int $scale): string
    {
        $utf16 = mb_convert_encoding($text['text'], 'UTF-16LE', 'UTF-8');
        $length = intdiv(strlen($utf16), 2) + 1; // the paragraph mark is implied

        $characters = pack('V', $length)
            . pack('V', 0x00020000 | ($text['bold'] ? 1 : 0)) // size, and bold
            . ($text['bold'] ? pack('v', 1) : '')
            . pack('v', $this->scaledSize($text['size'], $scale));

        return $this->atom(self::RT_TEXT_HEADER_ATOM, pack('V', self::TEXTTYPE_OTHER))
            . (mb_check_encoding($text['text'], 'ASCII')
                ? $this->atom(self::RT_TEXT_BYTES_ATOM, $text['text'])
                : $this->atom(self::RT_TEXT_CHARS_ATOM, $utf16))
            . $this->atom(self::RT_STYLE_TEXT_PROP_ATOM,
                pack('V', $length) . pack('v', 0) . pack('V', 0) // paragraph: first level, nothing set
                . $characters);
    }

    /* =============================================================
     | Current User Stream
     |============================================================= */

    private function buildCurrentUserStream(int $userEditOffset): string
    {
        $userName = 'Paperdoc';

        return $this->atom(self::RT_CURRENT_USER_ATOM,
            pack('V', 0x14)             // size of the fixed part
            . pack('V', 0xE391C05F)     // headerToken (not encrypted)
            . pack('V', $userEditOffset) // offsetToCurrentEdit
            . pack('v', strlen($userName))
            . pack('v', 0x03F4)         // docFileVersion
            . pack('C', 0x03)           // majorVersion
            . pack('C', 0x00)           // minorVersion
            . pack('v', 0)              // unused
            . $userName
            . pack('V', 8)              // relVersion (one main master)
            . mb_convert_encoding($userName, 'UTF-16LE', 'UTF-8'),
        );
    }

    /* =============================================================
     | Text Collection
     |============================================================= */

    /**
     * @return list<array{text: string, size: int, bold: bool}> size in points
     */
    private function collectSlideTexts(Section $section): array
    {
        $texts = [];

        foreach ($this->flattenBlocks($section->getElements()) as $element) {
            if ($element instanceof Paragraph) {
                $level = $element->getStyle()?->getHeadingLevel();
                $size = match ($level) {
                    null => self::BODY_FONT_SIZE,
                    1 => 32,
                    2 => 26,
                    3 => 22,
                    default => 20,
                };

                $texts[] = $this->slideText($element->getPlainText(), $size, $level !== null);
            } elseif ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    $cells = [];
                    foreach ($row->getCells() as $cell) {
                        $lines = [];
                        foreach ($this->flattenBlocks($cell->getElements()) as $block) {
                            if ($block instanceof Paragraph) {
                                $lines[] = $block->getPlainText();
                            }
                        }
                        $cells[] = implode(' ', $lines);
                    }

                    if (trim(implode('', $cells)) !== '') {
                        $texts[] = $this->slideText(trim(implode(' | ', $cells)), self::BODY_FONT_SIZE, false);
                    }
                }
            }
        }

        $texts = array_values(array_filter($texts, static fn (array $text): bool => trim($text['text']) !== ''));

        if ($texts === [] && $section->getName() !== '') {
            $texts[] = $this->slideText($section->getName(), self::BODY_FONT_SIZE, false);
        }

        return $texts;
    }

    /**
     * @return array{text: string, size: int, bold: bool}
     */
    private function slideText(string $text, int $size, bool $bold): array
    {
        // Leading spaces are the indentation of code and of nested lists.
        $text = rtrim(ltrim($text, "\r\n\x0B\x0C"));

        // 0x0B is the line break of a PowerPoint text (0x0D ends the
        // paragraph); it is not a character Xml::clean() lets through.
        $lines = preg_split('/\r\n|[\r\n\x0B\x0C]/', $text) ?: [];

        return ['text' => implode("\x0B", array_map(Xml::clean(...), $lines)), 'size' => $size, 'bold' => $bold];
    }

    /* =============================================================
     | Slide Layout
     |============================================================= */

    /**
     * Largest percentage at which the texts are estimated to fit in the
     * height of the slide.
     *
     * @param list<array{text: string, size: int, bold: bool}> $texts
     */
    private function fittingScale(array $texts): int
    {
        if ($this->slideHeight($texts, self::MIN_SCALE) > self::CONTENT_HEIGHT) {
            return self::MIN_SCALE;
        }

        $scale = 100;

        while ($scale > self::MIN_SCALE && $this->slideHeight($texts, $scale) > self::CONTENT_HEIGHT) {
            $scale -= 5;
        }

        return $scale;
    }

    /**
     * @param list<array{text: string, size: int, bold: bool}> $texts
     */
    private function slideHeight(array $texts, int $scale): int
    {
        $height = intdiv(self::BOX_GAP * $scale, 100) * (count($texts) - 1);

        foreach ($texts as $text) {
            $height += $this->boxHeight($text, $scale);
        }

        return $height;
    }

    /**
     * Estimated height of a text once wrapped. There are no font metrics
     * to rely on (the font is the reader's), so characters are given an
     * average width, on the generous side.
     *
     * @param array{text: string, size: int, bold: bool} $text
     */
    private function boxHeight(array $text, int $scale): int
    {
        $em = $this->scaledSize($text['size'], $scale) * self::UNITS_PER_POINT;
        $width = self::CONTENT_WIDTH - self::TEXT_INSET;
        $lines = 0;

        foreach (explode("\x0B", $text['text']) as $line) {
            $lines += max(1, (int) ceil(mb_strwidth($line, 'UTF-8') * self::CHAR_WIDTH * $em / $width));
        }

        return (int) ceil($lines * 1.2 * $em);
    }

    /**
     * Font sizes are whole points in this format.
     */
    private function scaledSize(int $size, int $scale): int
    {
        return max(1, intdiv($size * $scale, 100));
    }

    /* =============================================================
     | Record Helpers
     |============================================================= */

    /**
     * Build an atom record (non-container).
     * recVer = 0x0, recInstance = 0x000 unless the record type asks for others
     */
    private function atom(int $type, string $data, int $instance = 0, int $version = 0): string
    {
        $verInstance = (($instance << 4) | $version) & 0xFFFF;
        return pack('v', $verInstance) . pack('v', $type) . pack('V', strlen($data)) . $data;
    }

    /**
     * Build a container record.
     * recVer = 0xF
     */
    private function container(int $type, string $data, int $instance = 0): string
    {
        $verInstance = (($instance << 4) | 0x0F) & 0xFFFF; // version = 0xF (container)
        return pack('v', $verInstance) . pack('v', $type) . pack('V', strlen($data)) . $data;
    }
}
