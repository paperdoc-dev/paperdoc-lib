<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Image, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\TextStyle;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Pdf\{
    ContentStreamLexer,
    Core14Widths,
    HighlightMap,
    ImageXObject,
    PdfDocEncoding,
    PdfObjects,
    SimpleFontEncoding,
    ToUnicodeCMap,
};

/**
 * Parser PDF natif — extraction de texte sans dépendance tierce.
 *
 * Stratégie :
 * 1. Localiser les objets PDF via scan séquentiel ({@see PdfObjects})
 * 2. Suivre l'arbre des pages et lire leurs content streams
 * 3. Suivre les Form XObjects et les images (opérateur Do)
 * 4. Décoder les filtres ({@see \Paperdoc\Support\Pdf\StreamFilters})
 * 5. Extraire le texte via les opérateurs Tj, TJ, ', "
 * 6. Nettoyer les textes CID (espacement inter-caractères)
 * 7. Regrouper en paragraphes par position Y
 *
 * Limitations connues :
 * - Les PDF chiffrés ne sont pas supportés
 * - Les encodages ToUnicode/CMap complexes sont partiellement gérés
 * - Les images CMJN non JPEG, CCITT et JBIG2, ainsi que les images écrites
 *   dans le contenu de la page (BI … EI), ne sont pas extraites
 *
 * @phpstan-import-type Operand from ContentStreamLexer
 * @phpstan-import-type HighlightRect from HighlightMap
 *
 * @phpstan-type Matrix array{a: float, b: float, c: float, d: float, e: float, f: float}
 * @phpstan-type Font array{codeLength?: int, toUnicode?: ToUnicodeCMap, characters?: array<int|string, string>, guesses?: array<int, true>, readable?: bool}
 * @phpstan-type FontMetrics array{widths: array<int, int|float>, default: int|float}
 * @phpstan-type Segment array{text: string, x: float, y: float, font?: int, fontSize?: float, scaleX?: float, highlight?: string, xEnd?: float, glued?: bool, undecoded?: bool, tracking?: float, angle?: int, skew?: float}
 * @phpstan-type Resources array{fonts: array<string, int>, xobjects: array<string, int>}
 * @phpstan-type GraphicsState array{ctm: Matrix, fill: ?string, charSpacing: float, wordSpacing: float, horizontalScale: float, leading: float, font: ?int, fontSize: float, fontSelected: bool}
 */
class PdfParser extends AbstractParser implements ParserInterface
{
    private PdfObjects $objects;

    /** @var array<int, Font> font obj num → how its character codes are read */
    private array $fonts = [];

    /** ToUnicode entries that may still be read for the current page. */
    private int $cmapEntriesLeft = self::MAX_CMAP_ENTRIES;

    /** @var array<int, array{family: string, bold: bool, italic: bool}|null> font obj num → metadata */
    private array $fontMetaByObjNum = [];

    /** @var array<string, int> hash of a font dictionary written in place → number it is known by */
    private array $directFonts = [];

    /** Glyph widths of composite fonts that may still be read for the current page. */
    private int $cidWidthsLeft = self::MAX_CID_WIDTHS;

    /** @var array<int, FontMetrics|null> font obj num → glyph advance widths (1/1000 em), null when unknown */
    private array $fontWidths = [];

    /**
     * Form XObjects already decoded, as long as they do not take much room.
     *
     * @var array<int, array{stream: string, resources: Resources, matrix: Matrix}>
     */
    private array $forms = [];

    /** Decoded bytes held by $forms. */
    private int $formsSize = 0;

    /** @var array<int, bool> XObjects without text nor highlight: true for an image, false for a drawing */
    private array $undrawable = [];

    /** @var array<int, true> forms drawn at least once */
    private array $formsDrawn = [];

    /** @var array<int, int> content streams already read → their size */
    private array $contentsRead = [];

    /** Content that may still be read again: in the document, then on the page. */
    private int $repeatedBytesLeft = self::MAX_REPEATED_BYTES;

    private int $pageRepeatedBytesLeft = 0;

    /** Pieces of text that may still be shown again: in the document, then on the page. */
    private int $repeatedTextsLeft = self::MAX_REPEATED_TEXTS;

    private int $pageRepeatedTextsLeft = 0;

    /** @var array<int, int> images drawn on the page being read, in order */
    private array $pageImages = [];

    /** @var array<int, ImageXObject|null> images already converted: a logo is on every page */
    private array $imageFiles = [];

    public function supports(string $extension): bool
    {
        return strtolower($extension) === 'pdf';
    }

    public function parse(string $filename): DocumentInterface
    {
        try {
            return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
        } finally {
            // The file and its object table are released whether or not it
            // could be read: a parser instance is commonly kept and reused.
            $this->objects = new PdfObjects('');
            $this->forgetFonts();
            $this->fontMetaByObjNum = [];
            $this->directFonts = [];
            $this->forgetForms();
            $this->undrawable = [];
            $this->formsDrawn = [];
            $this->contentsRead = [];
            $this->repeatedBytesLeft = self::MAX_REPEATED_BYTES;
            $this->repeatedTextsLeft = self::MAX_REPEATED_TEXTS;
            $this->imageFiles = [];
        }
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $raw = file_get_contents($filename);

        if ($raw === false) {
            throw new ParserException("Impossible de lire le fichier PDF : {$filename}");
        }

        $document = new Document('pdf');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        if (! str_starts_with($raw, '%PDF-')) {
            throw new ParserException("Le fichier n'est pas un PDF valide : {$filename}");
        }

        $this->objects = new PdfObjects($raw);
        unset($raw);

        if ($this->objects->isEncrypted()) {
            throw new ParserException("Les PDF chiffrés ne sont pas supportés : {$filename}");
        }

        $this->extractMetadata($document);

        $pages = $this->objects->pages();
        $sectionIndex = 0;

        foreach ($pages as $pageObjNum) {
            $sectionIndex++;
            $section = new Section("page-{$sectionIndex}");

            $this->pageImages = [];
            $this->startRepeating();
            $content = $this->pageContent($pageObjNum);

            // Fonts are kept from one page to the next as long as they leave
            // room for those of a new page: merged files hold thousands.
            if (count($this->fonts) > self::MAX_FONTS_KEPT
                || $this->cmapEntriesLeft < self::MAX_CMAP_ENTRIES / 2
                || $this->cidWidthsLeft < self::MAX_CID_WIDTHS / 2) {
                $this->forgetFonts();
            }

            $allLines = $content === '' ? [] : $this->readPageText($pageObjNum, $content);

            if (! empty($allLines)) {
                $this->buildPageElements($allLines, $section);
            }

            foreach ($this->pageImages as $imageObjNum) {
                $image = $this->imageFile($imageObjNum);

                if ($image !== null) {
                    $section->addElement(Image::fromData($image->data, $image->mimeType, $image->width, $image->height));
                }
            }

            $document->addSection($section);
        }

        return $document;
    }

    /**
     * Text of a page with its positions. The text layer of a scan put
     * askew on the glass is as crooked as the image: such a page is read a
     * second time, turned the other way, so that its lines are level.
     *
     * @return list<Segment>
     */
    private function readPageText(int $pageObjNum, string $content): array
    {
        $resources = $this->resourcesOf($pageObjNum, true);
        $annotations = $this->extractHighlightAnnotations($pageObjNum);

        $formsDrawn = $this->formsDrawn;
        $lines = $this->extractTextLines($content, $resources, new HighlightMap($annotations));
        $skew = $this->pageSkew($lines);

        if ($skew === 0.0) {
            return $lines;
        }

        $cos = cos(deg2rad($skew));
        $sin = sin(deg2rad($skew));
        $state = self::INITIAL_GRAPHICS_STATE;
        $state['ctm'] = ['a' => $cos, 'b' => -$sin, 'c' => $sin, 'd' => $cos, 'e' => 0.0, 'f' => 0.0];

        $this->formsDrawn = $formsDrawn;
        $this->startRepeating();

        return $this->extractTextLines(
            $content,
            $resources,
            new HighlightMap($this->turnedHighlights($annotations, $state['ctm'])),
            $state,
        );
    }

    /* =============================================================
     | Metadata
     |============================================================= */

    private function extractMetadata(Document $document): void
    {
        $information = $this->objects->information();

        foreach (['Title' => 'title', 'Author' => 'author', 'Creator' => 'creator'] as $entry => $name) {
            $bytes = $this->objects->string($information[$entry] ?? '');

            if ($bytes === null) {
                continue;
            }

            // Some producers write UTF-8, which the format does not provide
            // for before PDF 2.0. It is hardly ever anything else by chance.
            $isUtf8 = preg_match('/[\x80-\xFF]/', $bytes) === 1 && mb_check_encoding($bytes, 'UTF-8');
            $text = trim($isUtf8 ? $bytes : PdfDocEncoding::toUtf8($bytes), " \t\r\n\0");

            if ($name !== 'title') {
                $document->setMetadata($name, $text);
            } elseif ($text !== '') {
                $document->setTitle($text);
            }
        }
    }

    /* =============================================================
     | Fonts: from character codes to text
     |============================================================= */

    /**
     * ToUnicode entries read per page. A CJK font uses a few thousand; the
     * bound is there for files that repeat full tables font after font.
     */
    private const MAX_CMAP_ENTRIES = 0x40000;

    /** Bytes of a CMap that are read: room for every code, in the longest notation. */
    private const MAX_CMAP_BYTES = 16 * 1024 * 1024;

    /** Fonts kept when going on to the next page. */
    private const MAX_FONTS_KEPT = 500;

    /** Longest /Differences or /Widths array read: 256 codes at most matter. */
    private const MAX_CODE_ARRAY_BYTES = 0x10000;

    /**
     * How the character codes of a font are read. Built when a string is
     * first shown with the font, not for every font of the file.
     *
     * - codeLength: bytes per code. A property of the font, whatever the
     *   notation of its ToUnicode CMap: one byte for a simple font
     *   (ISO 32000-1 §9.4.3), 0 when the CMap mixes lengths.
     * - toUnicode: composite fonts, code → text.
     * - characters: simple fonts, byte → text, whichever of the ToUnicode
     *   CMap, the /Encoding and the built-in encoding tells it.
     * - guesses: bytes of a simple font none of them explains.
     * - readable: nothing describes the codes, but the font is one that
     *   uses the standard Latin character set.
     *
     * @return Font
     */
    private function font(int $objNum): array
    {
        if (isset($this->fonts[$objNum])) {
            return $this->fonts[$objNum];
        }

        $dict = $this->objects->text($objNum);
        $toUnicode = $this->toUnicodeCMap($dict);

        if (! $this->isCompositeFont($dict)) {
            return $this->fonts[$objNum] = $this->simpleFont($dict, $toUnicode);
        }

        $font = ['codeLength' => $this->compositeCodeLength($dict, $toUnicode)];

        if ($toUnicode !== null) {
            $font['toUnicode'] = $toUnicode;
        }

        return $this->fonts[$objNum] = $font;
    }

    private function forgetFonts(): void
    {
        $this->fonts = [];
        $this->fontWidths = [];
        $this->cmapEntriesLeft = self::MAX_CMAP_ENTRIES;
        $this->cidWidthsLeft = self::MAX_CID_WIDTHS;
    }

    private function isCompositeFont(string $dict): bool
    {
        return preg_match('/\/Subtype\s*\/Type0\b|\/DescendantFonts\b/', $dict) === 1;
    }

    private function toUnicodeCMap(string $dict): ?ToUnicodeCMap
    {
        if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $dict, $m) !== 1) {
            return null;
        }

        $stream = $this->objects->stream((int) $m[1], self::MAX_CMAP_BYTES);
        $cmap = $stream === ''
            ? null
            : ToUnicodeCMap::parse($stream, min(ToUnicodeCMap::MAX_ENTRIES, $this->cmapEntriesLeft));

        $this->cmapEntriesLeft -= $cmap === null ? 0 : $cmap->entryCount();

        return $cmap;
    }

    /**
     * Bytes per code of a composite font, 0 when codes of several lengths
     * have to be told apart by the codespace ranges.
     */
    private function compositeCodeLength(string $dict, ?ToUnicodeCMap $toUnicode): int
    {
        // An /Encoding of its own, embedded in the file, says it best.
        if (preg_match('/\/Encoding\s+(\d+)\s+\d+\s+R/', $dict, $m) === 1) {
            $lengths = ToUnicodeCMap::codespaceLengths($this->objects->stream((int) $m[1], self::MAX_CMAP_BYTES));

            if (count($lengths) === 1) {
                return $lengths[0];
            }
        }

        if ($toUnicode === null) {
            return 2;
        }

        if ($toUnicode->hasMixedCodespaces()) {
            return 0;
        }

        $lengths = $toUnicode->codeLengths();

        // Identity-H and Identity-V read two bytes at a time, however many
        // digits the ToUnicode CMap spells the codes with (§9.7.5.2).
        return preg_match('/\/Encoding\s*\/Identity-[HV]\b/', $dict) === 1 || in_array(2, $lengths, true)
            ? 2
            : ($lengths[0] ?? 2);
    }

    /**
     * @return Font
     */
    private function simpleFont(string $dict, ?ToUnicodeCMap $toUnicode): array
    {
        $encoding = $this->simpleFontEncoding($dict);
        $readable = $encoding === null && $this->usesLatinCharacterSet($dict);

        if ($toUnicode === null && $encoding === null) {
            return ['codeLength' => 1, 'readable' => $readable];
        }

        $characters = [];
        $guesses = [];
        $latin = SimpleFontEncoding::table('WinAnsiEncoding') ?? [];

        for ($code = 0; $code <= 0xFF; $code++) {
            $text = $toUnicode?->text($code) ?? $encoding[$code] ?? null;

            if ($text === null) {
                // A tab or a line end has no glyph, only an advance.
                $text = $latin[$code] ?? (in_array($code, [0x09, 0x0A, 0x0D], true) ? ' ' : '');

                if (! $readable) {
                    $guesses[$code] = true;
                }
            }

            $characters[chr($code)] = $text;
        }

        return ['codeLength' => 1, 'characters' => $characters, 'guesses' => $guesses];
    }

    /**
     * Characters of a simple font according to its dictionary (§9.6.6):
     * named encoding, /Differences over a base encoding, or the encoding
     * built into the font.
     *
     * @return array<int, string>|null code → text; null when the font uses
     *                                 WinAnsiEncoding or does not say
     */
    private function simpleFontEncoding(string $dict): ?array
    {
        [$name, $differences] = $this->declaredEncoding($dict);

        if ($name === 'WinAnsiEncoding' && $differences === null) {
            return null;
        }

        $encoding = ($name === null ? null : SimpleFontEncoding::table($name)) ?? $this->builtInEncoding($dict);

        if ($differences === null) {
            return $encoding;
        }

        $default = preg_match('/\/Subtype\s*\/TrueType\b/', $dict) === 1 ? 'WinAnsiEncoding' : 'StandardEncoding';

        return $this->applyDifferences($encoding ?? SimpleFontEncoding::table($default) ?? [], $differences);
    }

    /**
     * /Encoding of a simple font: the name of an encoding, or a dictionary
     * whose two entries are both optional (table 114). Either may be an
     * object of its own.
     *
     * @return array{0: string|null, 1: string|null} [named or base encoding, content of /Differences]
     */
    private function declaredEncoding(string $dict): array
    {
        // The `/Type /Encoding` of an inline encoding dictionary is not
        // followed by the name of an encoding.
        $source = preg_replace('/\/Type\s*\/Encoding\b/', '', $dict) ?? $dict;

        if (preg_match('/\/Encoding\s*\/(\w+)/', $source, $m) === 1) {
            return [$m[1], null];
        }

        if (preg_match('/\/Encoding\s+(\d+)\s+\d+\s+R/', $source, $m) === 1) {
            $source = $this->objects->text((int) $m[1]);

            if (preg_match('/^\/(\w+)/', $source, $m) === 1) {
                return [$m[1], null];
            }
        }

        return [
            preg_match('/\/BaseEncoding\s*\/(\w+)/', $source, $m) === 1 ? $m[1] : null,
            $this->arrayEntry($source, 'Differences'),
        ];
    }

    /**
     * @param  array<int, string> $encoding
     * @param  string             $differences `39 /quotesingle 96 /grave /a …`: each
     *                                         number is the code of the name after it
     * @return array<int, string>
     */
    private function applyDifferences(array $encoding, string $differences): array
    {
        preg_match_all(
            '/\/[^\s\/<>\[\]()%{}]*|\d+/',
            substr($differences, 0, self::MAX_CODE_ARRAY_BYTES),
            $entries,
            PREG_SET_ORDER,
        );
        $code = 0;

        foreach ($entries as $entry) {
            if ($entry[0][0] !== '/') {
                $code = min((int) $entry[0], 0x100);

                continue;
            }

            if ($code > 0xFF) {
                continue;
            }

            $name = $this->decodeName(substr($entry[0], 1));
            // The bitmap fonts of TeX name a glyph after its code: /a48.
            $text = SimpleFontEncoding::glyphText($name)
                ?? ($name === "a{$code}" && $code > 0x20 && $code < 0x7F ? chr($code) : null);

            if ($text === null) {
                unset($encoding[$code]);
            } else {
                $encoding[$code] = $text;
            }

            $code++;
        }

        return $encoding;
    }

    /** Resolves the #xx escapes of a name (§7.3.5). */
    private function decodeName(string $name): string
    {
        return ! str_contains($name, '#') ? $name : preg_replace_callback(
            '/#([0-9A-Fa-f]{2})/',
            static fn (array $m): string => chr(((int) hexdec($m[1])) & 0xFF),
            $name,
        ) ?? $name;
    }

    /**
     * Encoding built into the font itself, in the two cases where it can be
     * told: the standard symbol fonts, and embedded Type 1 programs, which
     * spell it in clear text. pdfTeX relies on it for every Computer Modern
     * font: neither /Encoding nor /ToUnicode, and ligatures below 0x20.
     *
     * @return array<int, string>|null
     */
    private function builtInEncoding(string $dict): ?array
    {
        $baseFont = $this->baseFontName($dict);

        if (preg_match('/^(Symbol|ZapfDingbats)\b/', $baseFont, $m) === 1) {
            return SimpleFontEncoding::table($m[1]);
        }

        if (preg_match('/\/FontFile\s+(\d+)\s+\d+\s+R/', $this->fontDescriptor($dict), $m) !== 1) {
            return null;
        }

        $program = explode('eexec', $this->objects->stream((int) $m[1], self::MAX_CODE_ARRAY_BYTES), 2)[0];

        if (preg_match('/\/Encoding\s+StandardEncoding\b/', $program) === 1) {
            return SimpleFontEncoding::table('StandardEncoding');
        }

        preg_match_all('/\bdup\s+(\d{1,3})\s*\/([^\s\/<>\[\]()%{}]+)\s+put\b/', $program, $entries);
        $encoding = [];

        foreach ($entries[1] as $i => $code) {
            $text = SimpleFontEncoding::glyphText($entries[2][$i]);

            if ($text !== null) {
                $encoding[(int) $code] = $text;
            }
        }

        return $encoding === [] ? null : $encoding;
    }

    private function baseFontName(string $dict): string
    {
        $name = preg_match('/\/BaseFont\s*\/([^\/\s<>\[\]()]+)/', $dict, $m) === 1 ? $m[1] : '';

        // Six capitals and a plus sign mark a subset of the font.
        return preg_replace('/^[A-Z]{6}\+/', '', $name) ?? $name;
    }

    private function fontDescriptor(string $dict): string
    {
        return preg_match('/\/FontDescriptor\s+(\d+)\s+\d+\s+R/', $dict, $m) === 1
            ? $this->objects->text((int) $m[1])
            : '';
    }

    /**
     * Whether the codes of a font without a usable /Encoding are those of
     * the standard Latin character set: the font is declared nonsymbolic
     * (bit 6 of /Flags), or names WinAnsiEncoding, or is not embedded, in
     * which case the viewer picks a font of its own. The codes of an
     * embedded symbolic font mean whatever the producer decided.
     */
    private function usesLatinCharacterSet(string $dict): bool
    {
        if ($this->declaredEncoding($dict)[0] === 'WinAnsiEncoding') {
            return true;
        }

        $descriptor = $this->fontDescriptor($dict);

        return preg_match('/\/FontFile[23]?\b/', $descriptor) !== 1
            || (preg_match('/\/Flags\s+(\d+)/', $descriptor, $m) === 1 && ((int) $m[1] & 0x20) !== 0);
    }

    private function codePointToUtf8(int $codePoint): string
    {
        if ($codePoint <= 0 || $codePoint > 0x10FFFF || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)) {
            return '';
        }

        return mb_chr($codePoint, 'UTF-8');
    }

    /**
     * Named resources a content stream may use: fonts (Tf) and XObjects (Do).
     *
     * @param  bool $inherit also look at the /Pages nodes above: a page
     *                       inherits the /Resources it does not define
     *                       (Dompdf declares its fonts once, on the root)
     * @return Resources
     */
    private function resourcesOf(int $objNum, bool $inherit): array
    {
        $resources = ['fonts' => [], 'xobjects' => []];
        $visited = [];

        for ($depth = 0; $depth < 32 && ! isset($visited[$objNum]); $depth++) {
            $visited[$objNum] = true;
            $obj = $this->objects->text($objNum);

            // The first definition of a name wins: the nearest one.
            $resources['fonts'] += $this->namedReferences($obj, 'Font');
            $resources['xobjects'] += $this->namedReferences($obj, 'XObject');

            if (! $inherit || ! preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $obj, $m)) {
                break;
            }

            $objNum = (int) $m[1];
        }

        return $resources;
    }

    /**
     * Reads one category (/Font, /XObject) of the resource dictionary of a
     * page, /Pages node or Form XObject. Both the /Resources dictionary
     * and the category dictionary may be written inline or as an indirect
     * reference (LibreOffice writes `/Resources 8 0 R` → `/Font 11 0 R`),
     * and so may each font.
     *
     * @return array<string, int> resource name → object number
     */
    private function namedReferences(string $obj, string $category): array
    {
        $sources = [$obj];

        if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/', $obj, $m)) {
            $sources[] = $this->objects->text((int) $m[1]);
        }

        $refs = [];

        foreach ($sources as $source) {
            $dicts = [];
            $position = 0;

            while (preg_match('/\/' . $category . '\s*<</', $source, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
                $open = $m[0][1] + strlen($m[0][0]);
                $dict = $this->dictionaryContent($source, $open);
                $dicts[] = $dict;
                $position = $open + strlen($dict);
            }

            if (preg_match_all('/\/' . $category . '\s+(\d+)\s+\d+\s+R/', $source, $indirect)) {
                foreach ($indirect[1] as $dictObjNum) {
                    $dicts[] = $this->objects->text((int) $dictObjNum);
                }
            }

            foreach ($dicts as $dict) {
                $position = 0;
                $entry = '/\/([^\s\/<>\[\]()%{}]+)(?:\s+(\d+)\s+\d+\s+R|\s*<<)/';

                while (preg_match($entry, $dict, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
                    $name = $m[1][0];
                    $position = $m[0][1] + strlen($m[0][0]);

                    if (isset($m[2])) {
                        $refs[$name] ??= (int) $m[2][0];

                        continue;
                    }

                    $value = $this->dictionaryContent($dict, $position);
                    $position += strlen($value);

                    if ($category === 'Font') {
                        $refs[$name] ??= $this->directFont($value);
                    }
                }
            }
        }

        return $refs;
    }

    /**
     * What a dictionary contains, up to the `>>` that closes it or, failing
     * that, to the end of the source.
     *
     * @param int $start just after its `<<`
     */
    private function dictionaryContent(string $source, int $start): string
    {
        $depth = 1;
        $position = $start;

        // Strings are skipped: they may contain the delimiters.
        while (preg_match(
            '/<<|>>|\((?:[^()\\\\]++|\\\\.)*+\)|<[0-9A-Fa-f\s]*+>/s',
            $source,
            $m,
            PREG_OFFSET_CAPTURE,
            $position,
        ) === 1) {
            $position = $m[0][1] + strlen($m[0][0]);
            $depth += ['<<' => 1, '>>' => -1][$m[0][0]] ?? 0;

            if ($depth === 0) {
                return substr($source, $start, $m[0][1] - $start);
            }
        }

        return substr($source, $start);
    }

    /**
     * Number under which a font written in place in the resources, instead
     * of being an object of its own, is known: negative, so that it is
     * never the number of an object of the file.
     */
    private function directFont(string $content): int
    {
        // Every page that inherits or repeats the resources gets here.
        $key = md5($content);

        if (! isset($this->directFonts[$key])) {
            $number = -1 - count($this->directFonts);
            $this->directFonts[$key] = $number;
            $this->objects->add($number, "<<{$content}>>");
        }

        return $this->directFonts[$key];
    }

    /**
     * Family and style told by the name of a font.
     *
     * @return array{family: string, bold: bool, italic: bool}|null null when it has no name
     */
    private function fontMetadata(int $objNum): ?array
    {
        return array_key_exists($objNum, $this->fontMetaByObjNum)
            ? $this->fontMetaByObjNum[$objNum]
            : $this->fontMetaByObjNum[$objNum] = $this->fontMetadataFrom($this->objects->text($objNum));
    }

    /**
     * @return array{family: string, bold: bool, italic: bool}|null
     */
    private function fontMetadataFrom(string $data): ?array
    {
        $baseFont = '';

        if (preg_match('/\/BaseFont\s*\/([^\/\s>\[]+)/', $data, $m)) {
            $baseFont = str_replace('#20', ' ', $m[1]);
        }

        if ($baseFont === '') {
            return null;
        }

        if (preg_match('/^[A-Z]{6}\+/', $baseFont)) {
            $baseFont = substr($baseFont, 7);
        }

        // A PostScript name is the family, a hyphen (a comma in the
        // names Windows makes up) and the style. Only what the style
        // flags can carry is taken off: "Roboto-Light" stays whole, or
        // nothing would tell that it is light.
        $style = preg_match(
            '/[,-]((?:Bold|Italic|Oblique|Regular|Roman|It|Bd)*(?:MT)?)$/i',
            $baseFont,
            $m,
        ) === 1 ? $m[1] : '';
        $bold = preg_match('/Bold/i', $baseFont) === 1 || preg_match('/Bd/', $style) === 1;
        $italic = preg_match('/Italic|Oblique/i', $baseFont) === 1 || preg_match('/It/', $style) === 1;
        $family = $style === '' ? $baseFont : substr($baseFont, 0, -strlen($style) - 1);
        // "ArialMT" is the regular face of "Arial-BoldMT": the foundry
        // mark (Monotype) is not part of the family either.
        $family = preg_replace('/(?<=[a-z]|PS)MT$/', '', $family) ?? $family;

        return ['family' => $family, 'bold' => $bold, 'italic' => $italic];
    }

    /* =============================================================
     | Glyph widths
     |============================================================= */

    /**
     * Advance widths of the glyphs of a font, so that the width of a shown
     * string — hence the gap left before the next one — can be measured.
     *
     * @return FontMetrics|null null when the widths cannot be known
     */
    private function fontMetrics(int $objNum): ?array
    {
        if (array_key_exists($objNum, $this->fontWidths)) {
            return $this->fontWidths[$objNum];
        }

        $dict = $this->objects->text($objNum);
        $metrics = null;

        if ($this->isCompositeFont($dict)) {
            $metrics = $this->compositeFontWidths($dict);
        } elseif (preg_match('/\/Subtype\s*\/(Type1|MMType1|TrueType|Type3)\b/', $dict, $m) === 1) {
            $metrics = $this->simpleFontWidths($dict, $m[1] === 'Type3');
        }

        return $this->fontWidths[$objNum] = $metrics;
    }

    /**
     * Simple font: one byte per glyph, widths listed from /FirstChar. The
     * standard 14 fonts may omit /Widths; their metrics are built in.
     *
     * @return FontMetrics|null null when the widths cannot be known
     */
    private function simpleFontWidths(string $dict, bool $isType3): ?array
    {
        $list = $this->arrayEntry($dict, 'Widths');

        if ($list === null) {
            $core = Core14Widths::FONTS[$this->baseFontName($dict)] ?? null;

            return $core === null ? null : ['widths' => $core['widths'], 'default' => $core['default']];
        }

        // Type 3 widths are in glyph space: /FontMatrix brings them to
        // text space ([0.001 0 0 0.001 0 0] makes them 1/1000 em already).
        $scale = 1.0;

        if ($isType3 && preg_match('/\/FontMatrix\s*\[\s*(-?\d*\.?\d+)/', $dict, $m)) {
            $scale = abs((float) $m[1]) * 1000;
        }

        // Codes are single bytes: nothing past 255 can be looked up.
        $code = preg_match('/\/FirstChar\s+(\d+)/', $dict, $m) ? min((int) $m[1], 0x100) : 0;
        preg_match_all('/-?\d*\.?\d+/', substr($list, 0, self::MAX_CODE_ARRAY_BYTES), $numbers);
        $widths = [];

        foreach (array_slice($numbers[0], 0, 0x100 - $code) as $width) {
            $widths[$code++] = (float) $width * $scale;
        }

        $missing = preg_match('/\/MissingWidth\s+(-?\d*\.?\d+)/', $this->fontDescriptor($dict), $m)
            ? (float) $m[1] * $scale
            : 0.0;

        return ['widths' => $widths, 'default' => $missing];
    }

    /**
     * CID widths read per page. `0 65535 500` is twelve bytes long and
     * stands for 65 536 of them, once per font or as often as it is repeated.
     */
    private const MAX_CID_WIDTHS = 0x80000;

    /** Longest /W array read, enough for every CID to have its own entry. */
    private const MAX_CID_WIDTHS_BYTES = 0x100000;

    /**
     * Composite (Type 0) font. The /W array of the descendant CIDFont is
     * indexed by CID, which equals the character code only under an
     * Identity encoding; any other encoding falls back on /DW for every
     * glyph.
     *
     * @return FontMetrics|null
     */
    private function compositeFontWidths(string $dict): ?array
    {
        if (! preg_match('/\/DescendantFonts\s*\[?\s*(\d+)\s+\d+\s+R/', $dict, $m)) {
            return null;
        }

        $descendant = $this->objects->text((int) $m[1]);

        // /DescendantFonts may itself point at the one-element array.
        if (! str_contains($descendant, '/Subtype') && preg_match('/\[\s*(\d+)\s+\d+\s+R/', $descendant, $m)) {
            $descendant = $this->objects->text((int) $m[1]);
        }

        $default = preg_match('/\/DW\s+(-?\d*\.?\d+)/', $descendant, $m) ? (float) $m[1] : 1000.0;
        $widths = [];
        $list = preg_match('/\/Encoding\s*\/Identity-[HV]\b/', $dict) === 1
            ? $this->arrayEntry($descendant, 'W')
            : null;

        if ($list !== null) {
            preg_match_all('/\[|\]|-?\d*\.?\d+/', substr($list, 0, self::MAX_CID_WIDTHS_BYTES), $t);
            $tokens = $t[0];
            $count = count($tokens);
            $i = 0;

            while ($i + 1 < $count && $this->cidWidthsLeft > 0) {
                $cid = max(0, (int) $tokens[$i]);

                if ($tokens[$i + 1] === '[') {
                    // c [w1 w2 …]: consecutive CIDs starting at c
                    for ($i += 2; $i < $count && $tokens[$i] !== ']'; $i++) {
                        if ($tokens[$i] !== '[' && $cid <= 0xFFFF) {
                            $widths[$cid++] = (float) $tokens[$i];
                            $this->cidWidthsLeft--;
                        }
                    }

                    $i++;

                    continue;
                }

                if ($i + 2 >= $count) {
                    break;
                }

                // cFirst cLast w: one width for the whole range
                $last = min((int) $tokens[$i + 1], 0xFFFF);
                $width = (float) $tokens[$i + 2];
                $this->cidWidthsLeft -= max(1, $last - $cid + 1);

                for (; $cid <= $last; $cid++) {
                    $widths[$cid] = $width;
                }

                $i += 3;
            }
        }

        return ['widths' => $widths, 'default' => $default];
    }

    /**
     * Content of the array stored under $key, whether it is written
     * inline (`/Widths [ … ]`) or as an indirect reference (`/Widths 9 0 R`).
     */
    private function arrayEntry(string $source, string $key): ?string
    {
        if (! preg_match('/\/' . $key . '\s*(\[|(\d+)\s+\d+\s+R)/', $source, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        if ($m[1][0] === '[') {
            return $this->bracketContent($source, $m[1][1]);
        }

        $target = $this->objects->text((int) $m[2][0]);
        $open = strpos($target, '[');

        return $open === false ? null : $this->bracketContent($target, $open);
    }

    /**
     * @return string|null what lies between the bracket at $open and its match
     */
    private function bracketContent(string $source, int $open): ?string
    {
        $depth = 0;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
            $i += strcspn($source, '[]', $i);

            if ($i >= $length) {
                break;
            }

            $depth += $source[$i] === '[' ? 1 : -1;

            if ($depth === 0) {
                return substr($source, $open + 1, $i - $open - 1);
            }
        }

        return null;
    }

    /**
     * Reads a shown string code by code: what it says and how wide it is.
     *
     * @param  Font             $font    [] when the font could not be found
     * @param  FontMetrics|null $metrics null when the glyph widths are unknown
     * @return array{0: string, 1: int, 2: int, 3: float} [text, number of glyphs, glyphs whose
     *                                                     character is a guess, sum of the glyph widths]
     */
    private function readString(string $bytes, array $font, ?array $metrics): array
    {
        if (($font['codeLength'] ?? 1) === 1 && ! isset($font['toUnicode'])) {
            return $this->readSimpleString($bytes, $font, $metrics);
        }

        $cmap = $font['toUnicode'] ?? null;
        $fixedLength = $font['codeLength'] ?? 2;
        $length = strlen($bytes);
        $text = '';
        $glyphs = 0;
        $guesses = 0;
        $units = 0.0;

        for ($i = 0; $i < $length; $i += $codeLength) {
            $codeLength = $fixedLength > 0 ? $fixedLength : ($cmap?->codeLengthAt($bytes, $i) ?? 1);

            if ($i + $codeLength > $length) {
                break; // half a code
            }

            $code = 0;

            for ($j = 0; $j < $codeLength; $j++) {
                $code = ($code << 8) | ord($bytes[$i + $j]);
            }

            $glyphs++;

            if ($metrics !== null) {
                $units += $metrics['widths'][$code] ?? $metrics['default'];
            }

            if ($cmap === null) {
                continue;
            }

            $char = $cmap->text($code);

            if ($char === null) {
                $guesses++;
                $char = $code >= 0x20 ? $this->codePointToUtf8($code) : '';
            }

            $text .= $char;
        }

        return $cmap === null
            ? [$this->decodeTextBytes($bytes, false), $glyphs, $glyphs, $units]
            : [$text, $glyphs, $guesses, $units];
    }

    /**
     * @param  Font             $font
     * @param  FontMetrics|null $metrics
     * @return array{0: string, 1: int, 2: int, 3: float}
     */
    private function readSimpleString(string $bytes, array $font, ?array $metrics): array
    {
        $glyphs = strlen($bytes);
        $guesses = ($font['readable'] ?? false) ? 0 : $glyphs;
        $units = 0.0;
        $unexplained = $font['guesses'] ?? [];

        if (isset($font['characters'])) {
            $text = strtr($bytes, $font['characters']);
            $guesses = 0;
        } else {
            $text = $this->decodeTextBytes($bytes, false);
        }

        if ($metrics !== null || $unexplained !== []) {
            foreach (count_chars($bytes, 1) as $code => $count) {
                $guesses += isset($unexplained[$code]) ? $count : 0;
                $units += $metrics === null ? 0 : $count * ($metrics['widths'][$code] ?? $metrics['default']);
            }
        }

        return [$text, $glyphs, $guesses, $units];
    }

    /* =============================================================
     | Content of a page
     |============================================================= */

    /**
     * Content stream of a page. That of the Form XObjects it draws is not
     * part of it: they are interpreted where the Do operator draws them,
     * with a matrix and resources of their own.
     */
    private function pageContent(int $pageObjNum): string
    {
        $contents = $this->objects->entries($this->objects->text($pageObjNum))['Contents'] ?? null;

        if ($contents === null) {
            return $this->objects->stream($pageObjNum);
        }

        $streams = [];

        // The streams of a /Contents array form one single content stream
        // (ISO 32000-1 §7.8.2): the graphics state, and even a text object,
        // carry over from one part to the next.
        foreach ($this->objects->references($contents) as $number) {
            // Pages may share their content; a small file must not cost the
            // reading of thousands of large ones.
            if (isset($this->contentsRead[$number]) && ! $this->allowsRepeating($this->contentsRead[$number])) {
                continue;
            }

            $stream = $this->objects->stream($number);
            $this->contentsRead[$number] = strlen($stream);
            $streams[] = $stream;
        }

        return implode("\n", $streams);
    }

    /* =============================================================
     | Text Extraction from Content Streams
     |============================================================= */

    /** @var array{a: float, b: float, c: float, d: float, e: float, f: float} */
    private const CTM_IDENTITY = ['a' => 1.0, 'b' => 0.0, 'c' => 0.0, 'd' => 1.0, 'e' => 0.0, 'f' => 0.0];

    /** @var GraphicsState */
    private const INITIAL_GRAPHICS_STATE = [
        'ctm' => self::CTM_IDENTITY,
        'fill' => null,
        'charSpacing' => 0.0,
        'wordSpacing' => 0.0,
        'horizontalScale' => 1.0,
        'leading' => 0.0,
        'font' => null,
        'fontSize' => 12.0,
        'fontSelected' => false,
    ];

    /**
     * Interprets a content stream operator by operator and collects every
     * piece of shown text with its position on the page.
     *
     * Operators are read as a token sequence (ISO 32000-1 §7.8.2), never
     * line by line: producers are free to put several text objects on one
     * physical line (TCPDF) or the whole page on a single line, and to move
     * the origin between two text objects of the same line.
     *
     * A Form XObject is interpreted where `Do` draws it: under the matrix
     * in force at that point, with its own resources — its /F1 is seldom
     * the /F1 of the page.
     *
     * @param  Resources $resources fonts and XObjects the stream may name
     * @param  HighlightMap  $highlights completed with the rectangles the stream fills
     * @param  GraphicsState $state graphics state the stream starts in
     * @param  array<int, true> $openForms forms being drawn, to stop a form that draws itself
     * @return list<Segment>
     */
    private function extractTextLines(
        string $stream,
        array $resources,
        HighlightMap $highlights,
        array $state = self::INITIAL_GRAPHICS_STATE,
        array $openForms = [],
    ): array {
        /** @var list<Segment> $lines */
        $lines = [];
        /** @var list<GraphicsState> $stateStack */
        $stateStack = [];
        $unsavedStates = 0;

        $pendingRect = null;
        $inText = false;
        $lineMatrix = self::CTM_IDENTITY;
        $textMatrix = self::CTM_IDENTITY;
        // Index of the segment the next shown string continues, as long as
        // no operator has moved the text position since.
        $continues = null;
        // Displacement (in em) left at the end of what was shown last: with
        // the one the next string starts with, it may be a word space.
        $trailing = 0.0;
        // Index of the last segment that sits on the baseline of its line.
        $host = null;

        foreach (ContentStreamLexer::instructions($stream, true) as [$op, $args]) {
            switch ($op) {
                case 'q':
                    if (count($stateStack) < self::MAX_GRAPHICS_STATE_DEPTH) {
                        $stateStack[] = $state;
                    } else {
                        $unsavedStates++;
                    }

                    break;

                case 'Q':
                    if ($unsavedStates > 0) {
                        $unsavedStates--;

                        break;
                    }

                    $saved = array_pop($stateStack);

                    if ($saved !== null) {
                        // Q restores the font with the rest of the state
                        // (§8.4.2). When there is none to go back to, the
                        // last Tf stays active instead of leaving the text
                        // without a font: some exports select it once,
                        // inside a q … Q group, and rely on it afterwards.
                        if (! $saved['fontSelected']) {
                            $saved['font'] = $state['font'];
                            $saved['fontSize'] = $state['fontSize'];
                        }

                        $state = $saved;
                    }

                    break;

                case 'cm':
                    $n = $this->trailingNumbers($args, 6);

                    if ($n !== null) {
                        $state['ctm'] = $this->multiplyCtm($this->matrixFromNumbers($n), $state['ctm']);
                    }

                    break;

                case 'rg':
                    $n = $this->trailingNumbers($args, 3);

                    if ($n !== null) {
                        $state['fill'] = $this->rgbComponentsToHex($n[0], $n[1], $n[2]);
                    }

                    break;

                case 're':
                    $n = $this->trailingNumbers($args, 4);

                    if ($n !== null) {
                        $pendingRect = ['x' => $n[0], 'y' => $n[1], 'w' => $n[2], 'h' => $n[3]];
                    }

                    break;

                case 'f':
                case 'F':
                case 'f*':
                case 'B':
                case 'B*':
                case 'b':
                case 'b*':
                    if ($pendingRect !== null && $state['fill'] !== null) {
                        $highlights->add($this->highlightRectFor($pendingRect, $state['ctm'], $state['fill']));
                    }

                    $pendingRect = null;

                    break;

                case 'S':
                case 's':
                case 'n':
                    // The path ends without being filled (stroke or clip
                    // only): its rectangle is not a background.
                    $pendingRect = null;

                    break;

                case 'Do':
                    $name = $args[count($args) - 1] ?? null;
                    $objNum = $name !== null && $name[0] === 'name'
                        ? ($resources['xobjects'][$name[1]] ?? null)
                        : null;

                    if ($objNum === null) {
                        break;
                    }

                    if ($this->isImageXObject($objNum)) {
                        $this->pageImages[$objNum] = $objNum;

                        break;
                    }

                    if (isset($openForms[$objNum]) || count($openForms) >= self::MAX_FORM_DEPTH) {
                        break;
                    }

                    $form = $this->formXObject($objNum);
                    // Nesting multiplies: a form drawn 200 times by a form
                    // drawn 200 times is read 40 000 times.
                    $isRepeated = isset($this->formsDrawn[$objNum]);

                    if ($form === null || ($isRepeated && ! $this->allowsRepeating(strlen($form['stream'])))) {
                        break;
                    }

                    $this->formsDrawn[$objNum] = true;

                    // A form sees its own resources first, then those of
                    // whatever draws it (forms without /Resources rely on it).
                    $formResources = $form['resources'];
                    $formResources['fonts'] += $resources['fonts'];
                    $formResources['xobjects'] += $resources['xobjects'];

                    $formState = $state;
                    $formState['ctm'] = $this->multiplyCtm($form['matrix'], $state['ctm']);

                    $formLines = $this->extractTextLines(
                        $form['stream'],
                        $formResources,
                        $highlights,
                        $formState,
                        $openForms + [$objNum => true],
                    );

                    if ($isRepeated) {
                        $this->repeatedTextsLeft -= count($formLines);
                        $this->pageRepeatedTextsLeft -= count($formLines);
                    }

                    foreach ($formLines as $line) {
                        $lines[] = $line;
                    }

                    $continues = null;
                    $host = null;

                    break;

                case 'BT':
                    $inText = true;
                    $lineMatrix = $textMatrix = self::CTM_IDENTITY;
                    $continues = null;

                    break;

                case 'ET':
                    $inText = false;
                    $continues = null;

                    break;

                case 'Tf':
                    $size = $this->trailingNumbers($args, 1);
                    $name = $args[count($args) - 2] ?? null;

                    if ($size !== null && $name !== null && $name[0] === 'name') {
                        $state['font'] = $resources['fonts'][$name[1]] ?? null;
                        $state['fontSize'] = $size[0];
                        $state['fontSelected'] = true;
                    }

                    break;

                case 'Tc':
                    $state['charSpacing'] = $this->trailingNumbers($args, 1)[0] ?? $state['charSpacing'];

                    break;

                case 'Tw':
                    $state['wordSpacing'] = $this->trailingNumbers($args, 1)[0] ?? $state['wordSpacing'];

                    break;

                case 'Tz':
                    $n = $this->trailingNumbers($args, 1);

                    if ($n !== null) {
                        $state['horizontalScale'] = $n[0] / 100;
                    }

                    break;

                case 'TL':
                    $state['leading'] = $this->trailingNumbers($args, 1)[0] ?? $state['leading'];

                    break;

                case 'Td':
                case 'TD':
                    $n = $this->trailingNumbers($args, 2);

                    if ($n !== null) {
                        if ($op === 'TD') {
                            $state['leading'] = -$n[1];
                        }

                        $lineMatrix = $textMatrix = $this->translateTextLine($lineMatrix, $n[0], $n[1]);
                        $continues = null;
                    }

                    break;

                case 'Tm':
                    $n = $this->trailingNumbers($args, 6);

                    if ($n !== null) {
                        $lineMatrix = $textMatrix = $this->matrixFromNumbers($n);
                        $continues = null;
                    }

                    break;

                case 'T*':
                    $lineMatrix = $textMatrix = $this->translateTextLine($lineMatrix, 0.0, -$state['leading']);
                    $continues = null;

                    break;

                case 'Tj':
                case 'TJ':
                case "'":
                case '"':
                    if (! $inText) {
                        break;
                    }

                    if ($op === '"') {
                        $n = $this->trailingNumbers(array_slice($args, 0, -1), 2);

                        if ($n !== null) {
                            [$state['wordSpacing'], $state['charSpacing']] = $n;
                        }
                    }

                    if ($op === "'" || $op === '"') {
                        $lineMatrix = $textMatrix = $this->translateTextLine($lineMatrix, 0.0, -$state['leading']);
                        $continues = null;
                    }

                    $operand = $args[count($args) - 1] ?? null;

                    if ($operand === null) {
                        break;
                    }

                    $font = $state['font'];
                    $ctm = $state['ctm'];

                    [$text, $advance, $leading, $trail, $tracking, $undecoded] = $this->showText(
                        $operand,
                        $font === null ? [] : $this->font($font),
                        $font === null ? null : $this->fontMetrics($font),
                        $state['fontSize'],
                        $state['charSpacing'],
                        $state['wordSpacing'],
                    );

                    $em = $state['fontSize'] * $state['horizontalScale'];
                    $gapBefore = $trailing + $leading;
                    $trailing = $text === '' ? $trailing + $trail : $trail;

                    // The run starts at its first glyph and ends with its
                    // last one: a displacement on either side is a gap.
                    $first = $this->translateTextLine($textMatrix, $leading * $em, 0.0);
                    [$pageX, $pageY] = $this->transformPoint($first['e'], $first['f'], $ctm);
                    $baseline = $this->multiplyCtm($textMatrix, $ctm);
                    // A negative size or scale turns the glyphs around.
                    [$angle, $skew] = $this->readingAngle($baseline, $em < 0.0, $state['horizontalScale'] < 0.0);
                    [$x, $y] = $this->alongBaseline($pageX, $pageY, $angle);
                    $endX = null;

                    if ($advance !== null) {
                        $width = $advance * $state['horizontalScale'];
                        $last = $this->translateTextLine($textMatrix, $width - $trail * $em, 0.0);
                        $textMatrix = $this->translateTextLine($textMatrix, $width, 0.0);
                        [$endPageX, $endPageY] = $this->transformPoint($last['e'], $last['f'], $ctm);
                        [$lastX, $lastY] = $this->alongBaseline($endPageX, $endPageY, $angle);

                        // Only a left-to-right run along the axis has an end
                        // abscissa that can be compared with the next start.
                        if ($lastX >= $x && abs($lastY - $y) < 0.5) {
                            $endX = $lastX;
                        }
                    }

                    if ($text === '') {
                        break;
                    }

                    $previous = $continues === null ? null : $lines[$continues];

                    if ($previous !== null
                        && $gapBefore - max($tracking, $previous['tracking'] ?? 0.0) >= self::WORD_GAP_EM
                        && ! $this->startsWithSpace($text)
                        && ! $this->endsWithSpace($previous['text'])) {
                        $text = ' ' . $text;
                    }

                    $fontSize = $this->renderedFontSize($state['fontSize'], $lineMatrix, $ctm);
                    $highlight = $highlights->colorAt($pageX, $pageY, $fontSize, $angle);

                    if ($previous !== null
                        && ($previous['font'] ?? null) === $font
                        && ($previous['fontSize'] ?? null) === $fontSize
                        && ($previous['highlight'] ?? null) === $highlight) {
                        // Same run, shown in several pieces: one segment.
                        $previous['text'] .= $text;

                        if (! $undecoded) {
                            unset($previous['undecoded']);
                        }

                        if ($endX !== null) {
                            $previous['xEnd'] = $endX;
                        } else {
                            unset($previous['xEnd']);
                        }

                        $lines[$continues] = $previous;

                        break;
                    }

                    $segment = [
                        'text' => $text,
                        'x' => round($x, 1),
                        'y' => round($y, 1),
                        'fontSize' => $fontSize,
                        'scaleX' => $this->ctmHorizontalScale($ctm),
                    ];

                    if ($angle !== 0) {
                        $segment['angle'] = $angle;
                    }

                    if ($skew !== 0.0) {
                        $segment['skew'] = $skew;
                    }

                    if ($undecoded) {
                        $segment['undecoded'] = true;
                    }

                    if ($tracking > 0.0) {
                        $segment['tracking'] = $tracking;
                    }

                    if ($font !== null) {
                        $segment['font'] = $font;
                    }

                    if ($highlight !== null) {
                        $segment['highlight'] = $highlight;
                    }

                    if ($endX !== null) {
                        $segment['xEnd'] = $endX;
                    }

                    if ($continues !== null) {
                        $segment['glued'] = true;
                    }

                    $newest = count($lines) - 1;

                    if ($host !== null && $this->isAttachedTo($segment, $lines[$host], $lines[$newest])) {
                        if ($fontSize <= ($lines[$host]['fontSize'] ?? $fontSize)) {
                            $segment['y'] = $lines[$host]['y'];
                        } else {
                            // The mark came first: a footnote number and
                            // its note, one line with the note's baseline.
                            $markY = $lines[$host]['y'];
                            $first = $newest;

                            while ($first > 0
                                && $newest - $first < self::MAX_MARK_PIECES
                                && $lines[$first - 1]['y'] === $markY) {
                                $first--;
                            }

                            // Longer than that, it is a line of text next to
                            // a larger one: it stays where it is.
                            if ($newest - $first < self::MAX_MARK_PIECES) {
                                for ($i = $first; $i <= $newest; $i++) {
                                    $mark = $lines[$i];
                                    $mark['y'] = $segment['y'];
                                    $lines[$i] = $mark;
                                }
                            }

                            $host = null;
                        }
                    } else {
                        $host = null;
                    }

                    $lines[] = $segment;
                    $continues = count($lines) - 1;
                    $host ??= $continues;

                    break;
            }
        }

        return $lines;
    }

    /** A form drawing a form drawing a form…: nesting stops here. */
    private const MAX_FORM_DEPTH = 10;

    /**
     * What may be read more than once: forms drawn several times — letter
     * heads, symbols of a map — and content shared by several pages. All
     * that a file contains is read once whatever its size; a few KB asking
     * for the same thing over and over must not cost minutes. Past the
     * allowance of the document, each page still has a small one.
     */
    private const MAX_REPEATED_BYTES = 64 * 1024 * 1024;

    private const MAX_REPEATED_BYTES_PER_PAGE = 16 * 1024 * 1024;

    private const MIN_REPEATED_BYTES_PER_PAGE = 1024 * 1024;

    private const MAX_REPEATED_TEXTS = 200_000;

    private const MAX_REPEATED_TEXTS_PER_PAGE = 50_000;

    private const MIN_REPEATED_TEXTS_PER_PAGE = 2_000;

    /** What drawing a form costs at least, however little it contains. */
    private const MIN_REPEATED_BYTES = 1024;

    private function startRepeating(): void
    {
        $this->pageRepeatedBytesLeft = max(
            self::MIN_REPEATED_BYTES_PER_PAGE,
            min(self::MAX_REPEATED_BYTES_PER_PAGE, $this->repeatedBytesLeft),
        );
        $this->pageRepeatedTextsLeft = max(
            self::MIN_REPEATED_TEXTS_PER_PAGE,
            min(self::MAX_REPEATED_TEXTS_PER_PAGE, $this->repeatedTextsLeft),
        );
    }

    /**
     * Takes the reading, once more, of a stream off the allowance.
     */
    private function allowsRepeating(int $bytes): bool
    {
        $bytes = max(self::MIN_REPEATED_BYTES, $bytes);

        if ($bytes > $this->pageRepeatedBytesLeft || $this->pageRepeatedTextsLeft <= 0) {
            return false;
        }

        $this->pageRepeatedBytesLeft -= $bytes;
        $this->repeatedBytesLeft -= $bytes;

        return true;
    }

    /** Decoded forms kept for the next time they are drawn, in bytes. */
    private const MAX_FORMS_SIZE = 8 * 1024 * 1024;

    private function forgetForms(): void
    {
        $this->forms = [];
        $this->formsSize = 0;
    }

    /**
     * Decoded content, own resources and matrix of a Form XObject; null
     * when the object is missing or can draw neither text nor a highlight
     * (no text object, no rectangle, no other XObject).
     *
     * @return array{stream: string, resources: Resources, matrix: Matrix}|null
     */
    private function formXObject(int $objNum): ?array
    {
        if (isset($this->forms[$objNum]) || isset($this->undrawable[$objNum])) {
            return $this->forms[$objNum] ?? null;
        }

        $stream = $this->objects->stream($objNum);

        if (! str_contains($stream, 'BT') && ! str_contains($stream, 'Do') && ! str_contains($stream, 're')) {
            $this->undrawable[$objNum] = false;

            return null;
        }

        $form = [
            'stream' => $stream,
            'resources' => $this->resourcesOf($objNum, false),
            'matrix' => $this->formMatrix($objNum),
        ];

        // One large figure per page adds up: only what is small, or alone,
        // is worth keeping.
        if (strlen($stream) <= self::MAX_FORMS_SIZE) {
            if ($this->formsSize + strlen($stream) > self::MAX_FORMS_SIZE) {
                $this->forgetForms();
            }

            $this->forms[$objNum] = $form;
            $this->formsSize += strlen($stream);
        }

        return $form;
    }

    private function isImageXObject(int $objNum): bool
    {
        if (! isset($this->undrawable[$objNum])
            && preg_match('/\/Subtype\s*\/Image\b/', $this->objects->text($objNum)) === 1) {
            $this->undrawable[$objNum] = true;
        }

        return $this->undrawable[$objNum] ?? false;
    }

    private function imageFile(int $objNum): ?ImageXObject
    {
        if (! array_key_exists($objNum, $this->imageFiles)) {
            $this->imageFiles[$objNum] = ImageXObject::read($this->objects, $objNum);
        }

        return $this->imageFiles[$objNum];
    }

    /**
     * /Matrix of a Form XObject: form space → the space it is drawn in.
     *
     * @return Matrix
     */
    private function formMatrix(int $objNum): array
    {
        if (! preg_match('/\/Matrix\s*\[([^\]]*)\]/', $this->objects->text($objNum), $m)) {
            return self::CTM_IDENTITY;
        }

        preg_match_all('/-?\d*\.?\d+/', $m[1], $numbers);

        return count($numbers[0]) === 6
            ? $this->matrixFromNumbers(array_map('floatval', $numbers[0]))
            : self::CTM_IDENTITY;
    }

    /**
     * Deepest q nesting kept. Viewers stop far lower (Acrobat: 28); a
     * stream made of millions of q must not grow the stack without bound.
     */
    private const MAX_GRAPHICS_STATE_DEPTH = 256;

    /**
     * Gap, in em, from which a TJ displacement or the distance between two
     * strings is read as a word space. Kerning stays well under it; the
     * tightest justified space stays above.
     */
    private const WORD_GAP_EM = 0.18;

    /** Baselines this close, in points, belong to the same line. */
    private const SAME_LINE_TOLERANCE = 2.0;

    /**
     * Letter spacing this wide or wider, in an array without a single space
     * character, is rather a row of one-character words.
     */
    private const MAX_TRACKING_EM = 0.45;

    /**
     * Decodes the operand of a text-showing operator (Tj, TJ, ', ") and
     * measures how far it moves the text position.
     *
     * @param  Operand $operand
     * @param  Font    $font    [] when the font could not be found
     * @param  FontMetrics|null $metrics null when the glyph widths are unknown
     * @return array{0: string, 1: float|null, 2: float, 3: float, 4: float, 5: bool}
     *         [text, advance in text space units — null when unknown,
     *         displacement before the first glyph, displacement after the
     *         last one, letter spacing (all three in em), whether most
     *         characters are guesses]
     */
    private function showText(
        array $operand,
        array $font,
        ?array $metrics,
        float $fontSize,
        float $charSpacing,
        float $wordSpacing,
    ): array {
        $items = $operand[0] === 'arr' ? $operand[1] : [$operand];
        $tracking = $this->trackingOf($items, $font);
        $text = '';
        $advance = 0.0;
        $leading = 0.0;
        $gap = 0.0;
        $glyphs = 0;
        $guesses = 0;
        $spacesAdded = false;
        // Word spacing applies to the single-byte code 32 only (§9.3.3).
        $hasWordSpacing = $wordSpacing !== 0.0 && ($font['codeLength'] ?? 1) === 1;

        foreach ($items as $item) {
            if ($item[0] === 'num') {
                // TJ displacement, in thousandths of an em, subtracted
                // from the position: a large negative value is how many
                // producers (pdfTeX, InDesign…) write the space between
                // two words.
                $shift = -$item[1] / 1000;
                $advance += $shift * $fontSize;
                $gap += $shift;

                continue;
            }

            $bytes = $this->stringBytes($item);

            if ($bytes === null) {
                continue;
            }

            [$piece, $count, $unknown, $units] = $this->readString($bytes, $font, $metrics);
            $glyphs += $count;
            $guesses += $unknown;
            $advance += $units / 1000 * $fontSize + $count * $charSpacing;

            if ($hasWordSpacing) {
                $advance += substr_count($bytes, ' ') * $wordSpacing;
            }

            if ($piece === '') {
                continue;
            }

            if ($text === '') {
                $leading = $gap;
            } elseif ($gap - $tracking >= self::WORD_GAP_EM
                && ! $this->endsWithSpace($text)
                && ! $this->startsWithSpace($piece)) {
                $text .= ' ';
                $spacesAdded = true;
            }

            $gap = 0.0;
            $text .= $piece;
        }

        return [
            $spacesAdded ? $text : $this->collapseCidSpacing($text),
            $metrics === null ? null : $advance,
            $leading,
            $gap,
            $tracking,
            $guesses * 2 > $glyphs || $this->isMostlyUnprintable($text),
        ];
    }

    /**
     * Bytes of a string operand, null when the operand is not a string.
     *
     * @param Operand $item
     */
    private function stringBytes(array $item): ?string
    {
        if ($item[0] === 'str') {
            return PdfObjects::unescape($item[1]);
        }

        if ($item[0] === 'hex') {
            // A final digit left alone stands for a trailing 0 (§7.3.4.3).
            return (string) hex2bin(strlen($item[1]) % 2 === 0 ? $item[1] : $item[1] . '0');
        }

        return null;
    }

    /**
     * Letter spacing of a TJ array, in em. Some producers (LibreOffice,
     * mPDF with kerning) do not use Tc for it: they write every glyph as a
     * string of its own and the spacing as a displacement after each one.
     * What all these displacements have in common says nothing about words,
     * only what a displacement adds to it does.
     *
     * @param list<Operand> $items
     * @param Font          $font
     */
    private function trackingOf(array $items, array $font): float
    {
        $length = max(1, $font['codeLength'] ?? 1);
        $shifts = [];
        $shift = 0.0;
        $strings = 0;
        $hasSpace = false;

        foreach ($items as $item) {
            if ($item[0] === 'num') {
                $shift -= $item[1] / 1000;

                continue;
            }

            $bytes = $this->stringBytes($item);

            if ($bytes === null || $bytes === '') {
                continue;
            }

            if (strlen($bytes) !== $length) {
                return 0.0;
            }

            if ($strings++ > 0) {
                $shifts[] = $shift;
            }

            $shift = 0.0;
            $hasSpace = $hasSpace || trim($this->readString($bytes, $font, null)[0]) === '';
        }

        if ($shifts === []) {
            return 0.0;
        }

        sort($shifts);
        $smallest = max(0.0, $shifts[0]);
        $median = $shifts[count($shifts) >> 1];

        if ($median < self::WORD_GAP_EM) {
            return $smallest;
        }

        // From the width of a word space on, the common displacement may be
        // one. It is letter spacing if there are real spaces besides, or if
        // it comes back unchanged — kerned pairs and word gaps aside — and
        // is not too wide: words of one character in a row are rare, a
        // spaced-out "2024" or "INV-0042" is not, and other readers draw
        // the line at the same place. The cells of a row are spread out
        // too, but each by its own amount.
        $common = count(array_filter($shifts, static fn (float $shift): bool => abs($shift - $median) <= 0.02));
        $isUniform = $common * 2 > count($shifts);

        if ($hasSpace) {
            return $isUniform ? $median : $smallest;
        }

        return $isUniform && $median < self::MAX_TRACKING_EM ? $median : 0.0;
    }

    /**
     * A string made of control characters shows nothing: its codes are not
     * the characters they were taken for.
     */
    private function isMostlyUnprintable(string $text): bool
    {
        $controls = preg_match_all('/[\x00-\x08\x0E-\x1F\x7F]|\xC2[\x80-\x9F]/', $text);

        return $controls !== false && $controls > 0 && $controls * 2 > mb_strlen($text, 'UTF-8');
    }

    /**
     * Angle of a baseline in whole degrees, 0–359, along which its text is
     * put in order. Directions close to an axis are taken for the axis:
     * the words of a scanned page are each set at their own small angle.
     * What this leaves out is returned besides ({@see pageSkew()}).
     * Mirrored text (a transfer sheet) keeps the order of the page.
     *
     * @param Matrix $baseline  text matrix × CTM
     * @param bool   $backwards the glyphs advance to the left of it
     * @param bool   $mirrored  they are flipped before it applies
     * @return array{0: int, 1: float} [angle, degrees between it and the baseline]
     */
    private function readingAngle(array $baseline, bool $backwards, bool $mirrored): array
    {
        $dx = $backwards ? -$baseline['a'] : $baseline['a'];
        $dy = $backwards ? -$baseline['b'] : $baseline['b'];
        $flipped = $baseline['a'] * $baseline['d'] - $baseline['b'] * $baseline['c'] < 0.0;

        if (($dy === 0.0 && $dx >= 0.0) || $flipped !== $mirrored || ! is_finite($dx) || ! is_finite($dy)) {
            return [0, 0.0];
        }

        $exact = rad2deg(atan2($dy, $dx));
        $axis = (int) (round($exact / 90) * 90);
        $skew = $exact - $axis;

        return abs($skew) <= self::MAX_SKEW_DEGREES
            ? [($axis + 360) % 360, $skew]
            : [((int) round($exact) + 360) % 360, 0.0];
    }

    /** Baselines closer to an axis than this are those of a crooked page. */
    private const MAX_SKEW_DEGREES = 10.0;

    /** Over the width of a page, a smaller angle moves a line by less than half a point. */
    private const MIN_SKEW_DEGREES = 0.05;

    /**
     * Angle by which a page is crooked, in degrees: the one that half of
     * its text exceeds and half does not. A scan put askew on the glass
     * gives every line of its text layer about the same; a single slanted
     * word leaves it at 0.
     *
     * @param list<Segment> $lines
     */
    private function pageSkew(array $lines): float
    {
        $weights = [];
        $total = 0;

        foreach ($lines as $line) {
            $length = strlen($line['text']);
            $total += $length;
            $weights[] = [$line['skew'] ?? 0.0, $length];
        }

        usort($weights, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $seen = 0;

        foreach ($weights as [$skew, $length]) {
            $seen += $length;

            if ($seen * 2 >= $total) {
                return abs($skew) < self::MIN_SKEW_DEGREES ? 0.0 : $skew;
            }
        }

        return 0.0;
    }

    /**
     * The highlights of a page once it is turned like its text.
     *
     * @param  list<HighlightRect> $rects
     * @param  Matrix              $rotation
     * @return list<HighlightRect>
     */
    private function turnedHighlights(array $rects, array $rotation): array
    {
        $turned = [];

        foreach ($rects as $rect) {
            // Its centre moves; its sides, a few degrees off, stay the same.
            $x = ($rect['xMin'] + $rect['xMax']) / 2;
            $y = ($rect['yMin'] + $rect['yMax']) / 2;
            [$turnedX, $turnedY] = $this->transformPoint($x, $y, $rotation);
            $rect['xMin'] += $turnedX - $x;
            $rect['xMax'] += $turnedX - $x;
            $rect['yMin'] += $turnedY - $y;
            $rect['yMax'] += $turnedY - $y;
            $turned[] = $rect;
        }

        return $turned;
    }

    /**
     * Coordinates of a point of the page once the page is turned so that
     * the baseline runs from left to right.
     *
     * @return array{0: float, 1: float}
     */
    private function alongBaseline(float $x, float $y, int $angle): array
    {
        if ($angle === 0) {
            return [$x, $y];
        }

        $cos = cos(deg2rad($angle));
        $sin = sin(deg2rad($angle));

        return [$x * $cos + $y * $sin, $y * $cos - $x * $sin];
    }

    /** Largest distance, in em, between a raised glyph and the text it follows. */
    private const ATTACHED_GAP_EM = 0.25;

    /** Pieces a mark standing before its line may be made of. */
    private const MAX_MARK_PIECES = 32;

    /** Largest overlap, in em, of two such pieces: kerning pulls them together. */
    private const ATTACHED_OVERLAP_EM = 0.4;

    /**
     * Whether a piece of text is raised or lowered from the text it follows
     * — exponent, chemical index, footnote mark, the A and the E of the
     * LaTeX logo — and so belongs to the same line. It has a baseline of its
     * own, but it is drawn right after that text, starts where it ends, and
     * overlaps it in height, which the next line of a paragraph never does.
     *
     * @param Segment $segment
     * @param Segment $host last segment sitting on the baseline of the line
     * @param Segment $last last segment read, the host or another raised one
     */
    private function isAttachedTo(array $segment, array $host, array $last): bool
    {
        $rise = $segment['y'] - $host['y'];

        return abs($rise) >= self::SAME_LINE_TOLERANCE
            && $this->overlapsInHeight($rise, $segment['fontSize'] ?? 12.0, $host['fontSize'] ?? 12.0)
            && ($this->startsAtEndOf($host, $segment) || $this->startsAtEndOf($last, $segment));
    }

    /**
     * Whether two pieces of text whose baselines are $rise apart share at
     * least 40 % of the height of the smaller one. A line of text extends
     * from about 0.2 em below its baseline to 0.7 em above it.
     */
    private function overlapsInHeight(float $rise, float $size, float $lineSize): bool
    {
        $shared = min($rise + 0.7 * $size, 0.7 * $lineSize) - max($rise - 0.2 * $size, -0.2 * $lineSize);

        return $shared >= 0.4 * 0.9 * min($size, $lineSize);
    }

    /**
     * @param Segment $previous
     * @param Segment $next
     */
    private function startsAtEndOf(array $previous, array $next): bool
    {
        if (! isset($previous['xEnd']) || ($previous['angle'] ?? 0) !== ($next['angle'] ?? 0)) {
            return false;
        }

        $em = max($previous['fontSize'] ?? 12.0, $next['fontSize'] ?? 12.0);
        $gap = $next['x'] - $previous['xEnd'];

        return $gap <= self::ATTACHED_GAP_EM * $em && $gap >= -self::ATTACHED_OVERLAP_EM * $em;
    }

    private function startsWithSpace(string $text): bool
    {
        return $text !== '' && preg_match('/^\s/u', $text) === 1;
    }

    private function endsWithSpace(string $text): bool
    {
        // The last character alone: the text of a line is added to piece by
        // piece, reading it whole every time would make long lines slow.
        $start = strlen($text) - 1;

        for ($i = 0; $i < 3 && $start > 0 && (ord($text[$start]) & 0xC0) === 0x80; $i++) {
            $start--;
        }

        return $start >= 0 && preg_match('/^\s/u', substr($text, $start)) === 1;
    }

    /**
     * Returns the last $count operands when they are all numbers.
     *
     * Reading from the end tolerates stray operands left in front by a
     * damaged stream.
     *
     * @param  list<Operand> $args
     * @return list<float>|null
     */
    private function trailingNumbers(array $args, int $count): ?array
    {
        $numbers = [];

        foreach (array_slice($args, -$count) as $arg) {
            if ($arg[0] !== 'num') {
                return null;
            }

            $numbers[] = $arg[1];
        }

        return count($numbers) === $count ? $numbers : null;
    }

    /**
     * @param  list<float> $n six numbers, as written before cm / Tm
     * @return array{a: float, b: float, c: float, d: float, e: float, f: float}
     */
    private function matrixFromNumbers(array $n): array
    {
        return [
            'a' => $n[0] ?? 1.0, 'b' => $n[1] ?? 0.0,
            'c' => $n[2] ?? 0.0, 'd' => $n[3] ?? 1.0,
            'e' => $n[4] ?? 0.0, 'f' => $n[5] ?? 0.0,
        ];
    }

    /**
     * Moves the start of the text line by (tx, ty), expressed in the units
     * of the text matrix itself — a `0 -1.2 Td` under a `12 0 0 12 … Tm`
     * moves 14.4 points, not 1.2.
     *
     * @param  array{a: float, b: float, c: float, d: float, e: float, f: float} $textMatrix
     * @return array{a: float, b: float, c: float, d: float, e: float, f: float}
     */
    private function translateTextLine(array $textMatrix, float $tx, float $ty): array
    {
        $textMatrix['e'] += $tx * $textMatrix['a'] + $ty * $textMatrix['c'];
        $textMatrix['f'] += $tx * $textMatrix['b'] + $ty * $textMatrix['d'];

        return $textMatrix;
    }

    /**
     * Font size as rendered on the page, in points: the Tf operand scaled
     * by the text matrix and the CTM. Producers commonly write `/F1 1 Tf`
     * with a `12 0 0 12 … Tm`, or a large Tf under a `0.1 0 0 0.1 0 0 cm`.
     *
     * @param array{a: float, b: float, c: float, d: float, e: float, f: float} $textMatrix
     * @param array{a: float, b: float, c: float, d: float, e: float, f: float} $ctm
     */
    private function renderedFontSize(float $fontSize, array $textMatrix, array $ctm): float
    {
        $m = $this->multiplyCtm($textMatrix, $ctm);
        $size = abs($fontSize) * sqrt($m['c'] * $m['c'] + $m['d'] * $m['d']);

        if (! is_finite($size) || $size <= 0.0) {
            return $fontSize;
        }

        return round($size, 2);
    }

    /**
     * @param  array{x: float, y: float, w: float, h: float} $rect
     * @param  array{a: float, b: float, c: float, d: float, e: float, f: float} $ctm
     * @return HighlightRect
     */
    private function highlightRectFor(array $rect, array $ctm, string $color): array
    {
        [$x1, $y1] = $this->transformPoint($rect['x'], $rect['y'], $ctm);
        [$x2, $y2] = $this->transformPoint($rect['x'] + $rect['w'], $rect['y'] + $rect['h'], $ctm);

        return [
            'xMin' => min($x1, $x2),
            'xMax' => max($x1, $x2),
            'yMin' => min($y1, $y2),
            'yMax' => max($y1, $y2),
            'color' => $color,
            'painted' => true,
        ];
    }

    /**
     * @return list<HighlightRect>
     */
    private function extractHighlightAnnotations(int $pageObjNum): array
    {
        $annotations = $this->objects->entries($this->objects->text($pageObjNum))['Annots'] ?? '';
        $rects = [];

        foreach ($this->objects->items($annotations) as $annot) {
            if (! preg_match('/\/Subtype\s*\/Highlight\b/', $annot)) {
                continue;
            }

            $color = '#FFFF00';

            if (preg_match('/\/C\s*\[([\d.\s]+)\]/', $annot, $cm)) {
                $parts = preg_split('/\s+/', trim($cm[1])) ?: [];

                if (count($parts) >= 3) {
                    $color = $this->rgbComponentsToHex((float) $parts[0], (float) $parts[1], (float) $parts[2]);
                }
            }

            if (preg_match('/\/QuadPoints\s*\[([^\]]+)\]/', $annot, $qm)) {
                $points = array_map('floatval', preg_split('/\s+/', trim($qm[1])) ?: []);

                for ($i = 0; $i + 7 < count($points); $i += 8) {
                    $xs = [$points[$i], $points[$i + 2], $points[$i + 4], $points[$i + 6]];
                    $ys = [$points[$i + 1], $points[$i + 3], $points[$i + 5], $points[$i + 7]];
                    $rects[] = [
                        'xMin' => min($xs),
                        'xMax' => max($xs),
                        'yMin' => min($ys),
                        'yMax' => max($ys),
                        'color' => $color,
                    ];
                }

                continue;
            }

            if (preg_match('/\/Rect\s*\[([\d.\s\-]+)\]/', $annot, $rm)) {
                $parts = array_map('floatval', preg_split('/\s+/', trim($rm[1])) ?: []);

                if (count($parts) >= 4) {
                    $rects[] = [
                        'xMin' => min($parts[0], $parts[2]),
                        'xMax' => max($parts[0], $parts[2]),
                        'yMin' => min($parts[1], $parts[3]),
                        'yMax' => max($parts[1], $parts[3]),
                        'color' => $color,
                    ];
                }
            }
        }

        return $rects;
    }

    private function rgbComponentsToHex(float $r, float $g, float $b): string
    {
        return sprintf(
            '#%02X%02X%02X',
            (int) round(max(0.0, min(1.0, $r)) * 255),
            (int) round(max(0.0, min(1.0, $g)) * 255),
            (int) round(max(0.0, min(1.0, $b)) * 255),
        );
    }

    /**
     * PDF matrix multiplication: Result = A × B
     *
     * @param  array{a: float, b: float, c: float, d: float, e: float, f: float} $a
     * @param  array{a: float, b: float, c: float, d: float, e: float, f: float} $b
     * @return array{a: float, b: float, c: float, d: float, e: float, f: float}
     */
    private function multiplyCtm(array $a, array $b): array
    {
        return [
            'a' => $a['a'] * $b['a'] + $a['b'] * $b['c'],
            'b' => $a['a'] * $b['b'] + $a['b'] * $b['d'],
            'c' => $a['c'] * $b['a'] + $a['d'] * $b['c'],
            'd' => $a['c'] * $b['b'] + $a['d'] * $b['d'],
            'e' => $a['e'] * $b['a'] + $a['f'] * $b['c'] + $b['e'],
            'f' => $a['e'] * $b['b'] + $a['f'] * $b['d'] + $b['f'],
        ];
    }

    /**
     * Transforms a local text position through the CTM to page coordinates.
     *
     * @param  array{a: float, b: float, c: float, d: float, e: float, f: float} $ctm
     * @return array{0: float, 1: float}
     */
    private function transformPoint(float $x, float $y, array $ctm): array
    {
        return [
            $ctm['a'] * $x + $ctm['c'] * $y + $ctm['e'],
            $ctm['b'] * $x + $ctm['d'] * $y + $ctm['f'],
        ];
    }

    /**
     * Turns the text of a page into paragraphs and tables, one reading
     * direction after the other: a landscape table stored on its side, a
     * note in the margin or the label of a vertical axis are lines of their
     * own, not pieces of the lines they cross. The direction with the most
     * text comes first.
     *
     * @param list<Segment> $lines
     */
    private function buildPageElements(array $lines, Section $section): void
    {
        $directions = [];
        $lengths = [];

        foreach ($this->withoutUndecodedNoise($lines) as $line) {
            $angle = $line['angle'] ?? 0;
            $directions[$angle][] = $line;
            $lengths[$angle] = ($lengths[$angle] ?? 0) + strlen($line['text']);
        }

        arsort($lengths);

        foreach (array_keys($lengths) as $angle) {
            $this->sortAndBuildElements($directions[$angle], $section);
        }
    }

    /**
     * Leaves out the character codes that could not be turned into text:
     * glyph numbers of a subset font that says nothing about them, bytes of
     * a damaged stream. How the text looks is no reason to drop it — a
     * table is full of "+2.5" and "9 %", a list of bullets — so only
     * segments whose codes had no known meaning are considered, all those
     * of a font together, and only once some of these codes have proved to
     * be no characters ({@see isGarbageText()}).
     *
     * @param  list<Segment> $lines
     * @return list<Segment>
     */
    private function withoutUndecodedNoise(array $lines): array
    {
        $undecoded = [];

        foreach ($lines as $line) {
            if ($line['undecoded'] ?? false) {
                $font = $line['font'] ?? 0;
                $undecoded[$font] = ($undecoded[$font] ?? '') . ' ' . $line['text'];
            }
        }

        $noise = array_filter(
            $undecoded,
            fn (string $text): bool => $this->isMostlyUnprintable($text) || $this->isGarbageText($text),
        );

        if ($noise === []) {
            return $lines;
        }

        $kept = [];
        // After something left out: whether it continued text that is kept.
        $continued = null;

        foreach ($lines as $line) {
            $glued = $line['glued'] ?? false;

            if (($line['undecoded'] ?? false) && isset($noise[$line['font'] ?? 0])) {
                $continued = $glued && ($continued ?? true);

                continue;
            }

            if ($glued && $continued === true && ! $this->startsWithSpace($line['text'])) {
                // The words on either side do not touch.
                $line['text'] = ' ' . $line['text'];
            } elseif ($glued && $continued === false) {
                unset($line['glued']);
            }

            $continued = null;
            $kept[] = $line;
        }

        return $kept;
    }

    /**
     * @param array<int, Segment> $lines
     */
    private function sortAndBuildElements(array $lines, Section $section): void
    {
        usort($lines, function ($a, $b) {
            $yDiff = $b['y'] - $a['y'];

            if (abs($yDiff) > 2) {
                return $yDiff > 0 ? 1 : -1;
            }

            return $a['x'] <=> $b['x'];
        });

        $groups = $this->groupLinesByY($lines);
        $count = count($groups);
        $i = 0;
        // Lines up to here did not make a table; attempts made since.
        $rejected = 0;
        $attempts = 0;

        while ($i < $count) {
            $group = $groups[$i];
            $clusters = $this->clusterSegmentsByX($group);

            if ($i >= $rejected) {
                $attempts = 0;
            }

            // Another first row may still make a table of the same lines,
            // but trying them all would read a long page once per line.
            if (count($clusters) >= 3 && $attempts < self::MAX_TABLE_ATTEMPTS
                && ($this->looksLikeTableClusters($clusters)
                    || ($i + 1 < $count && $this->isHeaderOf($clusters, $this->clusterSegmentsByX($groups[$i + 1]))))) {
                [$table, $nextI] = $this->collectTableFromGroups($groups, $i, $count);

                if ($table !== false) {
                    if ($table !== null) {
                        $section->addElement($table);
                    } else {
                        foreach (array_slice($groups, $i, $nextI - $i) as $entry) {
                            $this->addTextGroupAsParagraph($entry, $section);
                        }
                    }

                    $i = $nextI;

                    continue;
                }

                $rejected = max($rejected, $nextI);
                $attempts++;
            }

            $this->addTextGroupAsParagraph($group, $section);
            $i++;
        }
    }

    /** First rows tried for the same lines before they are taken for text. */
    private const MAX_TABLE_ATTEMPTS = 20;

    /**
     * @param array<int, Segment> $group
     */
    private function addTextGroupAsParagraph(array $group, Section $section): void
    {
        $group = $this->orderAndSpaceSegments($group);

        /** @var array<int, array{0: string, 1: ?TextStyle}> $runs */
        $runs = [];
        /** @var array<int, Segment> $buffer */
        $buffer = [];
        $bufferStyle = null;

        $flushBuffer = function () use (&$buffer, &$bufferStyle, &$runs): void {
            if ($buffer === []) {
                return;
            }

            // Not trimmed: the space that separates this run from its
            // neighbours lives at one of its ends.
            $text = $this->joinSegmentsGeometrically($buffer, false);

            if ($text !== '') {
                $runs[] = [$text, $bufferStyle];
            }

            $buffer = [];
        };

        foreach ($group as $seg) {
            if ($seg['text'] === '') {
                continue;
            }

            $style = $this->buildSegmentStyle($seg);

            if ($buffer !== [] && ! $this->textStylesEquivalent($bufferStyle, $style)) {
                $flushBuffer();
            }

            $buffer[] = $seg;
            $bufferStyle = $style;
        }

        $flushBuffer();

        $runs = $this->normalizeRunSpacing($runs);

        if ($runs === []) {
            return;
        }

        if (count($runs) === 1 && $runs[0][1] === null) {
            $section->addText($runs[0][0]);

            return;
        }

        $paragraph = new Paragraph();

        foreach ($runs as [$text, $style]) {
            $paragraph->addRun(new TextRun($text, $style));
        }

        $section->addElement($paragraph);
    }

    /**
     * Trims the paragraph as a whole while keeping exactly one space where
     * two runs meet: "Some " + "bold" + ", " must not become "Somebold,".
     *
     * @param  array<int, array{0: string, 1: ?TextStyle}> $runs
     * @return list<array{0: string, 1: ?TextStyle}>
     */
    private function normalizeRunSpacing(array $runs): array
    {
        $normalized = [];
        $spaceBefore = false;

        foreach ($runs as [$text, $style]) {
            $core = trim($text);

            if ($core === '') {
                $spaceBefore = $spaceBefore || $text !== '';

                continue;
            }

            if ($normalized !== [] && ($spaceBefore || preg_match('/^\s/u', $text) === 1)) {
                $core = ' ' . $core;
            }

            $normalized[] = [$core, $style];
            $spaceBefore = preg_match('/\s$/u', $text) === 1;
        }

        return $normalized;
    }

    /**
     * @param Segment $seg
     */
    private function buildSegmentStyle(array $seg): ?TextStyle
    {
        $meta = isset($seg['font']) ? $this->fontMetadata($seg['font']) : null;
        $fontSize = (float) ($seg['fontSize'] ?? 12.0);
        $highlight = $seg['highlight'] ?? null;
        $bold = $meta['bold'] ?? false;
        $italic = $meta['italic'] ?? false;
        $family = $meta['family'] ?? 'Helvetica';

        $isDefault = abs($fontSize - 12.0) < 0.05
            && ! $bold
            && ! $italic
            && $highlight === null
            && ($family === 'Helvetica' || $family === '');

        if ($isDefault) {
            return null;
        }

        $style = TextStyle::make();

        if (abs($fontSize - 12.0) >= 0.05) {
            $style->setFontSize($fontSize);
        }

        if ($bold) {
            $style->setBold();
        }

        if ($italic) {
            $style->setItalic();
        }

        if ($family !== '' && $family !== 'Helvetica') {
            $style->setFontFamily($family);
        }

        if ($highlight !== null) {
            $style->setHighlight($highlight);
        }

        return $style;
    }

    private function textStylesEquivalent(?TextStyle $a, ?TextStyle $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        return $a->getHighlight() === $b->getHighlight()
            && abs($a->getFontSize() - $b->getFontSize()) < 0.05
            && $a->isBold() === $b->isBold()
            && $a->isItalic() === $b->isItalic()
            && $a->getFontFamily() === $b->getFontFamily();
    }

    /**
     * Horizontal scale factor from the current transformation matrix.
     *
     * @param array{a: float, b: float, c: float, d: float, e: float, f: float} $ctm
     */
    private function ctmHorizontalScale(array $ctm): float
    {
        return sqrt(($ctm['a'] * $ctm['a']) + ($ctm['b'] * $ctm['b']));
    }

    /**
     * Joins positioned text segments in reading order.
     *
     * Word PDFs encode inter-word spaces as literal space characters inside
     * Tj/TJ strings (e.g. "(s )", "(et )"). Those must be preserved — never
     * trimmed per segment. Segments are concatenated as-is; geometry is not
     * used to invent spaces.
     *
     * @param array<int, Segment> $segments
     */
    private function joinSegmentsGeometrically(array $segments, bool $trim = true): string
    {
        if ($segments === []) {
            return '';
        }

        $result = '';

        foreach ($this->orderAndSpaceSegments($segments) as $seg) {
            $result .= $seg['text'];
        }

        $result = preg_replace('/\s{2,}/u', ' ', $result) ?? $result;

        return $trim ? trim($result) : $result;
    }

    /**
     * Sorts the segments of one line from left to right and gives back to
     * each the space that separates it from the previous one when neither
     * carries it as a character: cells of a table row, words positioned
     * one by one, a bullet and its item.
     *
     * @param  array<int, Segment> $segments
     * @return list<Segment>
     */
    private function orderAndSpaceSegments(array $segments): array
    {
        usort($segments, fn ($a, $b) => $a['x'] <=> $b['x']);

        $spaced = [];
        $previous = null;

        foreach ($segments as $segment) {
            if ($previous !== null && $this->gapImpliesSpace($previous, $segment)) {
                $segment['text'] = ' ' . $segment['text'];
            }

            $spaced[] = $segment;
            $previous = $segment;
        }

        return $spaced;
    }

    /**
     * @param Segment $previous
     * @param Segment $next
     */
    private function gapImpliesSpace(array $previous, array $next): bool
    {
        if ($previous['text'] === '' || $next['text'] === ''
            || $this->endsWithSpace($previous['text']) || $this->startsWithSpace($next['text'])) {
            return false;
        }

        $fontSize = max(1.0, $previous['fontSize'] ?? 12.0);

        if (isset($previous['xEnd'])) {
            $gap = self::WORD_GAP_EM + max($previous['tracking'] ?? 0.0, $next['tracking'] ?? 0.0);

            return $next['x'] - $previous['xEnd'] > $gap * $fontSize;
        }

        // Glyph widths unknown: only a distance that no run of that many
        // glyphs could cover is taken for a gap.
        return $next['x'] - $previous['x'] > 1.2 * $fontSize * mb_strlen($previous['text'], 'UTF-8');
    }

    /**
     * @param array<int, Segment> $cluster
     */
    private function clusterPlainText(array $cluster): string
    {
        return $this->joinSegmentsGeometrically($cluster);
    }

    /* =============================================================
     | Table Detection
     |============================================================= */

    /**
     * Groups segments on the same Y-line into X-position clusters.
     * Segments separated by more than $gap points start a new column.
     *
     * @param array<int, Segment> $segments
     * @return array<int, array<int, Segment>>
     */
    private function clusterSegmentsByX(array $segments, float $gap = 65.0): array
    {
        if (empty($segments)) {
            return [];
        }

        $sorted = $segments;
        usort($sorted, fn ($a, $b) => $a['x'] <=> $b['x']);

        $clusters = [];
        $last = -1;

        foreach ($sorted as $i => $segment) {
            // A glued segment continues the previous one (font change in
            // the middle of a run): it never opens a column.
            if ($i === 0 || (! ($segment['glued'] ?? false) && $segment['x'] - $sorted[$i - 1]['x'] > $gap)) {
                $last++;
            }

            $clusters[$last][] = $segment;
        }

        return $clusters;
    }

    /**
     * Validates that clusters form a plausible table row.
     *
     * @param array<int, array<int, Segment>> $clusters
     */
    private function looksLikeTableClusters(array $clusters): bool
    {
        if (count($clusters) < 3) {
            return false;
        }

        if ($this->clustersLookLikeProseFragments($clusters) || $this->looksLikeTocRow($clusters)) {
            return false;
        }

        $xPositions = array_map(fn ($c) => $c[0]['x'], $clusters);
        sort($xPositions);

        for ($i = 1, $n = count($xPositions); $i < $n; $i++) {
            if ($xPositions[$i] - $xPositions[$i - 1] > 300) {
                return false;
            }
        }

        $cellTexts = array_map(
            fn ($c) => $this->clusterPlainText($c),
            $clusters,
        );

        $shortLabels = array_filter($cellTexts, fn ($t) => $t !== '' && mb_strlen($t) <= 20);

        return count($shortLabels) >= (int) ceil(count($cellTexts) * 0.6);
    }

    /**
     * @param array<int, array<int, Segment>> $clusters
     */
    private function clustersLookLikeProseFragments(array $clusters): bool
    {
        $texts = array_map(
            fn ($c) => $this->clusterPlainText($c),
            $clusters,
        );

        for ($i = 0, $n = count($texts) - 1; $i < $n; $i++) {
            if ($texts[$i] === '' || $texts[$i + 1] === '') {
                continue;
            }

            $lastChar = mb_substr($texts[$i], -1);
            $firstChar = mb_substr($texts[$i + 1], 0, 1);

            if (preg_match('/\p{Ll}/u', $lastChar) && preg_match('/\p{Ll}/u', $firstChar)) {
                return true;
            }
        }

        $shortFragments = array_filter(
            $texts,
            fn ($t) => $t !== '' && mb_strlen($t) <= 4 && preg_match('/\p{L}/u', $t) === 1,
        );

        if (count($shortFragments) >= 2) {
            return true;
        }

        $joined = implode(' ', $texts);

        if (preg_match('/[.!?;:]/u', $joined) && preg_match('/\s+\p{L}{4,}\s+/u', $joined) === 1) {
            return true;
        }

        $wordCount = preg_match_all('/\p{L}{3,}/u', $joined);

        return $wordCount >= 6 && count($clusters) <= 4;
    }

    /**
     * A line with dot leaders. Page numbers alone do not make a table of
     * contents: a year, an amount or a quantity ends a table row the same
     * way ({@see areTocEntries()}).
     *
     * @param array<int, array<int, Segment>> $clusters
     */
    private function looksLikeTocRow(array $clusters): bool
    {
        $full = implode(' ', array_map(
            fn ($c) => $this->clusterPlainText($c),
            $clusters,
        ));

        return preg_match('/\.{3,}/', $full) === 1;
    }

    /**
     * Whether rows such as `1.2 | Title | 15` are the entries of a table of
     * contents: each ends with a page number, page numbers never go back,
     * and there is no other figure between the entry number and the page.
     *
     * @param string[][] $rows
     */
    private function areTocEntries(array $rows): bool
    {
        $previousPage = 0;

        foreach ($rows as $row) {
            $page = trim((string) array_pop($row));

            if (preg_match('/^\d{1,5}$/', $page) !== 1 || (int) $page < $previousPage) {
                return false;
            }

            $previousPage = (int) $page;

            foreach (array_slice($row, 1) as $cell) {
                if ($this->isNumericCell($cell)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function isNumericCell(string $text): bool
    {
        return preg_match('/^[\d.,€$£%\s+\-]+$/u', $text) === 1 && preg_match('/\d/', $text) === 1;
    }

    /**
     * Whether a row of very short labels — `Item | Q3 | Q4` — which on its
     * own could be anything, stands right above a table row in the same
     * columns, one of them at least holding a figure the label is not.
     *
     * @param array<int, array<int, Segment>> $clusters
     * @param array<int, array<int, Segment>> $next
     */
    private function isHeaderOf(array $clusters, array $next): bool
    {
        if (count($clusters) !== count($next)
            || $this->looksLikeTocRow($clusters)
            || ! $this->looksLikeTableClusters($next)) {
            return false;
        }

        $hasFigures = false;

        foreach ($clusters as $column => $cluster) {
            if (abs($cluster[0]['x'] - $next[$column][0]['x']) >= 15.0) {
                return false;
            }

            $hasFigures = $hasFigures || ($column > 0
                && $this->isNumericCell($this->clusterPlainText($next[$column]))
                && ! $this->isNumericCell($this->clusterPlainText($cluster)));
        }

        return $hasFigures;
    }

    /**
     * @param string[][] $rows
     */
    private function isPlausibleTableData(array $rows): bool
    {
        if (count($rows) < 2) {
            return false;
        }

        $numCols = count($rows[0]);
        $numericOrShort = 0;
        $total = 0;

        foreach ($rows as $row) {
            if (count($row) !== $numCols) {
                return false;
            }

            foreach ($row as $cell) {
                $cell = trim($cell);

                if ($cell === '') {
                    continue;
                }

                $total++;

                if (preg_match('/^[\d.,€$£%\s+\-]+$/u', $cell) === 1 || mb_strlen($cell) <= 18) {
                    $numericOrShort++;
                }
            }
        }

        if ($total > 0 && ($numericOrShort / $total) >= 0.45) {
            return true;
        }

        foreach ($rows[0] as $header) {
            $header = trim($header);

            if ($header === '') {
                continue;
            }

            if (mb_strlen($header) > 28 || preg_match('/[.!?;:]/u', $header) === 1) {
                return false;
            }
        }

        return count($rows) >= 3;
    }

    /**
     * Starting from $startIndex, collects consecutive Y-groups that
     * belong to the same table and builds a Table element.
     *
     * Uses two heuristics:
     *  - Column matching: segments must align with the table's column X-positions
     *  - Row gap: Y-distance >= 15pt means a new logical row;
     *    smaller gaps are merged (multi-line cell content)
     *
     * @param array<int, array<int, Segment>> $groups
     * @return array{0: Table|false|null, 1: int} [table, null when these lines are a table of
     *                                            contents, false when they are neither; index of
     *                                            the first group after them]
     */
    private function collectTableFromGroups(array $groups, int $startIndex, int $totalGroups): array
    {
        $firstGroup = $groups[$startIndex];
        $clusters = $this->clusterSegmentsByX($firstGroup);
        $colPositions = array_map(fn ($c) => $c[0]['x'], $clusters);
        sort($colPositions);
        $numCols = count($colPositions);

        $tableRowCells = [];
        $currentRow = $this->assignSegmentsToColumns($firstGroup, $colPositions);
        $prevAvgY = array_sum(array_column($firstGroup, 'y')) / count($firstGroup);

        $i = $startIndex + 1;

        while ($i < $totalGroups) {
            $group = $groups[$i];
            $avgY = array_sum(array_column($group, 'y')) / count($group);
            $yGap = $prevAvgY - $avgY;

            $groupClusters = $this->clusterSegmentsByX($group);
            $groupXPositions = array_map(fn ($c) => $c[0]['x'], $groupClusters);
            $numGroupClusters = count($groupXPositions);

            $matchCount = $this->countColumnMatches($groupXPositions, $colPositions);

            $minRequired = max(2, (int) ceil($numGroupClusters * 0.8));

            if ($matchCount < $minRequired || $numGroupClusters === 1) {
                break;
            }

            $assigned = $this->assignSegmentsToColumns($group, $colPositions);

            if ($yGap >= 15.0) {
                $tableRowCells[] = $currentRow;
                $currentRow = $assigned;
            } else {
                for ($c = 0; $c < $numCols; $c++) {
                    if ($assigned[$c] !== '') {
                        $currentRow[$c] = $currentRow[$c] !== ''
                            ? $currentRow[$c] . ' ' . $assigned[$c]
                            : $assigned[$c];
                    }
                }
            }

            $prevAvgY = $avgY;
            $i++;
        }

        $tableRowCells[] = $currentRow;

        if (count($tableRowCells) < 2 || ! $this->isPlausibleTableData($tableRowCells)) {
            return [false, $i];
        }

        if ($this->areTocEntries($tableRowCells)) {
            return [null, $i];
        }

        $table = new Table();
        $isFirst = true;

        foreach ($tableRowCells as $cells) {
            $row = new TableRow();

            if ($isFirst) {
                $row->setHeader();
            }

            foreach ($cells as $cellText) {
                $cell = new TableCell();
                $cell->addElement(
                    (new Paragraph())->addRun(new TextRun(trim($cellText)))
                );
                $row->addCell($cell);
            }

            $table->addRow($row);
            $isFirst = false;
        }

        return [$table, $i];
    }

    /**
     * Counts how many of $groupXPositions align with $colPositions (within 15pt tolerance).
     *
     * @param float[] $groupXPositions
     * @param float[] $colPositions
     */
    private function countColumnMatches(array $groupXPositions, array $colPositions, float $tolerance = 15.0): int
    {
        $matches = 0;

        foreach ($groupXPositions as $gx) {
            foreach ($colPositions as $cx) {
                if (abs($gx - $cx) < $tolerance) {
                    $matches++;

                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * Maps each segment to the nearest column position.
     *
     * @param array<int, Segment> $segments
     * @param float[] $colPositions
     * @return string[]
     */
    private function assignSegmentsToColumns(array $segments, array $colPositions): array
    {
        $numCols = count($colPositions);
        /** @var array<int, array<int, Segment>> $columnSegments */
        $columnSegments = array_fill(0, $numCols, []);

        usort($segments, fn ($a, $b) => $a['x'] <=> $b['x']);
        $bestCol = null;

        foreach ($segments as $seg) {
            // A glued segment stays in the column of the run it continues.
            if ($bestCol === null || ! ($seg['glued'] ?? false)) {
                $bestCol = 0;
                $bestDist = PHP_FLOAT_MAX;

                for ($c = 0; $c < $numCols; $c++) {
                    $dist = abs($seg['x'] - $colPositions[$c]);

                    if ($dist < $bestDist) {
                        $bestDist = $dist;
                        $bestCol = $c;
                    }
                }
            }

            $columnSegments[$bestCol][] = $seg;
        }

        $cells = [];

        for ($c = 0; $c < $numCols; $c++) {
            $cells[] = $this->joinSegmentsGeometrically($columnSegments[$c]);
        }

        return $cells;
    }

    /* =============================================================
     | Y-line Grouping
     |============================================================= */

    /**
     * @param array<int, Segment> $lines
     * @return array<int, array<int, Segment>>
     */
    private function groupLinesByY(array $lines): array
    {
        if (empty($lines)) {
            return [];
        }

        $groups = [];
        $currentGroup = [$lines[0]];
        $lastY = $lines[0]['y'];

        for ($i = 1, $count = count($lines); $i < $count; $i++) {
            if (abs($lines[$i]['y'] - $lastY) < self::SAME_LINE_TOLERANCE) {
                $currentGroup[] = $lines[$i];
            } else {
                $groups[] = $currentGroup;
                $currentGroup = [$lines[$i]];
                $lastY = $lines[$i]['y'];
            }
        }

        $groups[] = $currentGroup;

        return $groups;
    }

    /** Different signs, in a text made of nothing else, that make it noise. */
    private const MIN_NOISE_SIGNS = 6;

    /**
     * Whether a run of character codes nobody could decode is noise rather
     * than text that happens to be written with its own codes. Only meant
     * for such codes: correctly decoded text may well be short or made of
     * figures and signs ({@see withoutUndecodedNoise()}).
     *
     * It takes a code that no character of a text has — a control code, as
     * glyph numbers start from 1 and damaged data has them everywhere, or a
     * code point without a meaning — or a jumble of many different signs
     * and nothing else. Figures, bullets and a few operators prove nothing.
     * Past that, sequences of 2+ letters or digits tell text from
     * noise: a few ligatures or symbols with codes below 0x20, as TeX fonts
     * have, do not make the words around them unreadable.
     */
    private function isGarbageText(string $text): bool
    {
        // The spaces between words are neither a sign of noise nor of text.
        $text = preg_replace('/\s+/u', '', $text) ?? $text;
        $totalChars = mb_strlen($text, 'UTF-8');

        if ($totalChars < 5) {
            return false;
        }

        // What tells noise from signs: codes that are no character at all,
        // or a jumble of signs without a single letter or figure. Bullets,
        // rules and operators use only a few.
        if (preg_match('/[\p{Cc}\p{Co}\p{Cn}]/u', $text) !== 1
            && (preg_match('/[\p{L}\p{N}]/u', $text) === 1
                || count(array_unique(mb_str_split($text, 1, 'UTF-8'))) < self::MIN_NOISE_SIGNS)) {
            return false;
        }

        $readableChars = 0;

        // \p{L} et non [a-zA-Z] : sinon toute écriture non latine —
        // cyrillique, grec, arabe, hébreu, japonais, thaï… — compte pour
        // zéro et la page entière part à la poubelle. mb_strlen et non
        // strlen : $totalChars est en caractères, pas en octets.
        if (preg_match_all('/\p{L}{2,}/u', $text, $words)) {
            foreach ($words[0] as $w) {
                $readableChars += mb_strlen($w, 'UTF-8');
            }
        }

        if (preg_match_all('/\p{N}{2,}/u', $text, $nums)) {
            foreach ($nums[0] as $n) {
                $readableChars += mb_strlen($n, 'UTF-8');
            }
        }

        return ($readableChars / max(1, $totalChars)) < 0.15;
    }

    /* =============================================================
     | String Decoding
     |============================================================= */

    /**
     * Converts the bytes of a string to UTF-8 when the font gives no
     * ToUnicode CMap to go by.
     */
    private function decodeTextBytes(string $str, bool $trim = true): string
    {
        if (str_starts_with($str, "\xFE\xFF")) {
            $decoded = mb_convert_encoding(substr($str, 2), 'UTF-8', 'UTF-16BE');

            return $trim ? trim($decoded) : $decoded;
        }

        if ($this->looksLikeUtf16BE($str)) {
            $decoded = mb_convert_encoding($str, 'UTF-8', 'UTF-16BE');

            return $trim ? trim($decoded) : $decoded;
        }

        if (! mb_check_encoding($str, 'UTF-8') && preg_match('/[\x80-\xFF]/', $str)) {
            // WinAnsiEncoding, pas Latin-1 : c'est l'encodage des polices
            // Type 1 simples (et celui que PdfEngine écrit). En ISO-8859-1
            // la plage 0x80–0x9F est constituée de contrôles C1, ce qui
            // détruit — ' " € • … œ Ž ™ et les 19 autres caractères.
            $str = mb_convert_encoding($str, 'UTF-8', 'Windows-1252');
        }

        return $trim ? trim($str) : $str;
    }

    /**
     * Détecte UTF-16BE sans BOM : alternance régulière d'octets nuls
     * et de caractères imprimables, typique des polices CID.
     */
    private function looksLikeUtf16BE(string $str): bool
    {
        $len = strlen($str);

        if ($len < 4 || $len % 2 !== 0) {
            return false;
        }

        // Le début suffit à reconnaître l'alternance, et un contenu de
        // plusieurs mégaoctets n'a pas à être éclaté octet par octet.
        $len = min($len, 4096);
        $highBytes = [];
        $lowBytes  = [];

        for ($i = 0; $i < $len; $i += 2) {
            $highBytes[] = $str[$i];
            $lowBytes[]  = $str[$i + 1];
        }

        $units = count($highBytes);

        // Un texte UTF-16BE d'une seule écriture répète le même octet de
        // poids fort : 0x00 en ASCII, mais aussi 0x04 en cyrillique, 0x03
        // en grec, 0x05 en hébreu, 0x06 en arabe, 0x0E en thaï. Ne tester
        // que 0x00 revenait à ne reconnaître que le latin.
        $counts = array_count_values(array_map('ord', $highBytes));
        arsort($counts);
        $dominant = (int) array_key_first($counts);

        if ($counts[$dominant] < $units * 0.7) {
            return false;
        }

        // Les octets de poids faible d'un vrai texte varient. Sans ce
        // garde-fou, une suite d'octets répétés serait prise pour de
        // l'UTF-16 alors que c'est du simple octet.
        if (count(array_unique($lowBytes)) < min(3, $units)) {
            return false;
        }

        // Le plan multilingue de base au-delà de 0x0FFF est occupé par les
        // écritures indiennes, le CJK, etc. — un octet de poids fort élevé
        // et constant est bien plus probablement du texte simple octet
        // dont les lettres se ressemblent que de l'UTF-16.
        return $dominant <= 0x0F;
    }

    /**
     * Détecte et corrige le motif CID : "D e v i s   N °" → "Devis N°"
     *
     * Every character is a word of its own: letters separated by single
     * spaces, with wider spaces between the words if there are several.
     * Anything else keeps its spaces — "Q & A", "3 x 2" or "1 2 3" say what
     * they mean, and three numbers must not become one.
     */
    private function collapseCidSpacing(string $text): string
    {
        if (preg_match('/^\s*+\S(?:\s++\S){2,}+\s*+$/u', $text) !== 1) {
            return $text;
        }

        $hasWordGaps = preg_match('/\p{L}\s\p{L}/u', $text) === 1 && preg_match('/\S\s{2,}\S/u', $text) === 1;

        if (! $hasWordGaps && preg_match('/[^\p{L}\s]/u', $text) === 1) {
            return $text;
        }

        $result = preg_replace('/(\S) (?=\S)/u', '$1', $text) ?? $text;

        return preg_replace('/\s{2,}/u', ' ', $result) ?? $result;
    }
}
