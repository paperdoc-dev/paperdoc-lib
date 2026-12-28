<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Factory;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\Document;
use Paperdoc\Factory\ParserFactory;
use Paperdoc\Parsers\{CsvParser, MarkdownParser, PdfParser};

/**
 * The registry is static: each test needs a process where no parser has
 * been looked up or registered yet, like an application that registers
 * its parsers while booting.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ParserRegistrationTest extends TestCase
{
    private const BUILT_IN = [
        'html', 'htm', 'csv', 'tsv', 'docx', 'doc', 'pdf', 'md', 'markdown', 'mkd', 'mdown',
        'xlsx', 'xls', 'pptx', 'ppt',
    ];

    public function test_a_parser_registered_first_is_added_to_the_built_in_ones(): void
    {
        $custom = $this->parserFor('log');

        ParserFactory::registerParser($custom);

        $this->assertSame($custom, ParserFactory::getParser('server.log'));
        $this->assertInstanceOf(MarkdownParser::class, ParserFactory::getParser('notes.md'));
        $this->assertInstanceOf(CsvParser::class, ParserFactory::getParser('data.csv'));
        $this->assertInstanceOf(PdfParser::class, ParserFactory::getParser('report.pdf'));
        $this->assertSame(self::BUILT_IN, ParserFactory::getSupportedExtensions());
    }

    public function test_a_registered_parser_replaces_the_built_in_one_before_any_lookup(): void
    {
        $custom = $this->parserFor('md');

        ParserFactory::registerParser($custom);

        $this->assertSame($custom, ParserFactory::getParser('notes.md'));
        $this->assertInstanceOf(MarkdownParser::class, ParserFactory::getParser('notes.markdown'));
    }

    public function test_a_registered_parser_replaces_the_built_in_one_after_a_lookup(): void
    {
        $this->assertInstanceOf(MarkdownParser::class, ParserFactory::getParser('notes.md'));

        $custom = $this->parserFor('md');
        ParserFactory::registerParser($custom);

        $this->assertSame($custom, ParserFactory::getParser('notes.md'));
    }

    public function test_the_last_registered_parser_wins(): void
    {
        $last = $this->parserFor('log');

        ParserFactory::registerParser($this->parserFor('log'));
        ParserFactory::registerParser($last);

        $this->assertSame($last, ParserFactory::getParser('server.log'));
    }

    public function test_the_built_in_parsers_are_kept_from_one_lookup_to_the_next(): void
    {
        $first = ParserFactory::getParser('a.csv');

        ParserFactory::registerParser($this->parserFor('log'));

        $this->assertSame($first, ParserFactory::getParser('b.csv'));
    }

    public function test_supported_extensions_include_the_known_ones_a_registered_parser_adds(): void
    {
        $this->assertSame(self::BUILT_IN, ParserFactory::getSupportedExtensions());

        ParserFactory::registerParser($this->parserFor('rtf', 'md'));

        $this->assertSame([...self::BUILT_IN, 'rtf'], ParserFactory::getSupportedExtensions());
    }

    public function test_a_parser_is_found_by_extension_alone(): void
    {
        $custom = $this->parserFor('log');
        ParserFactory::registerParser($custom);

        $this->assertInstanceOf(PdfParser::class, ParserFactory::getParserForExtension('pdf'));
        $this->assertInstanceOf(PdfParser::class, ParserFactory::getParserForExtension('.PDF'));
        $this->assertSame($custom, ParserFactory::getParserForExtension('log'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Aucun parser disponible pour l'extension : .xyz");

        ParserFactory::getParserForExtension('xyz');
    }

    private function parserFor(string ...$extensions): ParserInterface
    {
        return new class (array_values($extensions)) implements ParserInterface {
            /** @param list<string> $extensions */
            public function __construct(private array $extensions) {}

            public function supports(string $extension): bool
            {
                return in_array($extension, $this->extensions, true);
            }

            public function parse(string $filename): DocumentInterface
            {
                return new Document('custom');
            }
        };
    }
}
