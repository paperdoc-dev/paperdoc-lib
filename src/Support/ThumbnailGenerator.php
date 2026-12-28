<?php

declare(strict_types=1);

namespace Paperdoc\Support;

use Paperdoc\Document\Image;
use Paperdoc\Enum\Format;
use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Ocr\ProcessPool;
use Paperdoc\Support\Ole2\Ole2Reader;

/**
 * Generates thumbnail previews from documents and files.
 *
 * Pipeline (per format):
 *   1. Image (jpg, png, gif, webp, bmp) → GD resize; tiff → Imagick
 *   2. PDF → Imagick → Ghostscript → native text/image + GD (real rendering first for correct fonts)
 *   3. OOXML (docx, xlsx, pptx) → LibreOffice → embedded thumbnail → GD content render
 *   4. CSV/TSV → LibreOffice → native grid preview (GD)
 *   5. Other Office → LibreOffice headless → PDF → step 2
 */
final class ThumbnailGenerator
{
    public const DEFAULT_WIDTH = 300;
    public const DEFAULT_HEIGHT = 300;
    public const DEFAULT_QUALITY = 85;

    /** Seconds a converter is given. LibreOffice needs 10 to 20 for a short document. */
    public const DEFAULT_TIMEOUT = 120;

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'tif'];

    private const OOXML_EXTENSIONS = ['docx', 'xlsx', 'pptx'];

    /**
     * Import filter LibreOffice is told to use for each extension. Left to
     * itself it looks at the content, and opens as a web page, with all that
     * a page can refer to, whatever starts like HTML.
     */
    private const LIBREOFFICE_FILTERS = [
        'doc' => 'MS Word 97',
        'docx' => 'MS Word 2007 XML',
        'xls' => 'MS Excel 97',
        'xlsx' => 'Calc MS Excel 2007 XML',
        'ppt' => 'MS PowerPoint 97',
        'pptx' => 'Impress MS PowerPoint 2007 XML',
        'odt' => 'writer8',
        'ods' => 'calc8',
        'odp' => 'impress8',
        'odg' => 'draw8',
        'rtf' => 'Rich Text Format',
        'txt' => 'Text',
        // Not "HTML", its web layout: the first paragraph is missing from the PDF.
        'html' => 'HTML (StarWriter)',
        'htm' => 'HTML (StarWriter)',
        'csv' => 'Text - txt - csv (StarCalc)',
        'tsv' => 'Text - txt - csv (StarCalc)',
        'md' => 'Text',
        'markdown' => 'Text',
    ];

    /** For the .doc files of Word 6 and 95, which the filter of Word 97 does not read. */
    private const LIBREOFFICE_WORD_95_FILTER = 'MS WinWord 6.0';

    /** Largest .doc file read to know which one it is: more than files of that time take. */
    private const WORD_95_MAX_BYTES = 33_554_432;

    /** Character sets of the CSV import of LibreOffice, by their number. */
    private const LIBREOFFICE_CHARSETS = [
        'UTF-8' => 76,
        'UTF-16LE' => 65535,
        'UTF-16BE' => 65535,
        'Windows-1252' => 1,
    ];

    /**
     * Settings of the LibreOffice profile a document is converted with.
     *
     * A document can refer to an image, a style sheet or another document
     * by its URL, and LibreOffice fetches it while it converts: a request
     * sent from the server to a host the author of the file chose. There is
     * no switch for the network, so everything is sent to a proxy that does
     * not exist (port 9 of the loopback interface).
     *
     * References to the files of the server are another matter. Links are
     * refused, but several ways to refer to an image ignore that setting:
     * {@see libreOfficeSource()} takes them out of the document. The import
     * of SVG is disabled for the same reason: a picture in that format can
     * include a file by its path, whatever the document it is embedded in.
     */
    private const LIBREOFFICE_SETTINGS = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <oor:items xmlns:oor="http://openoffice.org/2001/registry">
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetProxyType" oor:op="fuse"><value>2</value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetNoProxy" oor:op="fuse"><value></value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetHTTPProxyName" oor:op="fuse"><value>127.0.0.1</value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetHTTPProxyPort" oor:op="fuse"><value>9</value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetHTTPSProxyName" oor:op="fuse"><value>127.0.0.1</value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetHTTPSProxyPort" oor:op="fuse"><value>9</value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetFTPProxyName" oor:op="fuse"><value>127.0.0.1</value></prop></item>
        <item oor:path="/org.openoffice.Inet/Settings"><prop oor:name="ooInetFTPProxyPort" oor:op="fuse"><value>9</value></prop></item>
        <item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="BlockUntrustedRefererLinks" oor:op="fuse"><value>true</value></prop></item>
        <item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="DisableMacrosExecution" oor:op="fuse"><value>true</value></prop></item>
        <item oor:path="/org.openoffice.TypeDetection.GraphicFilter/Filters/org.openoffice.TypeDetection.GraphicFilter:Filter['svg_Import']"><prop oor:name="FormatName" oor:op="fuse"><value>none</value></prop></item>
        </oor:items>
        XML;

    /**
     * How much of a package is checked before it is converted, all parts
     * together: relationships are loaded as a DOM, the parts of an
     * OpenDocument file are gone through as a stream.
     */
    private const OOXML_MAX_CHECKED_BYTES = 16_777_216;
    private const ODF_MAX_CHECKED_BYTES = 67_108_864;

    /** Attributes of a tag: the richest styles have less than a hundred. */
    private const ODF_MAX_ATTRIBUTES = 512;

    /** Largest HTML page converted, in bytes and in tags: nothing stops a conversion that takes too long. */
    private const HTML_MAX_BYTES = 33_554_432;
    private const HTML_MAX_TAGS = 500_000;

    /** Beginning kept of a style sheet, and of an attribute other than an image. */
    private const HTML_MAX_STYLE_BYTES = 1_048_576;
    private const HTML_MAX_ATTRIBUTE_BYTES = 65_536;

    /** Elements of HTML that refer to something, or that LibreOffice reads in its own way. */
    private const HTML_REMOVED_ELEMENTS = ['applet', 'base', 'frame', 'link', 'meta', 'object'];

    /** Elements of HTML whose content is not part of the text. */
    private const HTML_HIDDEN_ELEMENTS = ['iframe', 'script', 'style', 'template'];

    /** Attributes of HTML that only say what an element looks like. */
    private const HTML_KEPT_ATTRIBUTES = [
        'align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'checked', 'class', 'clear', 'color',
        'cols', 'colspan', 'dir', 'face', 'height', 'hspace', 'id', 'lang', 'link', 'noshade', 'nowrap', 'rows',
        'rowspan', 'rules', 'size', 'span', 'start', 'style', 'text', 'type', 'valign', 'value', 'vlink', 'vspace',
        'width',
    ];

    private const PREVIEW_HEADER_HEIGHT = 24;
    private const PREVIEW_PADDING = 16;
    private const PREVIEW_MAX_W = 400;
    private const PREVIEW_MAX_H = 500;

    /**
     * Text looked at for a preview, in bytes: the 31 lines of 61 characters
     * it has room for, of four bytes at most.
     */
    private const PREVIEW_MAX_TEXT_BYTES = 8192;

    /** Paragraphs looked at for a preview: about 25 fill it. */
    private const PREVIEW_MAX_PARAGRAPHS = 40;

    /** Paragraphs and runs gone through to find them, empty ones included. */
    private const PREVIEW_MAX_ELEMENTS = 20_000;

    private const GRID_CELL_W = 60;
    private const GRID_CELL_H = 18;
    private const GRID_MAX_COLS = 8;
    private const GRID_MAX_ROWS = 20;
    private const GRID_CELL_CHARS = 8;

    /** Bytes looked at for them: some of the characters are not drawn. */
    private const GRID_CELL_BYTES = 256;

    /** How much of a CSV file is read: far more than the rows of a preview. */
    private const CSV_SAMPLE_BYTES = 262_144;

    private const PDF_MIN_JPEG_SIZE = 1000;
    private const PDF_MIN_PNG_SIZE = 500;
    private const PDF_MAX_TEXT_LENGTH = 2000;
    private const PDF_MIN_IMAGE_AREA = 40000;
    private const PDF_MIN_TEXT_CHARS = 30;

    /** How much of a stream is searched for text; a page is far below. */
    private const PDF_MAX_STREAM_BYTES = 4_194_304;

    /** How much is decoded and searched in a whole file. */
    private const PDF_MAX_SEARCHED_BYTES = 134_217_728;

    /** Strings gone through in a whole file, empty ones included. */
    private const PDF_MAX_TEXT_OPERANDS = 2_000_000;

    /**
     * Resolutions a page is rendered at: the first one, or the next when
     * the page is so large that the result could not be decoded.
     */
    private const PDF_RESOLUTIONS = [150, 36];

    /** Resolution at which the size of a page is asked beforehand. */
    private const PDF_PROBE_RESOLUTION = 5;

    /** Longest name an entry of a ZIP archive can have. */
    private const ZIP_MAX_NAME_BYTES = 65_535;

    private const OOXML_THUMB_MIN_BRIGHTNESS = 10;
    private const OOXML_THUMB_SAMPLES_PER_SIDE = 50;

    private const OOXML_THUMBNAIL_PATHS = [
        'docProps/thumbnail.jpeg',
        'docProps/thumbnail.jpg',
        'docProps/thumbnail.png',
    ];

    /**
     * What to draw instead of the characters the fonts of GD (ISO-8859-2)
     * do not have: the letters of Western European languages and the usual
     * typographic marks.
     */
    private const GD_SUBSTITUTES = [
        'À' => 'A', 'Ã' => 'A', 'Å' => 'A', 'Æ' => 'AE', 'È' => 'E', 'Ê' => 'E', 'Ì' => 'I', 'Ï' => 'I',
        'Ð' => 'D', 'Ñ' => 'N', 'Ò' => 'O', 'Õ' => 'O', 'Ø' => 'O', 'Œ' => 'OE', 'Ù' => 'U', 'Û' => 'U',
        'Ÿ' => 'Y', 'Þ' => 'Th', 'Ğ' => 'G', 'İ' => 'I',
        'à' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'è' => 'e', 'ê' => 'e', 'ì' => 'i', 'ï' => 'i',
        'ð' => 'd', 'ñ' => 'n', 'ò' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe', 'ù' => 'u', 'û' => 'u',
        'ÿ' => 'y', 'þ' => 'th', 'ğ' => 'g', 'ı' => 'i',
        '‘' => "'", '’' => "'", '‚' => ',', '“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"',
        '‹' => "'", '›' => "'", '‐' => '-', '‑' => '-', '–' => '-', '—' => '-', '−' => '-', '…' => '...',
        '•' => '*', '·' => '.', '€' => 'EUR', '©' => '(c)', '®' => '(r)', '™' => '(tm)',
        "\u{2009}" => ' ', "\u{202F}" => ' ',
    ];

    /** Where a shell looks for a program when it is given no PATH. */
    private const DEFAULT_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    private const OOXML_NS_WP = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const OOXML_NS_SS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const OOXML_NS_DML = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const OOXML_NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private static int $timeout = self::DEFAULT_TIMEOUT;

    /* =============================================================
     | Public API — from Image element
     |============================================================= */

    /**
     * Generate a thumbnail from an Image element.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    public static function generate(
        Image $image,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
    ): ?array {
        $sourceData = self::resolveImageData($image);

        return $sourceData !== null ? self::resize($sourceData, $maxWidth, $maxHeight, $quality) : null;
    }

    /**
     * Generate a thumbnail as a data URI (`data:image/…;base64,…`).
     */
    public static function generateDataUri(
        Image $image,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
    ): ?string {
        return self::toDataUri(self::generate($image, $maxWidth, $maxHeight, $quality));
    }

    /**
     * Generate a thumbnail as a raw base64 string (no data URI prefix).
     */
    public static function generateBase64(
        Image $image,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
    ): ?string {
        return self::toBase64(self::generate($image, $maxWidth, $maxHeight, $quality));
    }

    /* =============================================================
     | Public API — from file path
     |============================================================= */

    /**
     * Generate a thumbnail from any supported file.
     *
     * @param  int  $page  page of the document or frame of the TIFF, from 0;
     *                     ignored for the formats that have a single one
     * @param  Format|string|null  $format  format of the file, by its usual extension, when its name
     *                                      does not tell (an upload); by default the extension it has
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    public static function fromFile(
        string $filePath,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
        int $page = 0,
        Format|string|null $format = null,
    ): ?array {
        $format = $format instanceof Format ? $format->extension() : $format;
        $ext = strtolower(ltrim($format ?? pathinfo($filePath, PATHINFO_EXTENSION), '.'));

        if (in_array($ext, self::IMAGE_EXTENSIONS, true)) {
            return self::thumbnailFromImage($filePath, $page, $maxWidth, $maxHeight, $quality);
        }

        if (! file_exists($filePath) || ! is_file($filePath)) {
            return null;
        }

        if ($ext === 'pdf') {
            return self::thumbnailFromPdf($filePath, $page, $maxWidth, $maxHeight, $quality);
        }

        if (in_array($ext, self::OOXML_EXTENSIONS, true)) {
            return self::thumbnailViaLibreOffice($filePath, $ext, $page, $maxWidth, $maxHeight, $quality)
                ?? self::thumbnailFromOoxml($filePath, $ext, $maxWidth, $maxHeight, $quality);
        }

        if (in_array($ext, ['csv', 'tsv'], true)) {
            return self::thumbnailViaLibreOffice($filePath, $ext, $page, $maxWidth, $maxHeight, $quality)
                ?? self::renderCsvPreview($filePath, $ext, $maxWidth, $maxHeight, $quality);
        }

        if (isset(self::LIBREOFFICE_FILTERS[$ext])) {
            return self::thumbnailViaLibreOffice($filePath, $ext, $page, $maxWidth, $maxHeight, $quality);
        }

        return null;
    }

    /**
     * Generate a thumbnail as a data URI (`data:image/…;base64,…`).
     */
    public static function fromFileDataUri(
        string $filePath,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
        int $page = 0,
        Format|string|null $format = null,
    ): ?string {
        return self::toDataUri(self::fromFile($filePath, $maxWidth, $maxHeight, $quality, $page, $format));
    }

    /**
     * Generate a thumbnail as a raw base64 string (no data URI prefix).
     *
     * Useful for JSON APIs, storage, or when you build the img tag yourself.
     */
    public static function fromFileBase64(
        string $filePath,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
        int $page = 0,
        Format|string|null $format = null,
    ): ?string {
        return self::toBase64(self::fromFile($filePath, $maxWidth, $maxHeight, $quality, $page, $format));
    }

    /**
     * Sets how long LibreOffice and Ghostscript may each work on a file, in
     * seconds; 0 for no limit. One that takes longer is stopped, and the
     * thumbnail made without it when that is possible.
     *
     * Not followed by ImageMagick, which runs Ghostscript on its own, nor on
     * a host where PHP cannot supervise a process (proc_open() disabled).
     */
    public static function setTimeout(int $seconds): void
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException('The timeout of the converters cannot be negative.');
        }

        self::$timeout = $seconds;
    }

    /**
     * Check which rendering backends are available.
     *
     * @return array{gd: bool, zip: bool, imagick: bool, ghostscript: bool, libreoffice: bool}
     */
    public static function capabilities(): array
    {
        return [
            'gd' => extension_loaded('gd'),
            'zip' => class_exists(\ZipArchive::class),
            'imagick' => extension_loaded('imagick'),
            'ghostscript' => self::findBinary(['gs', 'ghostscript']) !== null,
            'libreoffice' => self::findBinary(['libreoffice', 'soffice']) !== null,
        ];
    }

    /* =============================================================
     | Resize (public utility)
     |============================================================= */

    /**
     * Resize raw image data while preserving aspect ratio.
     *
     * Null when the data is not an image that can be decoded, or when its
     * canvas does not fit in the memory left ({@see ImageSource::canDecode()}).
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    public static function resize(
        string $imageData,
        int $maxWidth = self::DEFAULT_WIDTH,
        int $maxHeight = self::DEFAULT_HEIGHT,
        int $quality = self::DEFAULT_QUALITY,
    ): ?array {
        // GD does not read TIFF, the usual container of scans.
        if (ImageSource::mimeType($imageData) === 'image/tiff') {
            return self::resizeTiff($imageData, 0, $maxWidth, $maxHeight, $quality);
        }

        $source = self::decodeImage($imageData);

        if ($source === null) {
            return null;
        }

        $origW = imagesx($source);
        $origH = imagesy($source);

        if ($origW <= $maxWidth && $origH <= $maxHeight) {
            return [
                'data' => $imageData,
                'mimeType' => self::detectMimeType($imageData),
                'width' => $origW,
                'height' => $origH,
            ];
        }

        [$newW, $newH] = self::fitDimensions($origW, $origH, $maxWidth, $maxHeight);

        $thumb = imagecreatetruecolor($newW, $newH);

        if ($thumb === false) {
            return null;
        }

        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagefill($thumb, 0, 0, self::gdColorAlpha($thumb, 0, 0, 0, 127));
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

        return self::gdToPng($thumb, $newW, $newH, $quality);
    }

    /* =============================================================
     | Strategy: Image files
     |============================================================= */

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function thumbnailFromImage(string $path, int $page, int $maxW, int $maxH, int $quality): ?array
    {
        $data = ImageSource::read($path);

        if ($data === null) {
            return null;
        }

        // The only image format whose frames are the pages of a document.
        return ImageSource::mimeType($data) === 'image/tiff'
            ? self::resizeTiff($data, $page, $maxW, $maxH, $quality)
            : self::resize($data, $maxW, $maxH, $quality);
    }

    /**
     * One frame of a TIFF, always converted to PNG: browsers do not display
     * TIFF, whatever its size.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function resizeTiff(string $data, int $page, int $maxW, int $maxH, int $quality): ?array
    {
        if (! extension_loaded('imagick')) {
            return null;
        }

        // Imagick can be told which decoder and which frame to use for a
        // file, not for a string.
        $tmpFile = @tempnam(sys_get_temp_dir(), 'paperdoc_thumb_');

        if ($tmpFile === false) {
            return null;
        }

        try {
            return @file_put_contents($tmpFile, $data) === strlen($data)
                ? self::renderWithImagick('tiff', $tmpFile, $page, $maxW, $maxH, $quality)
                : null;
        } finally {
            @unlink($tmpFile);
        }
    }

    /* =============================================================
     | Strategy: PDF (Imagick → Ghostscript → native)
     | Real rendering first for correct fonts and layout.
     |============================================================= */

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function thumbnailFromPdf(string $path, int $page, int $maxW, int $maxH, int $quality): ?array
    {
        $realPath = self::isPdf($path) ? realpath($path) : false;

        if ($realPath !== false) {
            $result = self::renderWithImagick('pdf', $realPath, $page, $maxW, $maxH, $quality)
                ?? self::renderWithGhostscript($realPath, $page, $maxW, $maxH, $quality);

            if ($result !== null) {
                return $result;
            }
        }

        if (extension_loaded('gd')) {
            return self::renderPdfNative($path, $page, $maxW, $maxH, $quality);
        }

        return null;
    }

    /**
     * Whether the file is what its extension says.
     *
     * Checked before an external program opens it, because both look at the
     * content and not at the name: ImageMagick would decode an SVG, which
     * can include any file of the server, and Ghostscript would run a
     * PostScript program. The header has to come first (the PDF parser asks
     * for the same): "%PDF-" is also a comment of PostScript, and fits in
     * one of SVG.
     */
    private static function isPdf(string $path): bool
    {
        return @file_get_contents($path, false, null, 0, 5) === '%PDF-';
    }

    /**
     * Pure-PHP PDF thumbnail: parse text first, fall back to large embedded images.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderPdfNative(string $path, int $page, int $maxW, int $maxH, int $quality): ?array
    {
        // The file is held in memory together with a copy of one of its streams.
        $content = self::readWithin($path, 3);

        if ($content === null || ! str_starts_with($content, '%PDF')) {
            return null;
        }

        $paragraphs = self::extractPdfParagraphs($content, $page);
        $totalChars = array_sum(array_map('mb_strlen', $paragraphs));

        if ($totalChars >= self::PDF_MIN_TEXT_CHARS) {
            $styled = [];

            foreach ($paragraphs as $p) {
                $styled[] = ['text' => $p, 'style' => 'body'];
            }

            return self::renderStyledPreview($styled, $maxW, $maxH, $quality, 'PDF');
        }

        return self::extractPdfEmbeddedImage($content, $maxW, $maxH, $quality);
    }

    /**
     * Scan PDF binary for a large embedded JPEG or PNG (skip small logos).
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function extractPdfEmbeddedImage(string $content, int $maxW, int $maxH, int $quality): ?array
    {
        $signatures = [
            ["\xFF\xD8\xFF", "\xFF\xD9", 2, self::PDF_MIN_JPEG_SIZE],
            ["\x89PNG\r\n\x1a\n", 'IEND', 8, self::PDF_MIN_PNG_SIZE],
        ];

        $bestResult = null;
        $bestArea = 0;

        foreach ($signatures as [$header, $footer, $footerExtra, $minSize]) {
            $offset = 0;

            while (($pos = strpos($content, $header, $offset)) !== false) {
                $end = strpos($content, $footer, $pos + strlen($header));

                if ($end === false) {
                    break;
                }

                $imgData = substr($content, $pos, $end - $pos + strlen($footer) + $footerExtra);
                $offset = min(strlen($content), $end + strlen($footer) + $footerExtra);

                if (strlen($imgData) < $minSize) {
                    continue;
                }

                $size = @getimagesizefromstring($imgData);

                if ($size === false) {
                    continue;
                }

                $area = $size[0] * $size[1];

                if ($area < self::PDF_MIN_IMAGE_AREA || ! ImageSource::canDecode($size[0], $size[1])) {
                    continue;
                }

                if ($area > $bestArea) {
                    $bestArea = $area;
                    $bestResult = $imgData;
                }
            }
        }

        return $bestResult !== null ? self::resize($bestResult, $maxW, $maxH, $quality) : null;
    }

    /**
     * Extract text paragraphs from a PDF for preview rendering.
     *
     * @return string[]
     */
    private static function extractPdfParagraphs(string $content, int $page): array
    {
        $text = self::extractPdfText($content, $page);

        if ($text === null) {
            return [];
        }

        return array_values(array_filter(
            preg_split('/\n{2,}/', $text) ?: [],
            static fn(string $p): bool => trim($p) !== '',
        ));
    }

    /**
     * Extract raw text from PDF streams (decompress + parse text operators).
     */
    private static function extractPdfText(string $content, int $page): ?string
    {
        $text = '';
        $textStreamIndex = 0;
        $budget = self::PDF_MAX_TEXT_OPERANDS;

        foreach (self::pdfStreams($content) as $stream) {
            $extracted = self::extractTextOperators($stream, $budget);

            if ($budget <= 0) {
                break;
            }

            if ($extracted === '') {
                continue;
            }

            if ($textStreamIndex >= $page && $textStreamIndex < $page + 5) {
                $text .= $extracted . "\n\n";
            }

            $textStreamIndex++;

            if ($textStreamIndex > $page && strlen($text) > self::PDF_MAX_TEXT_LENGTH) {
                break;
            }
        }

        if (trim($text) === '') {
            foreach (self::pdfTextBlocks($content) as $btBlock) {
                $text .= self::extractTextOperators($btBlock, $budget) . "\n";

                if ($budget <= 0 || strlen($text) > self::PDF_MAX_TEXT_LENGTH) {
                    break;
                }
            }
        }

        $trimmed = trim($text);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * The beginning of each stream of a PDF, decoded, one at a time.
     *
     * @return \Generator<int, string>
     */
    private static function pdfStreams(string $content): \Generator
    {
        $offset = 0;
        $limit = self::pdfStreamLimit();
        $budget = self::PDF_MAX_SEARCHED_BYTES;

        while ($budget > 0 && preg_match('/stream\r?\n/', $content, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $m[0][1] + strlen($m[0][0]);
            $end = strpos($content, 'endstream', $start);

            if ($end === false) {
                return;
            }

            yield self::decompressStream(substr($content, $start, min($end - $start, $limit)), $limit, $budget);

            $offset = $end + strlen('endstream');
        }
    }

    /**
     * What stands between BT and ET anywhere in a PDF, one block at a time:
     * a file whose streams are not delimited as they should be.
     *
     * @return \Generator<int, string>
     */
    private static function pdfTextBlocks(string $content): \Generator
    {
        $offset = 0;
        $limit = self::pdfStreamLimit();

        // Two searches: a single pattern goes through the rest of the file
        // again for each BT when there is no ET.
        while (preg_match('/\bBT\b/', $content, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $m[0][1] + strlen('BT');

            if (preg_match('/\bET\b/', $content, $m, PREG_OFFSET_CAPTURE, $start) !== 1) {
                return;
            }

            yield substr($content, $start, min($m[0][1] - $start, $limit));

            $offset = $m[0][1] + strlen('ET');
        }
    }

    /**
     * How much of a stream is held in memory: it is there several times,
     * stored, decoded and in pieces.
     */
    private static function pdfStreamLimit(): int
    {
        $available = Memory::available();

        return $available === null ? self::PDF_MAX_STREAM_BYTES : min(self::PDF_MAX_STREAM_BYTES, intdiv($available, 8));
    }

    /**
     * Parse PDF text operators (Tj, TJ, ') from a content stream, until
     * there is more text than a preview shows.
     *
     * @param  int  $budget  strings that may still be gone through
     */
    private static function extractTextOperators(string $stream, int &$budget): string
    {
        $text = '';
        $operators = [['Tj', '(', ')', ' '], ['TJ', '[', ']', ' '], ["'", '(', ')', "\n "]];

        foreach ($operators as [$operator, $open, $close, $separator]) {
            foreach (self::pdfOperands($stream, $open, $close, $operator, $budget) as $operand) {
                $strings = $open === '[' ? self::pdfOperands($operand, '(', ')', '', $budget) : [$operand];
                $hasString = false;

                foreach ($strings as $string) {
                    $hasString = true;
                    $text .= self::decodePdfString(substr($string, 0, self::PREVIEW_MAX_TEXT_BYTES));

                    if (strlen($text) >= self::PREVIEW_MAX_TEXT_BYTES) {
                        return trim($text);
                    }
                }

                $text .= $hasString ? $separator : '';
            }
        }

        return trim($text);
    }

    /**
     * What stands between two delimiters in front of an operator. The next
     * delimiters are looked for after the ones that were found, never in
     * between: the time taken does not depend on what the stream is made of.
     *
     * @param  int  $budget  operands that may still be gone through, whatever follows them
     * @return \Generator<int, string>
     */
    private static function pdfOperands(string $stream, string $open, string $close, string $operator, int &$budget): \Generator
    {
        $offset = 0;

        while ($budget > 0
            && ($start = strpos($stream, $open, $offset)) !== false
            && ($end = strpos($stream, $close, $start)) !== false) {
            $budget--;
            $offset = $end + 1;

            if (preg_match("/\\G\s*{$operator}/", $stream, $m, 0, $offset) === 1) {
                yield substr($stream, $start + 1, $end - $start - 1);
            }
        }
    }

    private static function decodePdfString(string $str): string
    {
        return str_replace(
            ['\\n', '\\r', '\\t', '\\(', '\\)', '\\\\'],
            ["\n", "\r", "\t", '(', ')', '\\'],
            $str,
        );
    }

    /**
     * The beginning of the decoded stream, or of the stream itself when it
     * is not compressed.
     *
     * Decoded piece by piece: gzuncompress() gives nothing of a stream that
     * is larger than the size it is allowed.
     *
     * @param  int  $budget  bytes that may still be decoded and searched
     */
    private static function decompressStream(string $data, int $limit, int &$budget): string
    {
        foreach ([ZLIB_ENCODING_DEFLATE, ZLIB_ENCODING_RAW] as $encoding) {
            $context = inflate_init($encoding);
            $decoded = '';

            for ($offset = 0; $context !== false && $offset < strlen($data); $offset += 1024) {
                $piece = @inflate_add($context, substr($data, $offset, 1024));

                if ($piece === false) {
                    break;
                }

                $decoded .= $piece;
                $budget -= strlen($piece);

                if (strlen($decoded) >= $limit || inflate_get_status($context) === ZLIB_STREAM_END) {
                    return $decoded;
                }
            }
        }

        $budget -= strlen($data);

        return $data;
    }

    /**
     * Render one page of a PDF, or one frame of a TIFF.
     *
     * @param  'pdf'|'tiff'  $format  the only decoder ImageMagick may use: it would
     *                                otherwise choose one from the content
     * @param  string  $path  absolute path
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderWithImagick(string $format, string $path, int $page, int $maxW, int $maxH, int $quality): ?array
    {
        if (! extension_loaded('imagick')) {
            return null;
        }

        $source = "{$format}:{$path}[{$page}]";

        try {
            // Asked to the decoder itself: PHP and libtiff do not read the
            // same size when a file declares two, and a few hundred bytes of
            // PDF can declare a page of any size.
            $header = new \Imagick();
            $header->setResolution(self::PDF_PROBE_RESOLUTION, self::PDF_PROBE_RESOLUTION);
            $header->pingImage($source);
            [$width, $height] = [$header->getImageWidth(), $header->getImageHeight()];

            $resolution = $format === 'pdf'
                ? self::pdfResolution($width, $height)
                : (ImageSource::canDecode($width, $height) ? self::PDF_RESOLUTIONS[0] : null);

            if ($resolution === null) {
                return null;
            }

            $im = new \Imagick();
            $im->setResolution($resolution, $resolution);
            $im->readImage($source);
            $im->setImageFormat('png');
            $im->setImageBackgroundColor('white');
            $im->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);

            $origW = $im->getImageWidth();
            $origH = $im->getImageHeight();

            if ($origW > $maxW || $origH > $maxH) {
                [$newW, $newH] = self::fitDimensions($origW, $origH, $maxW, $maxH);
                $im->thumbnailImage($newW, $newH);
            } else {
                [$newW, $newH] = [$origW, $origH];
            }

            $im->setImageCompressionQuality($quality);
            $data = $im->getImageBlob();
            $im->clear();
            $im->destroy();

            return ['data' => $data, 'mimeType' => 'image/png', 'width' => $newW, 'height' => $newH];
        } catch (\ImagickException) {
            return null;
        }
    }

    /**
     * @param  string  $path  absolute path: a relative one could start with "-" and be read as an option
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderWithGhostscript(string $path, int $page, int $maxW, int $maxH, int $quality): ?array
    {
        $gs = self::findBinary(['gs', 'ghostscript']);

        if ($gs === null) {
            return null;
        }

        $tmpFile = self::tempPath('png');
        $probe = self::runGhostscript($gs, $path, $page, self::PDF_PROBE_RESOLUTION, $tmpFile) ? @getimagesize($tmpFile) : false;
        $resolution = $probe !== false ? self::pdfResolution($probe[0], $probe[1]) : null;
        $rendered = $resolution !== null && self::runGhostscript($gs, $path, $page, $resolution, $tmpFile);

        return self::readTempAndResize($tmpFile, $rendered, $maxW, $maxH, $quality);
    }

    private static function runGhostscript(string $gs, string $path, int $page, int $resolution, string $output): bool
    {
        // -dSAFER is the default only since Ghostscript 9.50. Its messages go
        // to stderr as well: 3 KB of PDF can have it print 30 MB on stdout,
        // which is kept in memory.
        return self::run(sprintf(
            '%s -dSAFER -dBATCH -dNOPAUSE -dQUIET -sstdout=%%stderr -sDEVICE=png16m -r%d -dFirstPage=%d -dLastPage=%d -sOutputFile=%s %s 2>/dev/null',
            escapeshellarg($gs),
            $resolution,
            $page + 1,
            $page + 1,
            escapeshellarg($output),
            escapeshellarg($path),
        ));
    }

    /**
     * Resolution to render a page at, null when the result could not be
     * decoded at any.
     *
     * @param  int  $width  pixels at PDF_PROBE_RESOLUTION
     * @param  int  $height  pixels at PDF_PROBE_RESOLUTION
     */
    private static function pdfResolution(int $width, int $height): ?int
    {
        foreach (self::PDF_RESOLUTIONS as $resolution) {
            $scale = $resolution / self::PDF_PROBE_RESOLUTION;

            if (ImageSource::canDecode((int) ceil($width * $scale), (int) ceil($height * $scale))) {
                return $resolution;
            }
        }

        return null;
    }

    /* =============================================================
     | Strategy: OOXML native (ZipArchive + GD)
     |============================================================= */

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function thumbnailFromOoxml(string $path, string $ext, int $maxW, int $maxH, int $quality): ?array
    {
        $result = self::extractOoxmlEmbeddedThumbnail($path, $maxW, $maxH, $quality);

        if ($result !== null) {
            return $result;
        }

        if (! extension_loaded('gd')) {
            return null;
        }

        return match ($ext) {
            'docx' => self::renderDocxPreview($path, $maxW, $maxH, $quality),
            'xlsx' => self::renderXlsxPreview($path, $maxW, $maxH, $quality),
            'pptx' => self::renderPptxPreview($path, $maxW, $maxH, $quality),
            default => null,
        };
    }

    /**
     * Extract the pre-rendered thumbnail stored in OOXML files.
     * Validates that the image is not mostly black/empty before using it.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function extractOoxmlEmbeddedThumbnail(string $path, int $maxW, int $maxH, int $quality): ?array
    {
        $zip = self::openZip($path);

        if ($zip === null) {
            return null;
        }

        $data = null;

        foreach (self::OOXML_THUMBNAIL_PATHS as $entry) {
            $data = self::readEntry($zip, $entry);

            if ($data !== null) {
                break;
            }
        }

        $data ??= self::resolveRelsThumbnail($zip);

        $zip->close();

        if ($data === null) {
            return null;
        }

        if (! self::isUsableThumbnail($data)) {
            return null;
        }

        return self::resize($data, $maxW, $maxH, $quality);
    }

    /**
     * Check that an image is not mostly black, white, or single-color (unusable as thumbnail).
     */
    private static function isUsableThumbnail(string $imageData): bool
    {
        if (! extension_loaded('gd')) {
            return true;
        }

        $img = self::decodeImage($imageData);

        if ($img === null) {
            return false;
        }

        $w = imagesx($img);
        $h = imagesy($img);

        if ($w < 10 || $h < 10) {
            return false;
        }

        // Over the whole image: the first rows of a page are its blank margin.
        $stepX = max(1, intdiv($w, self::OOXML_THUMB_SAMPLES_PER_SIDE));
        $stepY = max(1, intdiv($h, self::OOXML_THUMB_SAMPLES_PER_SIDE));
        $samples = 0;
        $total = 0;
        $distinctColors = [];

        for ($sy = 0; $sy < $h; $sy += $stepY) {
            for ($sx = 0; $sx < $w; $sx += $stepX) {
                $color = imagecolorat($img, $sx, $sy);

                if ($color === false) {
                    continue;
                }

                // The value of a pixel is an index when the image has a palette.
                ['red' => $r, 'green' => $g, 'blue' => $b] = imagecolorsforindex($img, $color);
                $samples++;
                $total += $r + $g + $b;
                $distinctColors[($r >> 4) . '-' . ($g >> 4) . '-' . ($b >> 4)] = true;
            }
        }

        $avgBrightness = $total / (max(1, $samples) * 3);

        if ($avgBrightness < self::OOXML_THUMB_MIN_BRIGHTNESS) {
            return false;
        }

        if (count($distinctColors) < 3) {
            return false;
        }

        return true;
    }

    /**
     * Parse _rels/.rels for a thumbnail relationship target.
     */
    private static function resolveRelsThumbnail(\ZipArchive $zip): ?string
    {
        $rels = self::readXmlEntry($zip, '_rels/.rels');

        if ($rels === null) {
            return null;
        }

        foreach ($rels->getElementsByTagNameNS('*', 'Relationship') as $rel) {
            if (! str_contains($rel->getAttribute('Type'), '/thumbnail')) {
                continue;
            }

            $target = $rel->getAttribute('Target');

            if ($target === '') {
                continue;
            }

            $data = self::readEntry($zip, ltrim($target, '/'));

            if ($data !== null) {
                return $data;
            }
        }

        return null;
    }

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderDocxPreview(string $path, int $maxW, int $maxH, int $quality): ?array
    {
        $dom = self::readXmlFromZip($path, 'word/document.xml');

        if ($dom === null) {
            return null;
        }

        $styledParagraphs = self::parseDocxStyledParagraphs($dom);

        return $styledParagraphs !== []
            ? self::renderStyledPreview($styledParagraphs, $maxW, $maxH, $quality, 'DOCX')
            : null;
    }

    /**
     * Parse the main part of a DOCX into styled paragraph descriptors.
     *
     * @return array<int, array{text: string, style: string, bold: bool, italic: bool}>
     */
    private static function parseDocxStyledParagraphs(\DOMDocument $dom): array
    {
        $ns = self::OOXML_NS_WP;
        $paragraphs = [];
        $elements = 0;

        foreach ($dom->getElementsByTagNameNS($ns, 'p') as $pNode) {
            if (++$elements > self::PREVIEW_MAX_ELEMENTS || count($paragraphs) >= self::PREVIEW_MAX_PARAGRAPHS) {
                break;
            }

            $style = 'body';
            $pBold = false;
            $pItalic = false;

            $pPr = $pNode->getElementsByTagNameNS($ns, 'pPr');

            $pPrEl = $pPr->item(0);

            if ($pPrEl instanceof \DOMElement) {
                $pStyle = $pPrEl->getElementsByTagNameNS($ns, 'pStyle');
                $pStyleEl = $pStyle->item(0);

                if ($pStyleEl instanceof \DOMElement) {
                    $styleVal = strtolower($pStyleEl->getAttribute('w:val'));

                    if (str_contains($styleVal, 'heading') || str_contains($styleVal, 'titre')) {
                        if (str_contains($styleVal, '1')) {
                            $style = 'h1';
                        } elseif (str_contains($styleVal, '2')) {
                            $style = 'h2';
                        } else {
                            $style = 'h3';
                        }
                    } elseif (str_contains($styleVal, 'title')) {
                        $style = 'h1';
                    } elseif (str_contains($styleVal, 'subtitle') || str_contains($styleVal, 'sous')) {
                        $style = 'h2';
                    }
                }

                $rPr = $pPrEl->getElementsByTagNameNS($ns, 'rPr');
                $rPrEl = $rPr->item(0);

                if ($rPrEl instanceof \DOMElement) {
                    $pBold = $rPrEl->getElementsByTagNameNS($ns, 'b')->length > 0;
                    $pItalic = $rPrEl->getElementsByTagNameNS($ns, 'i')->length > 0;
                }
            }

            $text = '';
            $runBold = $pBold;
            $runItalic = $pItalic;
            $inFieldCode = false;

            foreach ($pNode->childNodes as $child) {
                if (++$elements > self::PREVIEW_MAX_ELEMENTS || strlen($text) >= self::PREVIEW_MAX_TEXT_BYTES) {
                    break;
                }

                if ($child->nodeType !== XML_ELEMENT_NODE) {
                    continue;
                }

                $localName = $child->localName;

                if ($localName === 'fldSimple') {
                    continue;
                }

                if ($localName !== 'r') {
                    continue;
                }

                /** @var \DOMElement $run */
                $run = $child;

                $fldChar = $run->getElementsByTagNameNS($ns, 'fldChar');

                if ($fldChar->length > 0) {
                    $fldCharEl = $fldChar->item(0);

                    if ($fldCharEl instanceof \DOMElement) {
                        $fldType = $fldCharEl->getAttribute('w:fldCharType');

                        if ($fldType === 'begin') {
                            $inFieldCode = true;
                        } elseif ($fldType === 'end') {
                            $inFieldCode = false;
                        }
                    }

                    continue;
                }

                if ($inFieldCode) {
                    continue;
                }

                if ($run->getElementsByTagNameNS($ns, 'instrText')->length > 0) {
                    continue;
                }

                $runRPr = $run->getElementsByTagNameNS($ns, 'rPr');

                $runRPrEl = $runRPr->item(0);

                if ($runRPrEl instanceof \DOMElement) {
                    if ($runRPrEl->getElementsByTagNameNS($ns, 'b')->length > 0) {
                        $runBold = true;
                    }

                    if ($runRPrEl->getElementsByTagNameNS($ns, 'i')->length > 0) {
                        $runItalic = true;
                    }
                }

                foreach ($run->getElementsByTagNameNS($ns, 't') as $t) {
                    $text .= $t->textContent;
                }
            }

            $trimmed = trim($text);

            if ($trimmed === '') {
                continue;
            }

            if ($style === 'body' && $runBold) {
                $style = 'bold';
            }

            $paragraphs[] = [
                'text' => $trimmed,
                'style' => $style,
                'bold' => $runBold,
                'italic' => $runItalic,
            ];
        }

        return $paragraphs;
    }

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderXlsxPreview(string $path, int $maxW, int $maxH, int $quality): ?array
    {
        $zip = self::openZip($path);

        if ($zip === null) {
            return null;
        }

        [$sheetPart, $stringsPart] = self::xlsxParts($zip);
        $sheet = self::readXmlEntry($zip, $sheetPart);
        [$rows, $maxCols] = $sheet !== null ? self::parseXlsxSheet($sheet) : [[], 0];
        $rows = self::resolveSharedStrings($zip, $stringsPart, $rows);
        $zip->close();

        return $rows !== null && $rows !== [] ? self::renderGridPreview($rows, $maxCols, $maxW, $maxH, $quality) : null;
    }

    /**
     * Names of the parts that hold the first worksheet and the shared
     * strings. The usual ones are a habit: only the relationships of the
     * workbook tell, and the number in the name of a sheet does not follow
     * the order of the tabs.
     *
     * @return array{string, string}
     */
    private static function xlsxParts(\ZipArchive $zip): array
    {
        $sheet = '/xl/worksheets/sheet1.xml';
        $strings = '/xl/sharedStrings.xml';
        $worksheets = [];
        $elements = 0;

        foreach (self::readXmlEntry($zip, 'xl/_rels/workbook.xml.rels')?->getElementsByTagNameNS('*', 'Relationship') ?? [] as $rel) {
            if (++$elements > self::PREVIEW_MAX_ELEMENTS) {
                break;
            }

            $type = $rel->getAttribute('Type');

            if (str_ends_with($type, '/sharedStrings')) {
                $strings = $rel->getAttribute('Target');
            } elseif (str_ends_with($type, '/worksheet')) {
                $worksheets[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }
        }

        // A tab can also be a chart, which has no cells to show.
        foreach (self::readXmlEntry($zip, 'xl/workbook.xml')?->getElementsByTagNameNS(self::OOXML_NS_SS, 'sheet') ?? [] as $tab) {
            $target = $worksheets[$tab->getAttributeNS(self::OOXML_NS_REL, 'id')] ?? null;

            if ($target !== null) {
                $sheet = $target;

                break;
            }
        }

        return [self::workbookTarget($sheet), self::workbookTarget($strings)];
    }

    /**
     * Name of the part a relationship of the workbook points to: counted
     * from the root of the package when it starts with "/", else from xl/.
     */
    private static function workbookTarget(string $target): string
    {
        $segments = [];
        $target = substr($target, 0, self::ZIP_MAX_NAME_BYTES);

        foreach (explode('/', str_starts_with($target, '/') ? $target : 'xl/' . $target) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Replaces the index of a shared string by its text. Only the strings
     * of these rows are kept: the table has those of the whole workbook.
     *
     * @param  array<int, array<int, string|int>>  $rows  an integer is an index
     * @return array<int, array<int, string>>|null null when the workbook has a table
     *                                             that cannot be read: its cells
     *                                             would show their index in it
     */
    private static function resolveSharedStrings(\ZipArchive $zip, string $part, array $rows): ?array
    {
        $indexes = [];

        foreach ($rows as $row) {
            foreach (array_filter($row, is_int(...)) as $index) {
                $indexes[$index] = true;
            }
        }

        $strings = [];

        if ($indexes !== [] && Archive::has($zip, $part)) {
            $dom = self::readXmlEntry($zip, $part);

            if ($dom === null) {
                return null;
            }

            $last = max(array_keys($indexes));

            foreach ($dom->getElementsByTagNameNS(self::OOXML_NS_SS, 'si') as $index => $si) {
                if ($index > $last) {
                    break;
                }

                if (! isset($indexes[$index])) {
                    continue;
                }

                $text = '';

                foreach ($si->getElementsByTagNameNS(self::OOXML_NS_SS, 't') as $t) {
                    $text .= $t->textContent;
                }

                $strings[$index] = $text;
            }
        }

        return array_map(
            static fn(array $row): array => array_map(
                static fn(string|int $cell): string => is_int($cell) ? $strings[$cell] ?? (string) $cell : $cell,
                $row,
            ),
            $rows,
        );
    }

    /**
     * @return array{0: array<int, array<int, string|int>>, 1: int} rows (the value of a cell,
     *                                                              or the index of its shared
     *                                                              string) and columns
     */
    private static function parseXlsxSheet(\DOMDocument $dom): array
    {
        $rows = [];
        $maxCols = 0;

        foreach ($dom->getElementsByTagNameNS(self::OOXML_NS_SS, 'row') as $rowNode) {
            $row = [];

            foreach ($rowNode->getElementsByTagNameNS(self::OOXML_NS_SS, 'c') as $cNode) {
                $type = $cNode->getAttribute('t');
                $vNodes = $cNode->getElementsByTagNameNS(self::OOXML_NS_SS, 'v');
                $value = '';
                $vNode = $vNodes->item(0);

                if ($vNode !== null) {
                    $value = $vNode->textContent;
                }

                $colIdx = self::columnIndex($cNode->getAttribute('r'));

                if ($colIdx !== null) {
                    $row[$colIdx] = $type === 's' ? (int) $value : $value;
                }
            }

            if ($row !== []) {
                ksort($row);
                $rows[] = $row;
                $maxCols = max($maxCols, max(array_keys($row)) + 1);
            }

            if (count($rows) >= self::GRID_MAX_ROWS) {
                break;
            }
        }

        return [$rows, $maxCols];
    }

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderPptxPreview(string $path, int $maxW, int $maxH, int $quality): ?array
    {
        $dom = self::readXmlFromZip($path, 'ppt/slides/slide1.xml');

        if ($dom === null) {
            return null;
        }

        $styled = [];
        $isFirst = true;
        $elements = 0;

        foreach ($dom->getElementsByTagNameNS(self::OOXML_NS_DML, 'p') as $pNode) {
            if (++$elements > self::PREVIEW_MAX_ELEMENTS || count($styled) >= self::PREVIEW_MAX_PARAGRAPHS) {
                break;
            }

            $text = '';

            foreach ($pNode->getElementsByTagNameNS(self::OOXML_NS_DML, 't') as $tNode) {
                if (++$elements > self::PREVIEW_MAX_ELEMENTS || strlen($text) >= self::PREVIEW_MAX_TEXT_BYTES) {
                    break;
                }

                $text .= $tNode->textContent;
            }

            $trimmed = trim($text);

            if ($trimmed === '') {
                continue;
            }

            $styled[] = [
                'text' => $trimmed,
                'style' => $isFirst ? 'h1' : 'body',
                'bold' => $isFirst,
                'italic' => false,
            ];

            $isFirst = false;
        }

        return $styled !== [] ? self::renderStyledPreview($styled, $maxW, $maxH, $quality, 'PPTX') : null;
    }

    /* =============================================================
     | Strategy: LibreOffice → PDF → image
     |============================================================= */

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function thumbnailViaLibreOffice(
        string $path,
        string $ext,
        int $page,
        int $maxW,
        int $maxH,
        int $quality,
    ): ?array {
        $lo = self::findBinary(['libreoffice', 'soffice']);

        if ($lo === null) {
            return null;
        }

        $realPath = realpath($path);
        $filter = self::libreOfficeFilter($path, $ext);

        if ($realPath === false || $filter === null) {
            return null;
        }

        $uid = bin2hex(random_bytes(16));
        $tmpDir = sys_get_temp_dir() . '/paperdoc_lo_' . $uid;
        $profileDir = sys_get_temp_dir() . '/paperdoc_lo_profile_' . $uid;

        try {
            // Without its settings LibreOffice would run with the default ones.
            if (! @mkdir($tmpDir, 0700)
                || ! @mkdir($profileDir, 0700)
                || ! @mkdir($profileDir . '/user', 0700)
                || @file_put_contents($profileDir . '/user/registrymodifications.xcu', self::LIBREOFFICE_SETTINGS) === false) {
                return null;
            }

            $source = self::libreOfficeSource($realPath, $ext, $tmpDir . '/document');

            if ($source === null) {
                return null;
            }

            $profileUrl = 'file://' . implode('/', array_map(rawurlencode(...), explode('/', $profileDir)));

            $cmd = sprintf(
                '%s --headless --norestore --nofirststartwizard %s %s --convert-to pdf --outdir %s %s 2>&1',
                escapeshellarg($lo),
                escapeshellarg('-env:UserInstallation=' . $profileUrl),
                escapeshellarg('--infilter=' . $filter),
                escapeshellarg($tmpDir),
                escapeshellarg($source),
            );

            if (! self::run($cmd)) {
                return null;
            }

            $pdfPath = $tmpDir . '/' . pathinfo($source, PATHINFO_FILENAME) . '.pdf';

            // A document the filter does not recognise is reported by the
            // absence of a file, not by the exit code.
            if (! file_exists($pdfPath)) {
                $pdfFiles = glob($tmpDir . '/*.pdf');
                $pdfPath = $pdfFiles[0] ?? null;
            }

            if ($pdfPath === null || ! file_exists($pdfPath)) {
                return null;
            }

            return self::thumbnailFromPdf($pdfPath, $page, $maxW, $maxH, $quality);
        } finally {
            self::cleanupDir($tmpDir);
            self::cleanupDir($profileDir);
        }
    }

    /**
     * What LibreOffice is given to open: the file, or a copy that refers to
     * no other file. An image of the server would otherwise be drawn in the
     * thumbnail of whoever knows, or guesses, where it is.
     *
     * @param  string  $copy  where to write a copy, without its extension
     * @return string|null null when the document cannot be converted safely
     */
    private static function libreOfficeSource(string $path, string $ext, string $copy): ?string
    {
        $copy .= '.' . $ext;

        if (in_array($ext, [...self::OOXML_EXTENSIONS, 'odt', 'ods', 'odp', 'odg'], true)) {
            return @copy($path, $copy) && self::closePackage($copy, $ext) ? $copy : null;
        }

        if (! in_array($ext, ['html', 'htm', 'rtf'], true)) {
            return $path;
        }

        // A page is there several times: as it is, in UTF-8, where it may be
        // three times as long, and what is taken out of it to be written.
        $content = self::readWithin($path, $ext === 'rtf' ? 4 : 12);

        if ($content === null) {
            return null;
        }

        // The instruction of a field may load an image (INCLUDEPICTURE), and
        // can be spelled in many ways; the control word before it has only
        // one. Under another name the instruction is ignored and the result
        // of the field, stored next to it, is shown. Same length: a binary
        // picture that would contain this word has a declared size.
        if ($ext === 'rtf') {
            $content = str_replace('\\fldinst', '\\fldinsx', $content);

            return @file_put_contents($copy, $content) === strlen($content) ? $copy : null;
        }

        $target = @fopen($copy, 'wb');

        if ($target === false) {
            return null;
        }

        $written = self::writeHtmlWithoutReferences($content, $target);

        return fclose($target) && $written ? $copy : null;
    }

    /**
     * Removes from the copy of a package what refers to a file outside of
     * it, or gives up. The archive is written again in any case, for
     * LibreOffice to read in it the same entries as here.
     */
    private static function closePackage(string $path, string $ext): bool
    {
        if (! class_exists(\ZipArchive::class)) {
            return false;
        }

        $zip = new \ZipArchive();

        if ($zip->open($path) !== true) {
            return false;
        }

        $ooxml = in_array($ext, self::OOXML_EXTENSIONS, true);
        $budget = $ooxml ? self::OOXML_MAX_CHECKED_BYTES : self::ODF_MAX_CHECKED_BYTES;
        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $name = strtolower($entry['name'] ?? '');
            $checked = preg_match($ooxml ? '~\.rels$~D' : '~(^|/)(content|styles)\.xml$~D', $name) === 1;
            $budget -= $checked ? $entry['size'] ?? 0 : 0;

            // A name that comes twice may not be read in the same order.
            $closed = $entry !== false && ! isset($names[$name]) && $budget >= 0 && match (true) {
                ! $checked => true,
                $ooxml => self::closeRelationships($zip, $i),
                default => ! self::refersToFiles($zip, $i, $path . '.xml'),
            };

            if (! $closed) {
                $zip->unchangeAll();
                $zip->close();

                return false;
            }

            $names[$name] = true;
        }

        // Any change has the archive written again.
        return $zip->setArchiveComment('Paperdoc ' . bin2hex(random_bytes(8))) && @$zip->close();
    }

    /**
     * OOXML: whatever a part links to outside of the package is a
     * relationship. Its type does not say how the target is used.
     */
    private static function closeRelationships(\ZipArchive $zip, int $index): bool
    {
        $name = (string) $zip->getNameIndex($index);
        $rels = self::readXmlEntry($zip, $name);

        if ($rels === null) {
            return false;
        }

        $changed = false;

        foreach ($rels->getElementsByTagNameNS('*', 'Relationship') as $rel) {
            if ($rel->getAttribute('TargetMode') === 'External'
                && preg_match('~^(https?|mailto):~i', $rel->getAttribute('Target')) !== 1) {
                $rel->setAttribute('Target', 'about:blank');
                $changed = true;
            }
        }

        return ! $changed || $zip->addFromString($name, (string) $rels->saveXML());
    }

    /**
     * OpenDocument: whether something other than a hyperlink refers to a
     * file outside of the package. Read as a stream, because this part
     * holds the whole document. True when it cannot be told.
     *
     * @param  string  $part  where to put the part while it is read
     */
    private static function refersToFiles(\ZipArchive $zip, int $index, string $part): bool
    {
        $stat = $zip->statIndex($index);
        $stream = class_exists(\XMLReader::class) ? $zip->getStreamIndex($index) : false;

        if ($stat === false || $stream === false
            || @file_put_contents($part, $stream) !== $stat['size'] || ! self::isReadInLinearTime($part)) {
            @unlink($part);

            return true;
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $reader = new \XMLReader();

            if (! $reader->open($part, 'UTF-8', LIBXML_NONET)) {
                return true;
            }

            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    return true;
                }

                if ($reader->nodeType !== \XMLReader::ELEMENT || in_array($reader->localName, ['a', 'event-listener'], true)) {
                    continue;
                }

                while ($reader->moveToNextAttribute()) {
                    // In the package a path has no scheme and does not go up
                    // (".." alone is the document a chart belongs to).
                    if (in_array($reader->localName, ['href', 'image-data'], true)
                        && preg_match('~^https?:~i', $reader->value) !== 1
                        && preg_match('~[:\\\\]|^\s*/|\.\./~', $reader->value) === 1) {
                        return true;
                    }
                }
            }

            return libxml_get_last_error() !== false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            @unlink($part);
        }
    }

    /**
     * Whether an XML part is in UTF-8, as all of OpenDocument is, and no
     * tag has a great many attributes: libxml compares each of them with
     * all the others, a tag of 1 MB would take a minute.
     */
    private static function isReadInLinearTime(string $part): bool
    {
        $stream = @fopen($part, 'rb');

        if ($stream === false) {
            return false;
        }

        try {
            $start = (string) fread($stream, 1024);

            if (preg_match('/^(?:\xEF\xBB\xBF)?<\?xml[^>]*\sencoding\s*=\s*["\'](?!utf-8["\'])/i', $start) === 1) {
                return false;
            }

            rewind($stream);

            // The value of an attribute cannot contain "<".
            while (($tag = stream_get_line($stream, 1_048_576, '<')) !== false) {
                if (strlen($tag) > self::ODF_MAX_ATTRIBUTES && preg_match_all('/=\s*+["\']/', $tag) > self::ODF_MAX_ATTRIBUTES) {
                    return false;
                }
            }

            return true;
        } finally {
            fclose($stream);
        }
    }

    /**
     * An HTML page without anything it refers to, except the images it
     * contains (data URIs).
     *
     * Written again tag by tag, with the attributes known to be harmless,
     * for LibreOffice to have nothing to read in its own way: a reference
     * can be hidden behind an encoding, a comment or a broken tag. It is
     * ASCII, with character references: an encoding would have to be
     * declared, and a declaration is one more thing to interpret.
     *
     * A DOM would be simpler, but libxml compares each attribute of a tag
     * with all the others: a tag of 1 MB would take a minute.
     *
     * @param  resource  $target  where to write it
     * @return bool whether there is a page
     */
    private static function writeHtmlWithoutReferences(string $html, $target): bool
    {
        if (trim($html) === '' || strlen($html) > self::HTML_MAX_BYTES || substr_count($html, '<') > self::HTML_MAX_TAGS) {
            return false;
        }

        $html = self::decodeHtml($html);
        $offset = 0;

        while (($start = strpos($html, '<', $offset)) !== false) {
            self::writeHtmlText($html, $offset, $start, $target);

            if (preg_match('~<(/?)([a-z][^\s/>]*+)~iA', $html, $m, 0, $start) !== 1) {
                // A comment, a declaration, or a mere "less than".
                $close = match (true) {
                    substr_compare($html, '<!--', $start, 4) === 0 => '-->',
                    in_array($html[$start + 1] ?? '', ['!', '?', '/'], true) => '>',
                    default => '<',
                };
                $end = strpos($html, $close, $start);
                $offset = $end === false ? strlen($html) : $end + strlen($close);
                fwrite($target, $close === '<' ? '&lt;' : '');

                continue;
            }

            $name = strtolower($m[2]);
            $offset = $start + strlen($m[0]);
            $attributes = self::htmlAttributes($html, $offset);
            $hidden = $m[1] === '' && in_array($name, self::HTML_HIDDEN_ELEMENTS, true);

            if ($hidden) {
                $end = preg_match("~</{$name}~i", $html, $closing, PREG_OFFSET_CAPTURE, $offset) === 1 ? $closing[0][1] : strlen($html);

                if ($name === 'style') {
                    $css = str_replace(['<!--', '-->'], '', substr($html, $offset, min($end - $offset, self::HTML_MAX_STYLE_BYTES)));
                    fwrite($target, '<style>' . self::asciiHtml(self::cssWithoutUrls($css)) . '</style>');
                }

                $offset = $end;
            } elseif (preg_match('/^[a-z][a-z0-9]*$/D', $name) === 1
                && ! in_array($name, [...self::HTML_REMOVED_ELEMENTS, ...self::HTML_HIDDEN_ELEMENTS], true)
            ) {
                fwrite($target, '<' . $m[1] . $name . ($m[1] === '' ? self::closedHtmlAttributes($name, $attributes) : '') . '>');
            }
        }

        self::writeHtmlText($html, $offset, strlen($html), $target);

        return true;
    }

    /**
     * An HTML page in UTF-8, whatever it says it is encoded in.
     */
    private static function decodeHtml(string $html): string
    {
        $encoding = self::csvEncoding($html);
        $decoded = false;

        // UTF-16 and UTF-8 are recognised, except that a page in an encoding
        // made of ASCII characters only looks like UTF-8. A declaration that
        // can be read as ASCII is not in UTF-16, whatever it says.
        if (($encoding === 'Windows-1252' || mb_check_encoding($html, 'ASCII'))
            && preg_match('/<meta[^>]+charset\s*+=\s*+["\']?\s*+(?!utf-?(?:16|32)|ucs|unicode)([\w.:-]++)/i', $html, $m) === 1
        ) {
            $decoded = function_exists('iconv') ? @iconv($m[1], 'UTF-8', $html) : false;
            // Some bytes are wrong: only they are lost.
            $encoding = preg_match('/^utf-?8$/i', $m[1]) === 1 ? 'UTF-8' : $encoding;
        }

        $html = $decoded !== false ? $decoded : mb_convert_encoding($html, 'UTF-8', $encoding);

        return preg_replace('/^\xEF\xBB\xBF|[\x00-\x08\x0B\x0E-\x1F\x7F]/', '', $html) ?? '';
    }

    /**
     * Writes the text of an HTML page between two offsets, a piece at a
     * time: in character references it takes several times its size.
     *
     * @param  resource  $target
     */
    private static function writeHtmlText(string $html, int $offset, int $end, $target): void
    {
        while ($offset < $end) {
            $length = min(65_536, $end - $offset);

            // Not in the middle of a character. mb_strcut() may go through
            // the page from its beginning each time.
            while ($length > 1 && $offset + $length < $end && (ord($html[$offset + $length]) & 0xC0) === 0x80) {
                $length--;
            }

            fwrite($target, self::asciiHtml(str_replace('>', '&gt;', substr($html, $offset, $length))));
            $offset += $length;
        }
    }

    private static function asciiHtml(string $html): string
    {
        return mb_encode_numericentity(mb_scrub($html, 'UTF-8'), [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
    }

    /**
     * The attributes of a tag that may be kept, as they are written.
     *
     * @param  int  $offset  after the name of the tag, moved after the tag
     * @return array<string, string>
     */
    private static function htmlAttributes(string $html, int &$offset): array
    {
        $attributes = [];
        $pattern = '~[\s/]*+(?:(>)|([^\s/>][^\s/>=]*+)(?:\s*+=\s*+(?|"([^"]*+)"|\'([^\']*+)\'|([^\s>]*+)))?+)~A';

        while (preg_match($pattern, $html, $m, 0, $offset) === 1) {
            $offset += strlen($m[0]);

            if ($m[1] === '>') {
                return $attributes;
            }

            $name = strtolower($m[2] ?? '');

            if (in_array($name, ['href', 'src', ...self::HTML_KEPT_ATTRIBUTES], true)) {
                $attributes[$name] ??= $name === 'src' ? $m[3] ?? '' : substr($m[3] ?? '', 0, self::HTML_MAX_ATTRIBUTE_BYTES);
            }
        }

        // The page ends within the tag.
        $offset = strlen($html);

        return $attributes;
    }

    /**
     * Attributes of an element without what may refer to something.
     *
     * @param  array<string, string>  $attributes  as they are written in the page
     */
    private static function closedHtmlAttributes(string $element, array $attributes): string
    {
        $html = '';

        foreach ($attributes as $name => $value) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $value = match ($name) {
                // A link has to have an address to look like one.
                'href' => $element === 'a' ? '#' : null,
                'src' => preg_match('~^\s*data:image/(png|jpe?g|gif|bmp|webp)[;,]~i', $value) === 1 ? trim($value) : null,
                'style' => self::cssWithoutUrls($value),
                default => $value,
            };

            if ($value !== null) {
                $html .= " {$name}=\"" . self::asciiHtml(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '"';
            }
        }

        return $html;
    }

    /**
     * A style sheet whose rules that load something are not valid any more.
     * A backslash could spell them in another way, and "<" end the sheet.
     */
    private static function cssWithoutUrls(string $css): string
    {
        return preg_replace('/url\s*\(|@import|[\\\\<]/i', '_', $css) ?? '';
    }

    /**
     * Import filter for a file, with its options where it has some; null
     * when the extension is not one LibreOffice is used for.
     */
    private static function libreOfficeFilter(string $path, string $ext): ?string
    {
        $filter = self::LIBREOFFICE_FILTERS[$ext] ?? null;

        if ($ext === 'doc' && self::isWord95($path)) {
            return self::LIBREOFFICE_WORD_95_FILTER;
        }

        if ($filter === null || ! in_array($ext, ['csv', 'tsv'], true)) {
            return $filter;
        }

        // Separator and quote as character codes, character set, first line,
        // column formats, language, quoted cells as text, detection of
        // special numbers. By default the first ones are a comma and
        // Windows-1252 whatever the file; the last one has to be refused, or
        // 3/4 becomes a date and 1e5 is shown as 1.00E+05.
        return sprintf(
            '%s:%d,34,%d,1,,0,false,false',
            $filter,
            ord(self::csvDelimiter($ext)),
            self::LIBREOFFICE_CHARSETS[self::csvEncoding(self::readCsvSample($path) ?? '')],
        );
    }

    /**
     * Whether a .doc file was written by Word 6 or 95. LibreOffice tells
     * them in the same way: Word 97 has a stream for its tables.
     */
    private static function isWord95(string $path): bool
    {
        // The reader keeps the file and a copy of its small streams.
        $content = @filesize($path) <= self::WORD_95_MAX_BYTES ? self::readWithin($path, 4) : null;

        if ($content === null) {
            return false;
        }

        try {
            $file = new Ole2Reader($content);
        } catch (ParserException) {
            return false;
        }

        return $file->hasStream('WordDocument', false)
            && ! $file->hasStream('0Table', false)
            && ! $file->hasStream('1Table', false);
    }

    /* =============================================================
     | GD preview renderers
     |============================================================= */

    /**
     * Style configuration for GD rendering of document previews.
     *
     * Each entry: [GD font size, line height, top margin, color key, underline]
     *
     * @return array<string, array{font: int, lineH: int, gap: int, color: string, underline: bool}>
     */
    private static function paragraphStyles(): array
    {
        return [
            'h1'   => ['font' => 4, 'lineH' => 22, 'gap' => 10, 'color' => 'fg', 'underline' => true],
            'h2'   => ['font' => 3, 'lineH' => 18, 'gap' => 8,  'color' => 'fg', 'underline' => false],
            'h3'   => ['font' => 3, 'lineH' => 17, 'gap' => 6,  'color' => 'fg', 'underline' => false],
            'bold' => ['font' => 2, 'lineH' => 15, 'gap' => 5,  'color' => 'fg', 'underline' => false],
            'body' => ['font' => 2, 'lineH' => 14, 'gap' => 4,  'color' => 'muted', 'underline' => false],
        ];
    }

    /**
     * Render styled paragraphs as a document-like preview image.
     *
     * Each paragraph is an array with keys: text, style (h1/h2/h3/bold/body).
     *
     * @param  array<int, array{text: string, style: string}>  $paragraphs
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderStyledPreview(array $paragraphs, int $maxW, int $maxH, int $quality, string $badge = ''): ?array
    {
        $w = min($maxW, self::PREVIEW_MAX_W);
        $h = min($maxH, self::PREVIEW_MAX_H);

        $img = self::createPreviewCanvas($w, $h, $badge);

        if ($img === null) {
            return null;
        }

        $colors = self::previewColors($img);
        $styles = self::paragraphStyles();
        $y = self::PREVIEW_HEADER_HEIGHT + self::PREVIEW_PADDING;
        $contentW = $w - (self::PREVIEW_PADDING * 2);
        $maxY = $h - self::PREVIEW_PADDING;

        foreach ($paragraphs as $para) {
            $text = self::gdText($para['text']);
            $styleKey = $para['style'];
            $ps = $styles[$styleKey] ?? $styles['body'];

            if ($y + $ps['lineH'] > $maxY) {
                imagestring($img, 1, self::PREVIEW_PADDING, $y, '...', $colors['muted']);

                break;
            }

            $color = $colors[$ps['color']] ?? $colors['muted'];
            $charsPerLine = max(10, (int) floor($contentW / imagefontwidth($ps['font'])));
            $wrapped = wordwrap($text, $charsPerLine, "\n", true);

            foreach (explode("\n", $wrapped) as $line) {
                if ($y + $ps['lineH'] > $maxY) {
                    break 2;
                }

                imagestring($img, $ps['font'], self::PREVIEW_PADDING, $y, $line, $color);
                $y += $ps['lineH'];
            }

            if ($ps['underline']) {
                $lineW = min(strlen($text) * imagefontwidth($ps['font']), $contentW);
                imageline($img, self::PREVIEW_PADDING, $y, self::PREVIEW_PADDING + $lineW, $y, $colors['border']);
                $y += 3;
            }

            $y += $ps['gap'];
        }

        return self::gdToPngAndResize($img, $maxW, $maxH, $quality);
    }

    private static function csvDelimiter(string $ext): string
    {
        return $ext === 'tsv' ? "\t" : ',';
    }

    /**
     * The first rows of a CSV file, without the one a long file is cut in.
     */
    private static function readCsvSample(string $path): ?string
    {
        $sample = @file_get_contents($path, false, null, 0, self::CSV_SAMPLE_BYTES);

        if ($sample === false || $sample === '') {
            return null;
        }

        if (strlen($sample) < self::CSV_SAMPLE_BYTES) {
            return $sample;
        }

        $end = max((int) strrpos($sample, "\n"), (int) strrpos($sample, "\r"));

        // Without a line break the cut may be in the middle of a character,
        // and the sample would not look like UTF-8 any more.
        return $end > 0 ? substr($sample, 0, $end + 1) : mb_strcut($sample, 0, self::CSV_SAMPLE_BYTES - 1, 'UTF-8');
    }

    /**
     * Encoding of a CSV file: what its byte order mark says, or UTF-8, or
     * else Windows-1252 (what the CSV parser assumes as well).
     *
     * @return 'UTF-8'|'UTF-16LE'|'UTF-16BE'|'Windows-1252'
     */
    private static function csvEncoding(string $sample): string
    {
        return match (true) {
            str_starts_with($sample, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($sample, "\xFE\xFF") => 'UTF-16BE',
            mb_check_encoding($sample, 'UTF-8') => 'UTF-8',
            default => 'Windows-1252',
        };
    }

    /**
     * Native CSV/TSV preview when LibreOffice is not available.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderCsvPreview(string $path, string $ext, int $maxW, int $maxH, int $quality): ?array
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $sample = self::readCsvSample($path);
        $stream = fopen('php://memory', 'r+');

        if ($sample === null || $stream === false) {
            return null;
        }

        $delimiter = self::csvDelimiter($ext);
        $sample = mb_convert_encoding($sample, 'UTF-8', self::csvEncoding($sample));
        $sample = preg_replace('/^\xEF\xBB\xBF/', '', $sample) ?? $sample;

        // fgetcsv() does not end a record at a carriage return alone. A file
        // that does may have a few line feeds, inside its cells.
        if (preg_match_all('/\r(?!\n)/', $sample) > substr_count($sample, "\n")) {
            $sample = str_replace("\r", "\n", $sample);
        }

        fwrite($stream, $sample);
        rewind($stream);

        $rows = [];
        $maxCols = 0;

        while (count($rows) < self::GRID_MAX_ROWS && ($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if (count($cells) === 1 && trim((string) $cells[0]) === '') {
                continue;
            }

            $rows[] = array_map(static fn(?string $c): string => trim((string) $c), $cells);
            $maxCols = max($maxCols, count($cells));
        }

        fclose($stream);

        if ($rows === []) {
            return null;
        }

        return self::renderGridPreview($rows, $maxCols, $maxW, $maxH, $quality, 'CSV');
    }

    /**
     * Render spreadsheet data as a grid preview image.
     *
     * @param  array<int, array<int, string>>  $rows
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function renderGridPreview(array $rows, int $maxCols, int $maxW, int $maxH, int $quality, string $badge = 'XLSX'): ?array
    {
        $maxCols = min($maxCols, self::GRID_MAX_COLS);
        $rowCount = min(count($rows), self::GRID_MAX_ROWS);

        $w = min($maxW, self::PREVIEW_PADDING * 2 + $maxCols * self::GRID_CELL_W);
        $h = min($maxH, self::PREVIEW_HEADER_HEIGHT + self::PREVIEW_PADDING + $rowCount * self::GRID_CELL_H + self::PREVIEW_PADDING);

        $img = self::createPreviewCanvas($w, $h, $badge);

        if ($img === null) {
            return null;
        }

        $colors = self::previewColors($img);
        $gridTop = self::PREVIEW_HEADER_HEIGHT + self::PREVIEW_PADDING;
        $gridLeft = self::PREVIEW_PADDING;
        $gridRight = $gridLeft + $maxCols * self::GRID_CELL_W;

        for ($col = 0; $col < $maxCols; $col++) {
            imagestring($img, 1, $gridLeft + $col * self::GRID_CELL_W + 2, $gridTop - 12, chr(65 + $col), $colors['muted']);
        }

        foreach ($rows as $ri => $row) {
            if ($ri >= $rowCount) {
                break;
            }

            $y = $gridTop + $ri * self::GRID_CELL_H;

            if ($y + self::GRID_CELL_H > $h - 4) {
                break;
            }

            imageline($img, $gridLeft, $y, $gridRight, $y, $colors['border']);

            for ($col = 0; $col < $maxCols; $col++) {
                $x = $gridLeft + $col * self::GRID_CELL_W;
                imageline($img, $x, $y, $x, $y + self::GRID_CELL_H, $colors['border']);

                $val = substr(strtr(self::gdText($row[$col] ?? '', self::GRID_CELL_BYTES), "\r\n\t", '   '), 0, self::GRID_CELL_CHARS);
                imagestring($img, 1, $x + 3, $y + 4, $val, $ri === 0 ? $colors['fg'] : $colors['muted']);
            }

            imageline($img, $gridRight, $y, $gridRight, $y + self::GRID_CELL_H, $colors['border']);
        }

        $lastY = $gridTop + min($rowCount, count($rows)) * self::GRID_CELL_H;
        imageline($img, $gridLeft, $lastY, $gridRight, $lastY, $colors['border']);

        return self::gdToPngAndResize($img, $maxW, $maxH, $quality);
    }

    /* =============================================================
     | GD helpers
     |============================================================= */

    /**
     * Decode an image, null when it cannot be done: no GD, not a format GD
     * reads, or a canvas that does not fit in memory.
     *
     * The size is read from the header first, because GD allocates the
     * canvas an image declares before it looks at the pixels. Data whose
     * header says nothing is refused for that reason: the only format GD
     * decodes and getimagesize() ignores is its own dump (GD2), which
     * declares a size like any other.
     */
    private static function decodeImage(string $imageData): ?\GdImage
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $size = @getimagesizefromstring($imageData);

        if ($size === false || ! ImageSource::canDecode($size[0], $size[1])) {
            return null;
        }

        $image = @imagecreatefromstring($imageData);

        return $image !== false ? $image : null;
    }

    /**
     * A text as GD draws it: one byte for each character, in the encoding
     * of its fonts. To be converted before the text is cut or wrapped, but
     * no more of it than can be drawn: $maxBytes is what is looked at.
     */
    private static function gdText(string $text, int $maxBytes = self::PREVIEW_MAX_TEXT_BYTES): string
    {
        $text = mb_strcut($text, 0, $maxBytes, 'UTF-8');

        // Text of a PDF or a CSV file, which is UTF-8 or nearly always this.
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        // Combining accents and characters that are not drawn (soft hyphens…).
        $text = preg_replace('/[\p{Mn}\p{Cf}]+/u', '', $text) ?? $text;
        $previous = mb_substitute_character();
        mb_substitute_character(ord('?'));

        try {
            return mb_convert_encoding(strtr($text, self::GD_SUBSTITUTES), 'ISO-8859-2', 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    /**
     * Create a GD canvas with a header bar, border, and optional badge label.
     */
    private static function createPreviewCanvas(int $w, int $h, string $badge): ?\GdImage
    {
        $w = max(1, $w);
        $h = max(1, $h);
        $img = imagecreatetruecolor($w, $h);

        if ($img === false) {
            return null;
        }

        $bg = self::gdColor($img, 255, 255, 255);
        $border = self::gdColor($img, 210, 210, 210);
        $headerBg = self::gdColor($img, 245, 245, 245);
        $muted = self::gdColor($img, 140, 140, 140);

        imagefill($img, 0, 0, $bg);
        imagerectangle($img, 0, 0, $w - 1, $h - 1, $border);
        imagefilledrectangle($img, 1, 1, $w - 2, self::PREVIEW_HEADER_HEIGHT, $headerBg);
        imageline($img, 0, self::PREVIEW_HEADER_HEIGHT, $w - 1, self::PREVIEW_HEADER_HEIGHT, $border);

        if ($badge !== '') {
            imagestring($img, 2, 8, 6, $badge, $muted);
        }

        return $img;
    }

    /**
     * Allocate the standard preview color palette on a GD image.
     *
     * @return array{fg: int, muted: int, border: int}
     */
    private static function previewColors(\GdImage $img): array
    {
        return [
            'fg' => self::gdColor($img, 40, 40, 40),
            'muted' => self::gdColor($img, 140, 140, 140),
            'border' => self::gdColor($img, 210, 210, 210),
        ];
    }

    /**
     * @param  int<0, 255>  $r
     * @param  int<0, 255>  $g
     * @param  int<0, 255>  $b
     */
    private static function gdColor(\GdImage $img, int $r, int $g, int $b): int
    {
        $c = imagecolorallocate($img, $r, $g, $b);

        if ($c === false) {
            throw new PaperdocException('GD color allocation failed.');
        }

        return $c;
    }

    /**
     * @param  int<0, 255>  $r
     * @param  int<0, 255>  $g
     * @param  int<0, 255>  $b
     * @param  int<0, 127>  $alpha
     */
    private static function gdColorAlpha(\GdImage $img, int $r, int $g, int $b, int $alpha): int
    {
        $c = imagecolorallocatealpha($img, $r, $g, $b, $alpha);

        if ($c === false) {
            throw new PaperdocException('GD color allocation failed.');
        }

        return $c;
    }

    /**
     * Encode a GD image to PNG and return the thumbnail array.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function gdToPng(\GdImage $img, int $w, int $h, int $quality): ?array
    {
        ob_start();
        imagepng($img, null, min(9, (int) round((100 - $quality) / 11)));
        $data = ob_get_clean();

        if ($data === '') {
            return null;
        }

        return ['data' => $data, 'mimeType' => 'image/png', 'width' => $w, 'height' => $h];
    }

    /**
     * Encode a GD image to PNG, then optionally resize to fit max dimensions.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function gdToPngAndResize(\GdImage $img, int $maxW, int $maxH, int $quality): ?array
    {
        ob_start();
        imagepng($img, null, min(9, (int) round((100 - $quality) / 11)));
        $data = ob_get_clean();

        if ($data === '') {
            return null;
        }

        return self::resize($data, $maxW, $maxH, $quality);
    }

    /* =============================================================
     | XML / ZIP helpers
     |============================================================= */

    private static function openZip(string $path): ?\ZipArchive
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }

        $zip = new \ZipArchive();

        return $zip->open($path, \ZipArchive::RDONLY) === true ? $zip : null;
    }

    /**
     * Open a ZIP, read a single XML part, close.
     */
    private static function readXmlFromZip(string $path, string $entry): ?\DOMDocument
    {
        $zip = self::openZip($path);

        if ($zip === null) {
            return null;
        }

        $dom = self::readXmlEntry($zip, $entry);
        $zip->close();

        return $dom;
    }

    /**
     * An XML part of a package, null when it is missing, larger than what
     * may be read, or not one that a package may contain.
     */
    private static function readXmlEntry(\ZipArchive $zip, string $entry): ?\DOMDocument
    {
        try {
            return Archive::xml($zip, $entry);
        } catch (ParserException) {
            return null;
        }
    }

    /**
     * An entry of a package, null when it is missing, empty or larger than
     * what may be read.
     */
    private static function readEntry(\ZipArchive $zip, string $entry): ?string
    {
        try {
            $data = Archive::read($zip, $entry);
        } catch (ParserException) {
            return null;
        }

        return $data !== '' ? $data : null;
    }

    /**
     * Convert an Excel cell reference (e.g. "B3") to a 0-based column index,
     * null beyond three letters (the last column of a worksheet is XFD).
     */
    private static function columnIndex(string $ref): ?int
    {
        $letters = preg_replace('/[^A-Z]/i', '', strtoupper($ref)) ?? '';

        if ($letters === '') {
            return 0;
        }

        if (strlen($letters) > 3) {
            return null;
        }

        $index = 0;

        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }

        return $index - 1;
    }

    /* =============================================================
     | Encoding helpers
     |============================================================= */

    /**
     * @param  array{data: string, mimeType: string, width: int, height: int}|null  $result
     */
    private static function toDataUri(?array $result): ?string
    {
        if ($result === null) {
            return null;
        }

        return 'data:' . $result['mimeType'] . ';base64,' . base64_encode($result['data']);
    }

    /**
     * Extract raw base64 from a thumbnail result (no data URI prefix).
     *
     * @param  array{data: string, mimeType: string, width: int, height: int}|null  $result
     */
    private static function toBase64(?array $result): ?string
    {
        return $result !== null ? base64_encode($result['data']) : null;
    }

    /* =============================================================
     | General helpers
     |============================================================= */

    /**
     * @return array{int<1, max>, int<1, max>}
     */
    private static function fitDimensions(int $origW, int $origH, int $maxW, int $maxH): array
    {
        $ratio = min($maxW / $origW, $maxH / $origH);

        return [max(1, (int) round($origW * $ratio)), max(1, (int) round($origH * $ratio))];
    }

    private static function resolveImageData(Image $image): ?string
    {
        if ($image->hasData()) {
            return $image->getData();
        }

        $src = $image->getSrc();

        return $src !== '' ? ImageSource::read($src) : null;
    }

    private static function detectMimeType(string $data): string
    {
        $mime = class_exists(\finfo::class) ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($data) : false;

        return $mime !== false ? $mime : (ImageSource::mimeType($data) ?? 'image/png');
    }

    /**
     * Path of the first of these programs that is installed and can be run.
     *
     * @param  string[]  $names
     */
    private static function findBinary(array $names): ?string
    {
        // A function named in disable_functions does not exist, and without
        // this one a program that is installed cannot be started.
        if (! function_exists('exec')) {
            return null;
        }

        // PHP-FPM clears the environment of its workers by default.
        $path = getenv('PATH');
        $directories = explode(PATH_SEPARATOR, is_string($path) && $path !== '' ? $path : self::DEFAULT_PATH);

        foreach ($names as $name) {
            foreach ($directories as $directory) {
                $binary = $directory . '/' . $name;

                if ($directory !== '' && @is_file($binary) && @is_executable($binary)) {
                    return $binary;
                }
            }
        }

        return null;
    }

    /**
     * Runs a converter; false when it fails, or does not finish in time: a
     * document can keep one busy for ever, and exec() would wait for it.
     */
    private static function run(string $command): bool
    {
        if (self::$timeout > 0 && ProcessPool::isSupported()) {
            $pool = new ProcessPool(1, self::$timeout, false);
            $pool->submit($command, 'converter');
            $pool->run();

            return $pool->getExitCodes()['converter'] === 0;
        }

        exec($command, result_code: $exitCode);

        return $exitCode === 0;
    }

    /**
     * The content of a file, null when it cannot be read or is larger than
     * a fraction of the memory left.
     */
    private static function readWithin(string $path, int $fraction): ?string
    {
        $size = @filesize($path);
        $available = Memory::available();

        if ($size === false || ($available !== null && $size > intdiv($available, $fraction))) {
            return null;
        }

        $content = @file_get_contents($path);

        return $content !== false ? $content : null;
    }

    private static function tempPath(string $ext): string
    {
        $base = tempnam(sys_get_temp_dir(), 'paperdoc_thumb_');
        $path = $base . '.' . $ext;

        if ($base !== $path) {
            @unlink($base);
        }

        return $path;
    }

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private static function readTempAndResize(string $tmpFile, bool $success, int $maxW, int $maxH, int $quality): ?array
    {
        if (! $success || ! file_exists($tmpFile)) {
            @unlink($tmpFile);

            return null;
        }

        $data = file_get_contents($tmpFile);
        @unlink($tmpFile);

        return ($data !== false && $data !== '') ? self::resize($data, $maxW, $maxH, $quality) : null;
    }

    private static function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
