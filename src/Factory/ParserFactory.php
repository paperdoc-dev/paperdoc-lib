<?php

declare(strict_types=1);

namespace Paperdoc\Factory;

use Paperdoc\Contracts\ParserInterface;
use Paperdoc\Parsers\{CsvParser, DocParser, DocxParser, HtmlParser, MarkdownParser, PdfParser, PptParser, PptxParser, XlsParser, XlsxParser};

class ParserFactory
{
    /**
     * Extensions getSupportedExtensions() asks the parsers about: the ones
     * the built-in parsers read, then the other formats the library has a
     * name for, which only a registered parser can read.
     */
    private const KNOWN_EXTENSIONS = [
        'html', 'htm', 'csv', 'tsv', 'docx', 'doc', 'pdf', 'md', 'markdown', 'mkd', 'mdown',
        'xlsx', 'xls', 'pptx', 'ppt',
        'odt', 'ods', 'odp', 'rtf', 'txt',
    ];

    /** @var list<ParserInterface> registered parsers, the latest first */
    private static array $custom = [];

    /** @var list<ParserInterface>|null built-in parsers, created by the first lookup */
    private static ?array $builtIn = null;

    /**
     * Registered parsers come first, whether they were registered before or
     * after the first lookup: like registerRenderer(), registerParser()
     * replaces a built-in for the extensions the new parser supports.
     *
     * @return list<ParserInterface>
     */
    private static function getParsers(): array
    {
        self::$builtIn ??= [
            new HtmlParser(),
            new CsvParser(),
            new DocxParser(),
            new DocParser(),
            new PdfParser(),
            new MarkdownParser(),
            new XlsxParser(),
            new XlsParser(),
            new PptxParser(),
            new PptParser(),
        ];

        return [...self::$custom, ...self::$builtIn];
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function getParser(string $filename): ParserInterface
    {
        return self::getParserForExtension(pathinfo($filename, PATHINFO_EXTENSION));
    }

    /**
     * The parser of a format named by its extension, for a file whose own
     * name does not tell it (an upload stored as `/tmp/phpAbC123`).
     *
     * @param string $extension with or without its leading dot
     *
     * @throws \InvalidArgumentException
     */
    public static function getParserForExtension(string $extension): ParserInterface
    {
        $extension = strtolower(ltrim($extension, '.'));

        foreach (self::getParsers() as $parser) {
            if ($parser->supports($extension)) {
                return $parser;
            }
        }

        throw new \InvalidArgumentException("Aucun parser disponible pour l'extension : .{$extension}");
    }

    public static function registerParser(ParserInterface $parser): void
    {
        array_unshift(self::$custom, $parser);
    }

    /**
     * The known extensions at least one parser supports. A parser can only
     * be asked about a given extension: one registered for an extension of
     * its own is used by getParser() but does not show here.
     *
     * @return string[]
     */
    public static function getSupportedExtensions(): array
    {
        $parsers = self::getParsers();
        $extensions = [];

        foreach (self::KNOWN_EXTENSIONS as $extension) {
            foreach ($parsers as $parser) {
                if ($parser->supports($extension)) {
                    $extensions[] = $extension;
                    break;
                }
            }
        }

        return $extensions;
    }
}
