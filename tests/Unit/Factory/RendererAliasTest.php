<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Factory;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Paperdoc\Factory\DocumentFactory;
use Paperdoc\Renderers\{HtmlRenderer, MarkdownRenderer, PdfRenderer};

/**
 * The extensions the parsers read under a second name are accepted as a
 * target too.
 */
class RendererAliasTest extends TestCase
{
    /** @param class-string $expected */
    #[TestWith(['htm', HtmlRenderer::class])]
    #[TestWith(['HTM', HtmlRenderer::class])]
    #[TestWith(['mkd', MarkdownRenderer::class])]
    #[TestWith(['mdown', MarkdownRenderer::class])]
    public function test_extension_aliases_reach_their_renderer(string $format, string $expected): void
    {
        $this->assertInstanceOf($expected, DocumentFactory::getRenderer($format));
    }

    /**
     * CsvRenderer writes commas unless told otherwise: a .tsv holding
     * comma-separated values would be worse than an error.
     */
    public function test_tsv_is_not_an_alias_of_csv(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Format non supporté : tsv');

        DocumentFactory::getRenderer('tsv');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_alias_follows_the_registered_renderers(): void
    {
        DocumentFactory::registerRenderer('html', MarkdownRenderer::class);
        $this->assertInstanceOf(MarkdownRenderer::class, DocumentFactory::getRenderer('htm'));

        DocumentFactory::registerRenderer('htm', PdfRenderer::class);
        $this->assertInstanceOf(PdfRenderer::class, DocumentFactory::getRenderer('htm'));
        $this->assertInstanceOf(MarkdownRenderer::class, DocumentFactory::getRenderer('html'));
    }
}
