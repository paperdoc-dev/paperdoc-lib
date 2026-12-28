<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support\Pdf;

use Paperdoc\Support\Pdf\PdfObjects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PdfObjectsTest extends TestCase
{
    /* -------------------------------------------------------------
     | Objects and streams
     | ------------------------------------------------------------- */

    public function test_an_object_without_its_delimiters(): void
    {
        $objects = new PdfObjects("%PDF-1.4\n1 0 obj\n<< /A 1 >>\nendobj\n2 0 obj 42 endobj 3 0 obj[1 2]endobj");

        $this->assertSame('<< /A 1 >>', $objects->text(1));
        $this->assertSame('42', $objects->text(2));
        $this->assertSame('[1 2]', $objects->text(3));
        $this->assertSame('', $objects->text(4));
        $this->assertFalse($objects->has(4));
        $this->assertFalse($objects->isStream(1));
    }

    #[DataProvider('streams')]
    public function test_where_a_stream_ends(string $file, string $expected): void
    {
        $objects = new PdfObjects($file . "\n9 0 obj\n(after)\nendobj\n");

        $this->assertTrue($objects->isStream(1));
        $this->assertSame($expected, $objects->rawStream(1));
        $this->assertSame('(after)', $objects->text(9));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function streams(): array
    {
        $text = 'see endstream endobj 9 0 obj << >> trailer';
        $length = strlen($text);

        return [
            'length given' => ["1 0 obj\n<< /Length {$length} >>\nstream\n{$text}\nendstream\nendobj", $text],
            'length given further on' => [
                "1 0 obj\n<< /Length 2 0 R >>\nstream\r\n{$text}\r\nendstream\nendobj\n2 0 obj\n{$length}\nendobj",
                $text,
            ],
            'no length' => ["1 0 obj\n<< >>\nstream\nabc\nendstream\nendobj", 'abc'],
            'wrong length' => ["1 0 obj\n<< /Length 1 >>\nstream\nabc\r\nendstream\nendobj", 'abc'],
            'length past the end of the file' => ["1 0 obj\n<< /Length 99999 >>\nstream\nabc\nendstream\nendobj", 'abc'],
            'length and nothing else' => ["1 0 obj\n<< /Length 3 >>\nstream\nabcendobj", 'abc'],
            'damaged keyword' => ["1 0 obj\n<< /Length 3 >>\nstream\nabc\nendstre\x01m\nendobj", 'abc'],
            'neither length nor end, before another stream' => [
                "1 0 obj\n<< >>\nstream\nabc\nendobj\n3 0 obj\n<< >>\nstream\ndef\nendstream\nendobj",
                'abc',
            ],
            'neither length nor end' => ["1 0 obj\n<< >>\nstream\nabc\nendobj", "abc\n"],
        ];
    }

    public function test_an_object_that_is_never_closed(): void
    {
        $objects = new PdfObjects("1 0 obj\n<< /A 1 >>\n2 0 obj\n<< /B 2 >>\nxref\n0 1\ntrailer << /Root 1 0 R >>\n3 0 obj\n<< /C");

        $this->assertSame('<< /A 1 >>', $objects->text(1));
        $this->assertSame('<< /B 2 >>', $objects->text(2));
        $this->assertSame('<< /C', $objects->text(3));
    }

    public function test_the_definition_written_last_counts(): void
    {
        $packed = $this->objectStream([5 => '(packed)', 6 => '(packed)', 7 => '(packed)']);
        $objects = new PdfObjects(
            "5 0 obj\n(old)\nendobj\n8 0 obj\n{$packed}\nendobj\n6 0 obj\n(new)\nendobj\n",
        );

        $this->assertSame('(packed)', $objects->text(5));
        $this->assertSame('(new)', $objects->text(6));
        $this->assertSame('(packed)', $objects->text(7));
    }

    public function test_object_stream_whose_table_overlaps(): void
    {
        $body = str_repeat('a', 100_000);
        $table = '';

        for ($i = 0; $i < 2000; $i++) {
            $table .= (10 + $i) . ($i % 2 === 0 ? ' 0 ' : ' 100000 ');
        }

        $data = (string) gzcompress($table . $body);
        $before = memory_get_usage();
        $objects = new PdfObjects(
            '1 0 obj << /Type /ObjStm /N 2000 /First ' . strlen($table) . ' /Filter /FlateDecode /Length ' . strlen($data)
            . " >>\nstream\n{$data}\nendstream endobj",
        );

        $this->assertSame(100_000, strlen($objects->text(10)));
        $this->assertLessThan(5_000_000, memory_get_usage() - $before);
    }

    #[DataProvider('hostileFiles')]
    public function test_reading_takes_a_time_in_proportion_to_the_file(string $file): void
    {
        $start = hrtime(true);
        $objects = new PdfObjects($file);
        $objects->pages();
        $objects->entries($file);

        $this->assertLessThan(3.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileFiles(): array
    {
        $many = static fn (string $format): string => implode('', array_map(
            static fn (int $i): string => sprintf($format, $i),
            range(1, 40_000),
        ));

        return [
            'headers that share one end' => [$many("%d 0 obj\n") . 'endobj'],
            'objects without an end' => [$many("%d 0 obj << /A (b) >>\n")],
            'streams without an end' => [$many("%d 0 obj << >>\nstream\n")],
            'nested dictionaries' => [str_repeat('<<', 200_000)],
            'nested strings' => ['1 0 obj << /A ' . str_repeat('(', 200_000) . ' >> endobj'],
            'line ends' => ['1 0 obj ' . str_repeat("\n", 500_000)],
            'digits' => [str_repeat('1', 500_000) . ' 0 obj'],
        ];
    }

    /* -------------------------------------------------------------
     | Values
     | ------------------------------------------------------------- */

    public function test_entries_of_a_dictionary(): void
    {
        $objects = new PdfObjects("7 0 obj\n[ 1 0 R (a ] b) ]\nendobj\n8 0 obj\n7 0 R\nendobj");

        $entries = $objects->entries(
            "<< /Name/Value /Empty() % a /Comment 1\n /Array [ /A << /B [ ] >> (]) ] /Dict<< /Name /Other >>/Ref 8 0 R"
            . '/Text (a >> \\) (b) /C 2) /Hex <41 42> /Number -1.5 /Last null >>',
        );

        $this->assertSame([
            'Name' => '/Value',
            'Empty' => '()',
            'Array' => '[ /A << /B [ ] >> (]) ]',
            'Dict' => '<< /Name /Other >>',
            'Ref' => '8 0 R',
            'Text' => '(a >> \\) (b) /C 2)',
            'Hex' => '<41 42>',
            'Number' => '-1.5',
            'Last' => 'null',
        ], $entries);
        $this->assertSame('a >> ) (b) /C 2', $objects->string($entries['Text']));
        $this->assertSame('AB', $objects->string($entries['Hex']));
        $this->assertNull($objects->string($entries['Dict']));
        $this->assertSame([1], $objects->references($entries['Ref']));
        $this->assertSame(['', '(a ] b)'], $objects->items($entries['Ref']));
    }

    public function test_references_that_go_round_in_circles(): void
    {
        $objects = new PdfObjects("1 0 obj\n2 0 R\nendobj\n2 0 obj\n1 0 R\nendobj");

        $this->assertSame('', $objects->resolve('1 0 R'));
        $this->assertSame([], $objects->entries('1 0 R'));
    }

    /* -------------------------------------------------------------
     | Trailer and pages
     | ------------------------------------------------------------- */

    #[DataProvider('trailers')]
    public function test_encryption_is_told_by_the_trailer(string $file, bool $expected): void
    {
        $this->assertSame($expected, (new PdfObjects($file))->isEncrypted());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function trailers(): array
    {
        $security = "5 0 obj\n<< /Filter /Standard /V 2 /O (x) /U (y) >>\nendobj\n";

        return [
            'trailer' => ["{$security}trailer << /Root 1 0 R /Encrypt 5 0 R >>", true],
            'encryption dictionary in the trailer' => ['trailer<</Encrypt<</Filter/Standard>>/Root 1 0 R>>', true],
            'cross reference stream' => [
                "{$security}6 0 obj << /Type /XRef /Root 1 0 R /Encrypt 5 0 R /Length 1 >>\nstream\nx\nendstream endobj",
                true,
            ],
            'trailer lost' => [$security, true],
            'plain' => ['trailer << /Root 1 0 R >>', false],
            'mentioned in a text' => [
                "4 0 obj << /Length 30 >>\nstream\n(The /Encrypt 5 0 R entry) Tj  \nendstream endobj trailer << /Root 1 0 R >>",
                false,
            ],
        ];
    }

    public function test_the_last_trailer_counts(): void
    {
        $objects = new PdfObjects(
            "1 0 obj << /Title (Old) >> endobj 2 0 obj << /Title (New) >> endobj\n"
            . "trailer << /Info 1 0 R >>\nstartxref\n0\n%%EOF\ntrailer << /Info 2 0 R >>\nstartxref\n0\n%%EOF",
        );

        $this->assertSame(['Title' => '(New)'], $objects->information());
    }

    public function test_pages_follow_the_tree(): void
    {
        $objects = new PdfObjects($this->pageTree('[5 0 R 4 0 R]', '[13 0 R 12 0 R 5 0 R]', '[11 0 R 11 0 R]'));

        // 10 has been removed from the document.
        $this->assertSame([13, 12, 11], $objects->pages());
    }

    public function test_pages_missing_from_a_broken_tree_are_found(): void
    {
        $this->assertSame([12, 10, 11, 13], (new PdfObjects($this->pageTree('[5 0 R 99 0 R]', '[12 0 R]', '[]')))->pages());
        $this->assertSame([10, 11, 12, 13], (new PdfObjects($this->pageTree('', '', '')))->pages());
    }

    private function pageTree(string $root, string $left, string $right): string
    {
        $file = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids {$root} >> endobj\n"
            . "5 0 obj << /Type /Pages /Kids {$left} >> endobj\n4 0 obj << /Type /Pages /Kids 6 0 R >> endobj\n6 0 obj {$right} endobj\n";

        foreach ([10, 11, 12, 13] as $page) {
            $file .= "{$page} 0 obj << /Type /Page /MediaBox [0 0 1 1] >> endobj\n";
        }

        return $file . 'trailer << /Root 1 0 R >>';
    }

    /**
     * @param array<int, string> $contained
     */
    private function objectStream(array $contained): string
    {
        $table = '';
        $body = '';

        foreach ($contained as $number => $value) {
            $table .= "{$number} " . strlen($body) . ' ';
            $body .= $value . ' ';
        }

        return '<< /Type /ObjStm /N ' . count($contained) . ' /First ' . strlen($table) . ' /Length '
            . strlen($table . $body) . " >>\nstream\n{$table}{$body}\nendstream";
    }
}
