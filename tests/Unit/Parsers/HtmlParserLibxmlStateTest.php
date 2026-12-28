<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * The libxml error mode is a setting of the whole process: parsing a file
 * must leave it to the application.
 */
class HtmlParserLibxmlStateTest extends TestCase
{
    use ParsesHtml;

    private bool $initialMode;

    protected function setUp(): void
    {
        $this->initialMode = libxml_use_internal_errors();
    }

    protected function tearDown(): void
    {
        libxml_clear_errors();
        libxml_use_internal_errors($this->initialMode);
    }

    public function test_error_mode_is_restored(): void
    {
        foreach ([false, true] as $mode) {
            libxml_use_internal_errors($mode);

            $this->parseHtml('<html><body><p>unclosed <b>markup</i></x></body>');

            $this->assertSame($mode, libxml_use_internal_errors());
        }
    }

    public function test_errors_of_the_file_are_not_left_behind(): void
    {
        libxml_use_internal_errors(false);

        $this->parseHtml('<html><body><p>unclosed <b>markup</i></x></body>');

        $this->assertSame([], libxml_get_errors());
    }

    public function test_pending_errors_of_the_application_are_kept(): void
    {
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        (new \DOMDocument())->loadXML('<a><b></a>');
        $pending = array_map(fn (\LibXMLError $e): string => $e->message, libxml_get_errors());
        $this->assertNotSame([], $pending);

        $this->parseHtml('<html><body><p>text</p></body></html>');

        $after = array_map(fn (\LibXMLError $e): string => $e->message, libxml_get_errors());
        $this->assertSame($pending, array_slice($after, 0, count($pending)));
    }
}
