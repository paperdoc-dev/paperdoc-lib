<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\PdfEngine;
use PHPUnit\Framework\TestCase;

/**
 * PDF numbers use a full stop whatever the locale of the host process:
 * "40,00 770,69 Td" is four operands and an error, not two numbers.
 */
class PdfEngineNumberFormatTest extends TestCase
{
    private string $locale;

    protected function setUp(): void
    {
        $this->locale = (string) setlocale(LC_NUMERIC, '0');
    }

    protected function tearDown(): void
    {
        setlocale(LC_NUMERIC, $this->locale);
    }

    public function test_output_is_the_same_under_a_decimal_comma_locale(): void
    {
        $date = new \DateTimeImmutable('2026-01-02 03:04:05');
        $reference = $this->drawEverything($date);

        $locale = setlocale(LC_NUMERIC, 'fr_FR.UTF-8', 'fr_FR.utf8', 'de_DE.UTF-8', 'de_DE.utf8', 'fr_FR', 'de_DE');

        if ($locale === false || sprintf('%.1f', 1.5) !== '1,5') {
            $this->markTestSkipped('No decimal-comma locale is installed.');
        }

        $this->assertSame($reference, $this->drawEverything($date));
    }

    /**
     * Most machines (CI included) only ship C and POSIX, where the test
     * above cannot run: `%f` follows the locale, `%F` never does.
     */
    public function test_the_engine_never_uses_the_locale_aware_conversion(): void
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass(PdfEngine::class))->getFileName());

        $this->assertDoesNotMatchRegularExpression('/%[-+ 0-9.]*[feEgG]\b/', $source);
    }

    private function drawEverything(\DateTimeInterface $date): string
    {
        $engine = new PdfEngine();
        $engine->setCompression(false);
        $engine->setCreationDate($date);
        $engine->drawPageBackgroundColor('#FAFAFA');
        $engine->drawWatermarkText('DRAFT', 'Helvetica', 60, '#CCCCCC', 0.35, 45);
        $engine->setTextDecorations(underline: true, strikethrough: true, highlight: '#FFFF00');
        $engine->beginLink('https://example.org/');
        $engine->writeWrappedText(str_repeat('justified text ', 30), align: 'justify', letterSpacing: 0.25);
        $engine->endLink();
        $engine->registerAnchor('here');
        $engine->beginLink(null, 'here');
        $engine->writeWrappedText('internal link');
        $engine->endLink();
        $engine->addOutlineEntry(1, 'Chapter');
        $engine->drawColoredLine(40, 300, 200.5, 300.25, 0.75, 0.1, 0.2, 0.3);

        return $engine->output();
    }
}
