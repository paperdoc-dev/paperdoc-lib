<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\Section;
use Paperdoc\Document\Style\PageSetup;
use Paperdoc\Enum\PageSize;
use Paperdoc\Exceptions\InvalidDocumentException;
use Paperdoc\Factory\DocumentHydrator;

/**
 * landscape() and portrait() turn the page according to its orientation
 * flag, which therefore has to match its dimensions.
 */
class PageOrientationTest extends TestCase
{
    /** @return iterable<string, array{PageSetup, float, float, string}> */
    public static function setups(): iterable
    {
        yield 'wide page' => [PageSetup::custom(800, 600), 800, 600, 'landscape'];
        yield 'wide page turned to landscape' => [PageSetup::custom(800, 600)->landscape(), 800, 600, 'landscape'];
        yield 'wide page turned to portrait' => [PageSetup::custom(800, 600)->portrait(), 600, 800, 'portrait'];
        yield 'tall page' => [PageSetup::custom(600, 800), 600, 800, 'portrait'];
        yield 'tall page turned to landscape' => [PageSetup::custom(600, 800)->landscape(), 800, 600, 'landscape'];
        yield 'constructor' => [(new PageSetup(800, 600))->portrait(), 600, 800, 'portrait'];
        yield 'square page' => [PageSetup::custom(500, 500), 500, 500, 'portrait'];
        yield 'named size, orientation in capitals' => [PageSetup::fromSize(PageSize::LETTER, 'Landscape'), 792, 612, 'landscape'];
        yield 'named size, unknown orientation' => [PageSetup::fromSize(PageSize::LETTER, 'sideways'), 612, 792, 'portrait'];
    }

    #[DataProvider('setups')]
    public function test_the_orientation_matches_the_dimensions(
        PageSetup $setup,
        float $width,
        float $height,
        string $orientation,
    ): void {
        $this->assertSame([$width, $height, $orientation], [$setup->getWidth(), $setup->getHeight(), $setup->getOrientation()]);
    }

    public function test_a_page_can_be_turned_after_a_json_round_trip(): void
    {
        $section = Section::make()->setPageSetup(PageSetup::custom(800.0, 600.0));
        $json = (array) json_decode(json_encode($section, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> $json */
        $copy = Section::fromArray($json)->getPageSetup()?->portrait();

        $this->assertSame(600.0, $copy?->getWidth());
        $this->assertSame(800.0, $copy->getHeight());
    }

    /** @return iterable<string, array{string, float, float, string}> */
    public static function payloads(): iterable
    {
        // As written by v1.1.5 after setPageSize(PageSize::A4, $text): it kept
        // the text, and laid out a portrait page unless it was "landscape".
        foreach (['P', 'L', 'paysage', '', 'landscape ', 'Landscape'] as $text) {
            yield "saved by v1.1.5 as \"{$text}\"" => [
                '{"width":595.28,"height":841.89,"orientation":"' . $text . '","size":"a4","padding":{"top":40,"right":40,"bottom":40,"left":40}}',
                595.28, 841.89, 'portrait',
            ];
        }

        yield 'saved by v1.1.5 as "L", then turned' => [
            '{"width":841.89,"height":595.28,"orientation":"landscape","size":"a4"}', 841.89, 595.28, 'landscape',
        ];
        yield 'saved by v1.1.5 with custom dimensions it had turned the wrong way' => [
            '{"width":600,"height":800,"orientation":"landscape","size":null}', 600, 800, 'portrait',
        ];

        yield 'orientation alone' => ['{"orientation":"landscape"}', 841.89, 595.28, 'landscape'];
        yield 'orientation alone, in capitals' => ['{"orientation":" LANDSCAPE "}', 841.89, 595.28, 'landscape'];
        yield 'portrait alone' => ['{"orientation":"portrait"}', 595.28, 841.89, 'portrait'];
        yield 'orientation and width' => ['{"orientation":"landscape","width":800}', 800, 595.28, 'landscape'];
        yield 'orientation and height' => ['{"orientation":"landscape","height":400}', 841.89, 400, 'landscape'];
        yield 'orientation and named size' => ['{"orientation":"Landscape","size":"letter"}', 792, 612, 'landscape'];
        yield 'orientation changed by hand in a saved document' => [
            '{"width":595.28,"height":841.89,"orientation":"landscape","size":"a4"}', 841.89, 595.28, 'landscape',
        ];
        yield 'nothing' => ['{}', 595.28, 841.89, 'portrait'];
    }

    #[DataProvider('payloads')]
    public function test_the_page_of_a_json_payload(string $json, float $width, float $height, string $orientation): void
    {
        $setup = DocumentHydrator::pageSetupFromArrayOrNull(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        $this->assertSame(
            [$width, $height, $orientation],
            [$setup?->getWidth(), $setup?->getHeight(), $setup?->getOrientation()],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function unknownOrientations(): iterable
    {
        yield 'alone' => ['{"orientation":"Paysage"}', '"Paysage"'];
        yield 'with a named size' => ['{"orientation":"L","size":"a4"}', '"L"'];
        yield 'with one dimension' => ['{"orientation":"L","width":800}', '"L"'];
        yield 'not a text' => ['{"orientation":["landscape"],"width":800,"height":600}', '"orientation"'];
    }

    /**
     * Without both dimensions, nothing tells what the page has to be.
     */
    #[DataProvider('unknownOrientations')]
    public function test_an_unknown_orientation_is_reported(string $json, string $expected): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage($expected);

        DocumentHydrator::pageSetupFromArrayOrNull(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }
}
