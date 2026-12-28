<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\LimitsMemory;

/**
 * From character codes to text: how many bytes make a code, and what each
 * code stands for — ToUnicode CMap, /Encoding, or the font itself.
 */
class PdfParserFontEncodingTest extends TestCase
{
    use LimitsMemory;
    use BuildsPdfFiles;

    private const SHOW_ALL = 'BT /F1 12 Tf 56 700 Td %s Tj ET';

    /* -------------------------------------------------------------
     | Length of a code
     | ------------------------------------------------------------- */

    #[DataProvider('simpleFontKeys')]
    public function test_a_simple_font_has_one_byte_codes_however_its_cmap_spells_them(string $blocks): void
    {
        $lines = $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, '(NAME \\214)'),
            ['F1' => '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Roman /ToUnicode 100 0 R >>'],
            [100 => $this->pdfCMap($blocks)],
        ));

        $this->assertSame(['NAME fi'], $lines);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function simpleFontKeys(): array
    {
        return [
            'four digits, as gropdf' => ["beginbfrange\n<0020> <007e> <0020>\nendbfrange beginbfchar\n<008c> <00660069>\nendbfchar"],
            'two digits' => ["beginbfrange\n<20> <7e> <0020>\nendbfrange beginbfchar\n<8c> <00660069>\nendbfchar"],
            'both' => ["beginbfrange\n<20> <7e> <0020>\nendbfrange beginbfchar\n<008c> <00660069>\nendbfchar"],
        ];
    }

    public function test_an_identity_font_has_two_byte_codes_however_its_cmap_spells_them(): void
    {
        $this->assertSame(['Hi'], $this->pdfLines($this->compositePage(
            '/Identity-H',
            'beginbfchar <1> <0048> <02> <0069> endbfchar',
            '<00010002>',
        )));
    }

    public function test_codes_of_several_lengths_are_told_apart_by_the_codespace_ranges(): void
    {
        $this->assertSame(['AあAい'], $this->pdfLines($this->compositePage(
            '/90ms-RKSJ-H',
            'begincodespacerange <00> <80> <8140> <9FFC> endcodespacerange'
            . ' beginbfchar <41> <0041> <8140> <3042> <8141> <3044> endbfchar',
            '<418140418141>',
        )));
    }

    public function test_code_length_given_by_an_embedded_encoding_cmap(): void
    {
        // One-byte codes, although the ToUnicode CMap spells them with four digits.
        $lines = $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, '<4869>'),
            ['F1' => '<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+Some /Encoding 101 0 R /ToUnicode 100 0 R >>'],
            [
                100 => $this->pdfCMap('beginbfchar <0048> <0048> <0069> <0069> endbfchar'),
                101 => $this->pdfCMap(
                    'begincodespacerange <00> <FF> endcodespacerange begincidrange <00> <FF> 0 endcidrange',
                ),
            ],
        ));

        $this->assertSame(['Hi'], $lines);
    }

    /* -------------------------------------------------------------
     | Encodings
     | ------------------------------------------------------------- */

    /**
     * @param array<int, string> $objects
     */
    #[DataProvider('encodings')]
    public function test_encoding_of_a_simple_font(string $font, string $shown, string $expected, array $objects = []): void
    {
        $this->assertSame([$expected], $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, $shown),
            ['F1' => "<< /Type /Font {$font} >>"],
            $objects,
        )));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3?: array<int, string>}>
     */
    public static function encodings(): array
    {
        $subset = '/Subtype /Type1 /BaseFont /VTTFWG+LinuxLibertineO /FontDescriptor 100 0 R';
        $embedded = [100 => '<< /Type /FontDescriptor /Flags 4 /FontFile3 101 0 R >>'];

        return [
            'Differences from code 1 (Ghostscript subset)' => [
                $subset . ' /Encoding << /Type /Encoding /Differences [1 /o /f_f_i /c /e /space /L] >>',
                '(\001\002\003\004\005\006)',
                'office L',
                $embedded,
            ],
            'Differences over WinAnsi (dvips, groff)' => [
                '/Subtype /Type1 /BaseFont /Times-Roman'
                . ' /Encoding << /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences [140 /fi /fl] >>',
                '(The of\214cials re\215ect it, d\351j\340)',
                'The officials reflect it, déjà',
            ],
            'Differences in an object of their own, with escaped names' => [
                '/Subtype /TrueType /BaseFont /Arial /Encoding 102 0 R',
                '(1\200 \201)',
                '1€ é',
                [102 => '<< /Type /Encoding /Differences 103 0 R >>', 103 => '[128 /Eu#72o /uni00E9]'],
            ],
            'Differences without a base start from the standard encoding of a Type 1 font' => [
                '/Subtype /Type1 /BaseFont /Times-Roman /Encoding << /Differences [1 /eacute] >>',
                "(l'\\001t\\001)",
                'l’été',
            ],
            'bitmap font of TeX, glyphs named after their code' => [
                '/Subtype /Type3 /FontBBox [0 0 1 1] /FontMatrix [1 0 0 1 0 0] /CharProcs << >>'
                . ' /Encoding << /Type /Encoding /Differences [40 /a40 /a41 43 /a43 48 /a48 /a49 /a50 61 /a61] >>',
                '(1+2=\0502+1\051)',
                '1+2=(2+1)',
            ],
            'MacRoman, no difference' => [
                '/Subtype /Type1 /BaseFont /Helvetica /Encoding << /BaseEncoding /MacRomanEncoding >>',
                '(caf\216 \245 d\216j\210)',
                'café • déjà',
            ],
            'MacRoman' => [
                '/Subtype /Type1 /BaseFont /Helvetica /Encoding /MacRomanEncoding',
                '(Le caf\216 na\225f co\236te d\216j\210)',
                'Le café naïf coûte déjà',
            ],
            'Standard' => [
                '/Subtype /Type1 /BaseFont /Helvetica /Encoding /StandardEncoding',
                '(of\256ce \252quoted\272)',
                'office “quoted”',
            ],
            'Symbol' => [
                '/Subtype /Type1 /BaseFont /Symbol',
                '(a + b \243 p)',
                'α + β ≤ π',
            ],
            'WinAnsi' => [
                '/Subtype /TrueType /BaseFont /Arial /Encoding /WinAnsiEncoding',
                '(5 \200 d\351j\340)',
                '5 € déjà',
            ],
        ];
    }

    public function test_encoding_built_into_a_type_1_font_program(): void
    {
        // pdfTeX: neither /Encoding nor /ToUnicode, ligatures below 0x20.
        $program = "%!PS-AdobeFont-1.1: CMR10 1.00B\n/FontName /CMR10 def\n/Encoding 256 array\n"
            . "0 1 255 {1 index exch /.notdef put} for\n"
            . "dup 12 /fi put\ndup 102 /f put\ndup 105 /i put\ndup 110 /n put\ndup 123 /endash put\ndup 101 /e put\n"
            . "readonly def\ncurrentdict end\ncurrentfile eexec\n\x80\x01\x02";

        $this->assertSame(['fi–ne'], $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, '(\014{ne)'),
            ['F1' => '<< /Type /Font /Subtype /Type1 /BaseFont /TSUHMI+CMR10 /FontDescriptor 100 0 R >>'],
            [
                100 => '<< /Type /FontDescriptor /FontName /TSUHMI+CMR10 /Flags 4 /FontFile 101 0 R >>',
                101 => $this->pdfStream($program),
            ],
        )));
    }

    public function test_the_cmap_comes_before_the_encoding_which_fills_its_holes(): void
    {
        $this->assertSame(['ABé'], $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, '(\001\002\003)'),
            ['F1' => '<< /Type /Font /Subtype /Type1 /BaseFont /AAAAAA+Some /ToUnicode 100 0 R'
                . ' /Encoding << /Differences [1 /x /B /eacute] >> >>'],
            [100 => $this->pdfCMap('beginbfchar <01> <0041> endbfchar')],
        )));
    }

    /* -------------------------------------------------------------
     | Damaged and oversized fonts
     | ------------------------------------------------------------- */

    /**
     * One damaged digit, bounds past the largest integer, the same range a
     * thousand times: neither memory nor time nor the text may suffer.
     */
    #[DataProvider('damagedRanges')]
    public function test_damaged_cmap_ranges_leave_the_text_readable(string $range): void
    {
        $lines = $this->withinLimits(fn (): array => $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, '(Hello World)'),
            ['F1' => '<< /Type /Font /Subtype /TrueType /BaseFont /AAAAAA+Arial /ToUnicode 100 0 R >>'],
            [100 => $this->pdfCMap("beginbfrange {$range} endbfrange beginbfrange <20> <7E> <0020> endbfrange")],
        )));

        $this->assertSame(['Hello World'], $lines);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function damagedRanges(): array
    {
        return [
            'nine digit bound' => ['<00> <2147483648F> <0000>'],
            'three byte range' => ['<000000> <FFFFFF> <0000>'],
            'four byte range' => ['<00000000> <FFFFFFFF> <0000>'],
            'bounds past the largest integer' => ['<FFFFFFFFFFFFFFFFFFFF0> <FFFFFFFFFFFFFFFFFFFFF> <0000>'],
            'the same range over and over' => [str_repeat('<0000> <FFFF> <0000> ', 5000)],
            'last before first' => ['<7E> <20> <0041>'],
        ];
    }

    public function test_many_faces_with_a_full_identity_cmap(): void
    {
        // mPDF writes <0000> <FFFF> <0000> for every face of the document.
        $fonts = [];
        $objects = [];
        $content = '';

        for ($i = 0; $i < 30; $i++) {
            $fonts["F{$i}"] = '<< /Type /Font /Subtype /Type0 /BaseFont /MPDFAA+Face' . $i
                . ' /Encoding /Identity-H /DescendantFonts [99 0 R] /ToUnicode ' . (100 + $i) . ' 0 R >>';
            $objects[100 + $i] = $this->pdfCMap('beginbfrange <0000> <FFFF> <0000> endbfrange');
            $content .= "BT /F{$i} 12 Tf 56 " . (800 - $i * 20) . ' Td <00480069> Tj ET ';
        }

        $lines = $this->withinLimits(fn (): array => $this->pdfLines($this->pdfPage($content, $fonts, $objects)));

        $this->assertSame(array_fill(0, 30, 'Hi'), $lines);
    }

    public function test_many_fonts_with_a_width_for_every_glyph(): void
    {
        $fonts = [];
        $objects = [
            99 => '<< /Type /Font /Subtype /CIDFontType2 /W [0 65535 500] >>',
            100 => $this->pdfCMap('beginbfrange <0000> <FFFF> <0000> endbfrange'),
        ];
        $content = '';

        for ($i = 0; $i < 400; $i++) {
            $fonts["F{$i}"] = '<< /Type /Font /Subtype /Type0 /BaseFont /Face' . $i
                . ' /Encoding /Identity-H /DescendantFonts [99 0 R] /ToUnicode 100 0 R >>';
            $content .= "/F{$i} 12 Tf <0048> Tj ";
        }

        $lines = $this->withinLimits(
            fn (): array => $this->pdfLines($this->pdfPage("BT 0 700 Td {$content} ET", $fonts, $objects)),
        );

        $this->assertSame([str_repeat('H', 400)], $lines);
    }

    #[DataProvider('hostileWidths')]
    public function test_hostile_width_arrays(string $dictionary, string $shown): void
    {
        $lines = $this->withinLimits(fn (): array => $this->pdfLines($this->pdfPage(
            sprintf(self::SHOW_ALL, $shown),
            ['F1' => $dictionary],
            [
                99 => '<< /Type /Font /Subtype /CIDFontType2 /DW 500 /W 98 0 R >>',
                98 => '[-4000000 0 500 -2000000000 0 500 99999999999999999999999.5 1 2 '
                    . str_repeat('0 65535 500 ', 16000) . ']',
                100 => $this->pdfCMap('beginbfrange <0000> <FFFF> <0000> endbfrange'),
            ],
        )));

        $this->assertSame(['Hi'], $lines);
    }

    public function test_a_merged_file_with_large_fonts_on_every_page(): void
    {
        // 40 pages, each with a CJK font of its own: 10 000 entries and
        // widths per page, 400 000 in all.
        $entries = '';
        $widths = '';

        for ($code = 0; $code < 10_000; $code++) {
            $entries .= sprintf("<%04X> <%04X>\n", $code + 1, 0x4E00 + $code);
            $widths .= ' ' . (500 + $code % 500);
        }

        $kids = '';
        $objects = [
            98 => '<< /Type /Font /Subtype /CIDFontType2 /W [0 [' . $widths . ']] >>',
            99 => $this->pdfCMap("beginbfchar\n{$entries}endbfchar"),
        ];

        for ($i = 0; $i < 40; $i++) {
            $objects[100 + $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . ' /Resources << /Font << /F1 ' . (200 + $i) . ' 0 R >> >> /Contents ' . (300 + $i) . ' 0 R >>';
            $objects[200 + $i] = "<< /Type /Font /Subtype /Type0 /BaseFont /Face{$i} /Encoding /Identity-H"
                . ' /DescendantFonts [98 0 R] /ToUnicode 99 0 R >>';
            $objects[300 + $i] = $this->pdfStream('BT /F1 12 Tf 56 700 Td <00010002> Tj ET');
            $kids .= (100 + $i) . ' 0 R ';
        }

        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count 40 >>";

        $lines = $this->withinLimits(fn (): array => $this->pdfLines($this->pdfFile($objects)));

        $this->assertSame(array_fill(0, 40, '一丁'), $lines);
    }

    public function test_a_merged_file_with_thousands_of_fonts(): void
    {
        $kids = '';
        $objects = [];

        for ($page = 0; $page < 600; $page++) {
            $names = '';
            $content = '';

            for ($i = 0; $i < 10; $i++) {
                $number = 10_000 + 10 * $page + $i;
                $objects[$number] = '<< /Type /Font /Subtype /Type1 /BaseFont /ABCDEF+Some /Encoding << /Differences [1 /a] >> >>';
                $names .= "/F{$i} {$number} 0 R ";
                $content .= "/F{$i} 9 Tf (\\001) Tj ";
            }

            $objects[100 + $page] = "<< /Type /Page /Parent 2 0 R /Resources << /Font << {$names} >> >>"
                . ' /Contents ' . (1000 + $page) . ' 0 R >>';
            $objects[1000 + $page] = $this->pdfStream("BT 56 700 Td {$content} ET");
            $kids .= (100 + $page) . ' 0 R ';
        }

        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count 600 >>";

        $lines = $this->withinLimits(fn (): array => $this->pdfLines($this->pdfFile($objects)));

        $this->assertSame(array_fill(0, 600, 'aaaaaaaaaa'), $lines);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hostileWidths(): array
    {
        return [
            'negative and repeated CID ranges' => [
                '<< /Type /Font /Subtype /Type0 /BaseFont /A /Encoding /Identity-H /DescendantFonts [99 0 R] /ToUnicode 100 0 R >>',
                '<00480069>',
            ],
            'first character past the largest integer' => [
                '<< /Type /Font /Subtype /TrueType /BaseFont /Arial /FirstChar 9223372036854775807 /Widths [500 500 500] >>',
                '(Hi)',
            ],
            'widths and differences by the thousand' => [
                '<< /Type /Font /Subtype /TrueType /BaseFont /Arial /FirstChar 0 /Widths [' . str_repeat('500 ', 100000)
                    . '] /Encoding << /Differences [99999999999999999999 /a 72 /H 105 /i '
                    . str_repeat('/x ', 100000) . '] >> >>',
                '(Hi)',
            ],
        ];
    }

    private function compositePage(string $encoding, string $blocks, string $shown): string
    {
        return $this->pdfPage(
            sprintf(self::SHOW_ALL, $shown),
            ['F1' => "<< /Type /Font /Subtype /Type0 /BaseFont /AAAAAA+Some /Encoding {$encoding} /ToUnicode 100 0 R >>"],
            [100 => $this->pdfCMap($blocks)],
        );
    }

    /**
     * Runs $read, and fails when it costs far more than the file is worth.
     *
     * @param  callable(): list<string> $read
     * @return list<string>
     */
    private function withinLimits(callable $read): array
    {
        $limit = (string) ini_get('memory_limit');
        $this->leaveMemory(64);
        $start = microtime(true);

        try {
            $lines = $read();
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertLessThan(5.0, microtime(true) - $start);

        return $lines;
    }
}
