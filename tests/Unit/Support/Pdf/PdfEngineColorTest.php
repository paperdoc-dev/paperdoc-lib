<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\PdfEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PdfEngineColorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function colors(): iterable
    {
        yield 'long form' => ['#336699', '0.20 0.40 0.60'];
        yield 'no hash' => ['336699', '0.20 0.40 0.60'];
        yield 'short form' => ['#FFF', '1.00 1.00 1.00'];
        yield 'short form, distinct channels' => ['#369', '0.20 0.40 0.60'];
        yield 'alpha dropped' => ['#33669980', '0.20 0.40 0.60'];
        yield 'functional' => ['rgb(255, 0, 0)', '1.00 0.00 0.00'];
        yield 'name' => ['red', '1.00 0.00 0.00'];
        yield 'not a colour' => ['nonsense', '0.00 0.00 0.00'];
        yield 'empty' => ['', '0.00 0.00 0.00'];
    }

    #[DataProvider('colors')]
    public function test_every_colour_operand_accepts_the_notations_of_the_model(string $color, string $components): void
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);

        $engine->drawPageBackgroundColor($color);
        $engine->drawRect(10, 10, 20, 20, $color, $color);
        $engine->drawHorizontalLine(10, 50, 20, 1, $color);
        $engine->drawWatermarkText('DRAFT', 'Helvetica', 40, $color, 0.5, 45);
        $engine->setTextDecorations(highlight: $color);
        $engine->writeWrappedText('text', r: 0.5, g: 0.5, b: 0.5);

        $content = PdfEngineFixtures::pageContent($engine->output());

        // Page background, rectangle, watermark, highlight.
        $this->assertSame(4, substr_count($content, "{$components} rg\n"));
        // Rectangle border, horizontal line.
        $this->assertMatchesRegularExpression('/' . preg_quote($components, '/') . ' RG\n10\.00 10\.00 20\.00 20\.00 re\nB\n/', $content);
        $this->assertStringContainsString("{$components} RG\n1.00 w\n", $content);
    }
}
