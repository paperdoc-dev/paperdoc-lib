<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Table;
use Paperdoc\Parsers\CsvParser;
use Paperdoc\Support\DocumentManager;

/**
 * Which delimiter a file is split on, and that the one chosen for a file
 * stays with that file: ParserFactory keeps a single parser per process.
 */
class CsvParserDelimiterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_csv_delimiter_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function test_tab_of_a_tsv_does_not_leak_into_the_next_csv(): void
    {
        $csv = $this->file('people.csv', "name,city\nAlice,Paris\n");
        $tsv = $this->file('export.tsv', "sku\tqty\nA1\t3\n");
        $parser = new CsvParser();

        $this->assertSame([['name', 'city'], ['Alice', 'Paris']], $this->rows($parser, $csv));
        $this->assertSame([['sku', 'qty'], ['A1', '3']], $this->rows($parser, $tsv));
        $this->assertSame([['name', 'city'], ['Alice', 'Paris']], $this->rows($parser, $csv));
    }

    public function test_tab_of_a_tsv_does_not_leak_through_the_facade(): void
    {
        $csv = $this->file('people.csv', "name,city\nAlice,Paris\n");
        $tsv = $this->file('export.tsv', "sku\tqty\nA1\t3\n");

        DocumentManager::open($tsv, ['ocr' => false]);
        $document = DocumentManager::open($csv, ['ocr' => false]);

        $this->assertSame([['name', 'city'], ['Alice', 'Paris']], $this->rowsOf($document));
    }

    public function test_configured_delimiter_survives_a_tsv(): void
    {
        $csv = $this->file('data.csv', "a;b\n1;2\n");
        $tsv = $this->file('data.tsv', "a;b\tc\n");
        $parser = (new CsvParser())->setDelimiter(';');

        $this->assertSame([['a;b', 'c']], $this->rows($parser, $tsv));
        $this->assertSame([['a', 'b'], ['1', '2']], $this->rows($parser, $csv));
    }

    /**
     * @param list<list<string>> $expected
     */
    #[DataProvider('files')]
    public function test_delimiter_of_a_file(string $content, array $expected): void
    {
        $this->assertSame($expected, $this->rows(new CsvParser(), $this->file('data.csv', $content)));
    }

    /**
     * @return iterable<string, array{string, list<list<string>>}>
     */
    public static function files(): iterable
    {
        yield 'semicolon, decimal commas' => [
            "Produit;Prix;Stock\n\"Widget; A\";29,99;150\nWidget B;49,99;75\n",
            [['Produit', 'Prix', 'Stock'], ['Widget; A', '29,99', '150'], ['Widget B', '49,99', '75']],
        ];
        yield 'semicolon after a byte order mark' => ["\xEF\xBB\xBFa;b\n1;2\n", [['a', 'b'], ['1', '2']]];
        yield 'pipe' => ["id|name|city\n1|Alice|Paris\n", [['id', 'name', 'city'], ['1', 'Alice', 'Paris']]];
        yield 'tab' => ["id\tname\n1\tAlice\n", [['id', 'name'], ['1', 'Alice']]];
        yield 'blank lines are not evidence' => ["a;b\n\n1;2\n", [['a', 'b'], [''], ['1', '2']]];

        // The comma wins as soon as it splits the file regularly, however
        // many of the other characters the text holds.
        yield 'comma' => ["a,b,c\n1,2,3\n", [['a', 'b', 'c'], ['1', '2', '3']]];
        yield 'comma, semicolons in a column' => ["1,a;b;c\n2,d;e;f\n", [['1', 'a;b;c'], ['2', 'd;e;f']]];
        yield 'comma, one line' => ["total,12;34;56\n", [['total', '12;34;56']]];
        yield 'comma, pipes in a column' => ["x,p|q|r\ny,s|t|u\n", [['x', 'p|q|r'], ['y', 's|t|u']]];
        yield 'comma, semicolons in every line' => [
            "id,langs (fr;en;de)\n1,fr;en;de\n2,es;it;pt\n",
            [['id', 'langs (fr;en;de)'], ['1', 'fr;en;de'], ['2', 'es;it;pt']],
        ];
        yield 'comma, uneven rows' => ["Report\na,b,c\n1,2,3\n", [['Report'], ['a', 'b', 'c'], ['1', '2', '3']]];

        // Meant as a comma file here, but nothing tells it from a semicolon
        // file with commas in its texts: setDelimiter(',') settles it.
        yield 'uneven commas, one semicolon in every row' => [
            "1,a;b\n2,c;d,x\n3,e;f\n",
            [['1,a', 'b'], ['2,c', 'd,x'], ['3,e', 'f']],
        ];

        yield 'one column' => ["name\nAlice\nBob\n", [['name'], ['Alice'], ['Bob']]];
        yield 'one column, some semicolons' => ["name\nAlice; Bob\nCarol\n", [['name'], ['Alice; Bob'], ['Carol']]];
        yield 'one column, quoted semicolons' => ["\"a;b\"\n\"c;d\"\n", [['a;b'], ['c;d']]];
    }

    public function test_configured_delimiter_is_not_second_guessed(): void
    {
        $path = $this->file('data.csv', "a;b\n1;2\n");

        $this->assertSame([['a;b'], ['1;2']], $this->rows((new CsvParser())->setDelimiter(','), $path));
    }

    public function test_configured_comma_reads_an_uneven_file(): void
    {
        $path = $this->file('data.csv', "1,a;b\n2,c;d,x\n3,e;f\n");

        $this->assertSame(
            [['1', 'a;b'], ['2', 'c;d', 'x'], ['3', 'e;f']],
            $this->rows((new CsvParser())->setDelimiter(','), $path),
        );
    }

    public function test_detected_delimiter_stays_with_its_file(): void
    {
        $parser = new CsvParser();

        $this->assertSame([['a', 'b'], ['1', '2']], $this->rows($parser, $this->file('one.csv', "a;b\n1;2\n")));
        $this->assertSame([['a', 'b;c'], ['1', '2;3']], $this->rows($parser, $this->file('two.csv', "a,b;c\n1,2;3\n")));
    }

    private function file(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * @return list<list<string>>
     */
    private function rows(CsvParser $parser, string $path): array
    {
        return $this->rowsOf($parser->parse($path));
    }

    /**
     * @return list<list<string>>
     */
    private function rowsOf(\Paperdoc\Contracts\DocumentInterface $document): array
    {
        $table = $document->getSections()[0]->getElements()[0];
        self::assertInstanceOf(Table::class, $table);
        $rows = [];

        foreach ($table->getRows() as $row) {
            $rows[] = array_map(static fn ($cell): string => $cell->getPlainText(), array_values($row->getCells()));
        }

        return $rows;
    }
}
