<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use Paperdoc\Document\Image;
use Paperdoc\Tests\Support\BuildsPdfFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Images of a page: which ones, and what becomes of their samples.
 */
class PdfParserImagesTest extends TestCase
{
    use BuildsPdfFiles;

    /**
     * @param list<string>       $expected colour of the pixels, row after row
     * @param array<int, string> $objects
     */
    #[DataProvider('samples')]
    public function test_samples_become_a_png(string $dictionary, string $samples, array $expected, array $objects = []): void
    {
        $images = $this->imagesOf($this->pageWithImage($dictionary, (string) gzcompress($samples), $objects));

        $this->assertCount(1, $images);
        $this->assertSame('image/png', $images[0]->getMimeType());

        $picture = imagecreatefromstring((string) $images[0]->getData());
        $this->assertNotFalse($picture);

        $colors = [];

        for ($y = 0; $y < imagesy($picture); $y++) {
            for ($x = 0; $x < imagesx($picture); $x++) {
                $color = imagecolorsforindex($picture, (int) imagecolorat($picture, $x, $y));
                $colors[] = sprintf('%02x%02x%02x', $color['red'], $color['green'], $color['blue']);
            }
        }

        $this->assertSame($expected, $colors);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3?: array<int, string>}>
     */
    public static function samples(): array
    {
        $rgb = '/Width 2 /Height 2 /BitsPerComponent 8 /ColorSpace /DeviceRGB';
        $four = ['ff0000', '00ff00', '0000ff', 'ffffff'];
        $data = "\xFF\0\0\0\xFF\0\0\0\xFF\xFF\xFF\xFF";
        $black = '000000';
        $white = 'ffffff';

        return [
            'RGB' => [$rgb, $data, $four],
            'RGB, line end after the data' => [$rgb, $data . "\n", $four],
            'PNG predictor' => [
                $rgb . ' /DecodeParms << /Predictor 15 /Colors 3 /Columns 2 >>',
                "\x01\xFF\0\0\x01\xFF\0" . "\x00\0\0\xFF\xFF\xFF\xFF",
                $four,
            ],
            'TIFF predictor' => [
                $rgb . ' /DecodeParms [<< /Predictor 2 /Colors 3 /Columns 2 >>]',
                "\xFF\0\0\x01\xFF\0" . "\0\0\xFF\xFF\xFF\0",
                $four,
            ],
            'one bit' => [
                '/Width 9 /Height 2 /BitsPerComponent 1 /ColorSpace /DeviceGray',
                "\xAA\x80\x55\x00",
                [...array_merge(...array_fill(0, 4, [$white, $black])), $white, ...array_merge(...array_fill(0, 4, [$black, $white])), $black],
            ],
            'mask' => ['/Width 2 /Height 1 /ImageMask true', "\x40", [$black, $white]],
            'mask, the other way round' => ['/Width 2 /Height 1 /ImageMask true /Decode [1 0]', "\x40", [$white, $black]],
            'palette' => [
                '/Width 3 /Height 1 /BitsPerComponent 4 /ColorSpace [/Indexed /DeviceRGB 2 <FF0000 00FF00 0000FF>]',
                "\x01\x20",
                ['ff0000', '00ff00', '0000ff'],
            ],
            'palette in a stream, over a profile' => [
                '/Width 2 /Height 1 /BitsPerComponent 8 /ColorSpace [/Indexed [/ICCBased 101 0 R] 1 102 0 R]',
                "\x01\x00",
                ['0a0b0c', '010203'],
                [
                    101 => "<< /N 3 /Length 1 >>\nstream\nx\nendstream",
                    102 => "<< /Length 6 >>\nstream\n\x01\x02\x03\x0A\x0B\x0C\nendstream",
                ],
            ],
            'grey profile' => [
                '/Width 2 /Height 1 /BitsPerComponent 8 /ColorSpace [/ICCBased 101 0 R]',
                "\x80\x10",
                ['808080', '101010'],
                [101 => "<< /N 1 /Length 1 >>\nstream\nx\nendstream"],
            ],
        ];
    }

    #[DataProvider('impossibleImages')]
    public function test_impossible_images_are_left_out(string $dictionary, string $samples): void
    {
        $file = $this->pageWithImage($dictionary, (string) gzcompress($samples));

        $this->assertSame([], $this->imagesOf($file));
        $this->assertSame(['Caption'], $this->pdfLines($file));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function impossibleImages(): array
    {
        return [
            'no depth' => ['/Width 1 /Height 2000000000 /BitsPerComponent 0 /ColorSpace /DeviceGray', ''],
            'depth unheard of' => ['/Width 8 /Height 1 /BitsPerComponent 7 /ColorSpace /DeviceGray', 'aaaaaaa'],
            'samples missing' => ['/Width 100 /Height 100 /BitsPerComponent 8 /ColorSpace /DeviceGray', 'aaaa'],
            'larger than any memory' => ['/Width 9999999 /Height 9999999 /BitsPerComponent 8 /ColorSpace /DeviceRGB', 'a'],
            'CMYK samples' => ['/Width 1 /Height 1 /BitsPerComponent 8 /ColorSpace /DeviceCMYK', "\0\0\0\0"],
            'palette lost' => ['/Width 1 /Height 1 /BitsPerComponent 8 /ColorSpace [/Indexed /DeviceRGB 1 99 0 R]', "\0"],
        ];
    }

    public function test_jpeg_wrapped_in_another_filter(): void
    {
        $file = $this->pdfOfImages(
            ['/Im0' => [10, '<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /Filter [/FlateDecode /DCTDecode]', (string) gzcompress("\xFF\xD8jpeg")]],
            ['/Im0 Do'],
        );

        $images = $this->imagesOf($file);

        $this->assertCount(1, $images);
        $this->assertSame(['image/jpeg', "\xFF\xD8jpeg"], [$images[0]->getMimeType(), $images[0]->getData()]);
    }

    public function test_a_page_has_the_images_it_draws(): void
    {
        $image = '<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /BitsPerComponent 8 /ColorSpace /DeviceGray /Filter /FlateDecode';
        // Both pages share the resources that list the three images.
        $file = $this->pdfOfImages([
            '/Im0' => [10, $image, (string) gzcompress("\x00")],
            '/Im1' => [11, $image, (string) gzcompress("\x7F")],
            '/Im2' => [12, $image, (string) gzcompress("\xFF")],
        ], ['q /Im1 Do Q /Im0 Do /Im1 Do', 'BT /F1 12 Tf 72 700 Td (No image) Tj ET']);

        $sections = $this->parsePdf($file)->getSections();
        $counts = array_map(static fn ($section): int => count(array_filter(
            $section->getElements(),
            static fn ($element): bool => $element instanceof Image,
        )), $sections);

        $this->assertSame([2, 0], $counts);
    }

    public function test_samples_are_never_read_as_text(): void
    {
        $file = $this->pageWithImage(
            '/Width 44 /Height 1 /BitsPerComponent 8 /ColorSpace /DeviceGray',
            (string) gzcompress('BT /F1 12 Tf 72 700 Td (PIXELS) Tj ET       '),
        );

        $this->assertSame(['Caption'], $this->pdfLines($file));
    }

    /**
     * @param array<int, string> $objects
     */
    private function pageWithImage(string $dictionary, string $data, array $objects = []): string
    {
        return $this->pdfOfImages(
            ['/Im0' => [10, "<< /Type /XObject /Subtype /Image {$dictionary} /Filter /FlateDecode", $data]],
            ['q 100 0 0 100 72 500 cm /Im0 Do Q BT /F1 12 Tf 72 700 Td (Caption) Tj ET'],
            $objects,
        );
    }

    /**
     * @param array<string, array{int, string, string}> $images name → number, start of the dictionary, data
     * @param list<string>                              $pages  content of each
     * @param array<int, string>                        $objects
     */
    private function pdfOfImages(array $images, array $pages, array $objects = []): string
    {
        $names = '';

        foreach ($images as $name => [$number, $dictionary, $data]) {
            $names .= "{$name} {$number} 0 R ";
            $objects[$number] = "{$dictionary} /Length " . strlen($data) . " >>\nstream\n{$data}\nendstream";
        }

        $objects[5] = '<< /Font << /F1 ' . self::PDF_HELVETICA . " >> /XObject << {$names} >> >>";
        $kids = '';

        foreach ($pages as $i => $content) {
            $page = 20 + 2 * $i;
            $kids .= "{$page} 0 R ";
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources 5 0 R /Contents ' . ($page + 1) . ' 0 R >>';
            $objects[$page + 1] = $this->pdfStream($content);
        }

        return $this->pdfFile([2 => "<< /Type /Pages /Kids [{$kids}] /Count " . count($pages) . ' >>'] + $objects);
    }

    /**
     * @return list<Image>
     */
    private function imagesOf(string $pdf): array
    {
        $images = [];

        foreach ($this->parsePdf($pdf)->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Image) {
                    $images[] = $element;
                }
            }
        }

        return $images;
    }
}
