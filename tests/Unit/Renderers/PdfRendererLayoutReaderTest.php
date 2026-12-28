<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use Paperdoc\Tests\Support\ReadsPdfLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reader the layout tests rely on: a page it cannot read must fail,
 * not pass for an empty one.
 */
class PdfRendererLayoutReaderTest extends TestCase
{
    use ReadsPdfLayout;

    private function pdf(string $data): string
    {
        return "1 0 obj\n<< /Type /Pages /Kids [2 0 R] /Count 1 >>\nendobj\n"
            . "2 0 obj\n<< /Type /Page /Contents 3 0 R >>\nendobj\n"
            . "3 0 obj\n<< /Length " . strlen($data) . " /Filter /FlateDecode >>\nstream\n$data\nendstream\nendobj\n";
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lineEnds(): array
    {
        return ['line feed' => ["\n"], 'carriage return' => ["\r"]];
    }

    #[DataProvider('lineEnds')]
    public function test_compressed_data_may_end_with_a_line_end(string $end): void
    {
        for ($i = 0; $i < 20_000; $i++) {
            $text = "Report $i";
            $data = (string) gzcompress("BT\n/F1 12.0 Tf\n40.00 800.00 Td\n($text) Tj\nET\n");

            if (str_ends_with($data, $end)) {
                $this->assertSame([$text], array_column($this->pdfPages($this->pdf($data))[0]['texts'], 'text'));

                return;
            }
        }

        $this->fail('No sample found.');
    }

    public function test_a_page_that_cannot_be_decompressed_is_an_error(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        $this->pdfPages($this->pdf('not deflate data'));
    }
}
