<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use Paperdoc\Contracts\{DocumentInterface, RendererInterface};
use Paperdoc\Document\Document;
use Paperdoc\Exceptions\{InvalidDocumentException, PaperdocException, RendererException};
use Paperdoc\Support\DocumentManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What save(), renderAs(), convert() and convertString() throw when a renderer fails.
 */
class DocumentManagerRenderFailureTest extends TestCase
{
    private const FORMAT = 'paperdocfailingfixture';

    public static ?\Throwable $failure = null;

    public static function setUpBeforeClass(): void
    {
        $renderer = new class implements RendererInterface {
            public function render(DocumentInterface $document): string
            {
                throw DocumentManagerRenderFailureTest::$failure ?? new \LogicException('No failure prepared.');
            }

            public function save(DocumentInterface $document, string $filename): void
            {
                $this->render($document);
            }

            public function getFormat(): string
            {
                return 'paperdocfailingfixture';
            }
        };

        DocumentManager::registerRenderer(self::FORMAT, $renderer::class);
    }

    protected function tearDown(): void
    {
        self::$failure = null;
    }

    #[DataProvider('operations')]
    public function test_an_unexpected_failure_is_a_renderer_exception(\Closure $operation): void
    {
        self::$failure = new \TypeError('Unsupported operand types');

        try {
            $operation(self::FORMAT);
            $this->fail('The renderer was expected to fail.');
        } catch (PaperdocException $e) {
            $this->assertInstanceOf(RendererException::class, $e);
            $this->assertSame(self::$failure, $e->getPrevious());
            $this->assertStringContainsString('Unsupported operand types', $e->getMessage());
        }
    }

    #[DataProvider('operations')]
    public function test_a_paperdoc_exception_is_not_wrapped(\Closure $operation): void
    {
        self::$failure = new InvalidDocumentException('Heading level out of range');

        try {
            $operation(self::FORMAT);
            $this->fail('The renderer was expected to fail.');
        } catch (PaperdocException $e) {
            $this->assertSame(self::$failure, $e);
        }
    }

    #[DataProvider('operations')]
    public function test_an_unknown_format_stays_a_usage_error(\Closure $operation): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $operation('odt');
    }

    /**
     * @return iterable<string, array{\Closure(string): mixed}>
     */
    public static function operations(): iterable
    {
        yield 'save' => [
            static fn (string $format) => DocumentManager::save(Document::make('md'), sys_get_temp_dir() . '/never-written', $format),
        ];
        yield 'renderAs' => [
            static fn (string $format) => DocumentManager::renderAs(Document::make('md'), $format),
        ];
        yield 'convert' => [
            static fn (string $format) => DocumentManager::convert(
                dirname(__DIR__, 2) . '/README.md',
                sys_get_temp_dir() . '/never-written',
                $format,
                ['ocr' => false],
            ),
        ];
        yield 'convertString' => [
            static fn (string $format) => DocumentManager::convertString('text', 'md', $format, ['ocr' => false]),
        ];
    }
}
