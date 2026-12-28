<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Parsers;

use PHPUnit\Framework\TestCase;
use Paperdoc\Tests\Support\ParsesHtml;

/**
 * The source of <script>, <style> and <template> is not document text,
 * wherever the element sits.
 */
class HtmlParserNonContentElementsTest extends TestCase
{
    use ParsesHtml;

    public function test_block_level_scripts_and_styles_are_ignored(): void
    {
        $this->assertSame(
            ['Order confirmed.', 'Enable JavaScript.', 'Footer.'],
            $this->describe($this->elementsOf(
                '<p>Order confirmed.</p>'
                . '<script>window.dataLayer = window.dataLayer || [];</script>'
                . '<style>.promo { color: red; }</style>'
                . '<script type="application/ld+json">{"@type":"Order"}</script>'
                . '<noscript>Enable JavaScript.</noscript>'
                . '<template><p>template-only markup</p><section>and a section</section></template>'
                . '<p>Footer.</p>',
            )),
        );
    }

    public function test_script_in_the_middle_of_a_sentence(): void
    {
        $this->assertSame(
            ['Thank you for your purchase.'],
            $this->describe($this->elementsOf('<p>Thank you<script>track("inline")</script> for your purchase.</p>')),
        );
    }

    public function test_script_in_headings_items_cells_and_wrappers(): void
    {
        $script = '<script>x()</script><style>p{}</style>';

        $this->assertSame(
            ['Title', 'ul[Item]', 'table[Cell | ]', 'Aside'],
            $this->describe($this->elementsOf(
                "<h1>{$script}Title</h1><ul><li>Item{$script}</li></ul>"
                . "<table><tr><td>{$script}Cell</td><td>{$script}</td></tr></table>"
                . "<aside>{$script}Aside</aside>",
            )),
        );
    }

    public function test_comments_are_ignored(): void
    {
        $this->assertSame(
            ['Hello world'],
            $this->describe($this->elementsOf('Hello<!--[if mso]> mso <![endif]--> world<!-- end -->')),
        );
    }
}
