<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use Paperdoc\Concerns\InteractsWithPaperdoc;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Enum\Format;
use Paperdoc\Support\DocumentManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The facade, the trait, the service provider and the config file offer what
 * DocumentManager does. illuminate/* is not a dependency: the facade is
 * compared through its docblock, the provider runs against a stub container.
 */
class DocumentManagerLaravelSurfaceTest extends TestCase
{
    /* -------------------------------------------------------------
     | Facade
     |------------------------------------------------------------- */

    #[DataProvider('publicMethods')]
    public function test_the_facade_documents_every_method_with_its_parameters(\ReflectionMethod $method): void
    {
        $facade = (string) file_get_contents(self::root() . '/src/Facades/Paperdoc.php');

        $this->assertSame(
            1,
            preg_match('/@method static \S+ ' . $method->getName() . '\((.*)\)$/m', $facade, $documented),
            'Not documented on the facade.',
        );
        preg_match_all('/\$(\w+)( = )?/', $documented[1], $parameters, PREG_SET_ORDER);

        $this->assertSame(
            array_map(static fn (\ReflectionParameter $p): array => [$p->getName(), $p->isOptional()], $method->getParameters()),
            array_map(static fn (array $p): array => [$p[1], isset($p[2])], $parameters),
        );
    }

    /**
     * @return iterable<string, array{\ReflectionMethod}>
     */
    public static function publicMethods(): iterable
    {
        foreach ((new \ReflectionClass(DocumentManager::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            yield $method->getName() => [$method];
        }
    }

    /* -------------------------------------------------------------
     | Trait
     |------------------------------------------------------------- */

    public function test_the_trait_accepts_formats_and_options_like_the_manager(): void
    {
        $component = new class {
            use InteractsWithPaperdoc;

            /** @return array{DocumentInterface, string} */
            public function handle(string $directory): array
            {
                $document = $this->createDocument(Format::MD, 'Notes');
                $document->openSection()->addText('Hello.');
                $this->saveDocument($document, $directory . '/notes', Format::MD);
                $this->convertDocument($directory . '/notes', $directory . '/page', Format::HTML, ['format' => 'md', 'ocr' => false]);

                return [
                    $this->openDocument($directory . '/notes', ['format' => Format::MD, 'ocr' => false]),
                    (string) file_get_contents($directory . '/page'),
                ];
            }
        };

        $directory = sys_get_temp_dir() . '/paperdoc_trait_test_' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);

        try {
            [$document, $html] = $component->handle($directory);
        } finally {
            array_map('unlink', glob($directory . '/*') ?: []);
            rmdir($directory);
        }

        $this->assertSame('md', $document->getFormat());
        $this->assertStringContainsString('Hello.', $html);
    }

    /* -------------------------------------------------------------
     | Service provider
     |------------------------------------------------------------- */

    public function test_the_ocr_manager_of_the_container_follows_the_post_processing_settings(): void
    {
        $this->assertSame(['default' => 'pipeline', 'disabled' => 'none'], $this->resolveOcrManagers());
    }

    /**
     * @return array<string, string>
     */
    private function resolveOcrManagers(): array
    {
        $script = <<<'CODE'
            namespace Illuminate\Support {
                class ServiceProvider
                {
                    public function __construct(protected \Container $app) {}

                    protected function commands(array $commands): void {}

                    protected function mergeConfigFrom(string $path, string $key): void
                    {
                        $this->app['config']->items += (require $path)['ocr'];
                    }
                }
            }

            namespace {
                class Config
                {
                    public function __construct(public array $items) {}

                    public function get(string $key, mixed $default = null): mixed
                    {
                        return match ($key) {
                            'paperdoc.ocr' => $this->items,
                            'paperdoc.ocr.tesseract' => $this->items['tesseract'],
                            default => $default,
                        };
                    }
                }

                class Container extends ArrayObject
                {
                    private array $factories = [];

                    public function singleton(string $id, ?Closure $factory = null): void
                    {
                        $this->factories[$id] = $factory;
                    }

                    public function alias(string $id, string $alias): void {}

                    public function make(string $id): object
                    {
                        return $this->factories[$id]($this);
                    }
                }

                require $argv[1] . '/vendor/autoload.php';

                $result = [];
                foreach (['default' => [], 'disabled' => ['post_processing' => ['enabled' => false]]] as $name => $settings) {
                    $app = new Container(['config' => new Config($settings)]);
                    (new Paperdoc\PaperdocServiceProvider($app))->register();
                    $manager = $app->make(Paperdoc\Ocr\OcrManager::class);
                    $result[$name] = $manager->getPipeline() === null ? 'none' : 'pipeline';
                }
                echo json_encode($result);
            }
            CODE;

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, '--', self::root()],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $this->assertSame('', stream_get_contents($pipes[2]));
        proc_close($process);

        return (array) json_decode($output, true);
    }

    /* -------------------------------------------------------------
     | Config file
     |------------------------------------------------------------- */

    /**
     * Every block published to applications is read: DocumentManager and the
     * provider know about these two only.
     */
    public function test_the_config_file_only_holds_settings_that_are_read(): void
    {
        $this->assertSame(['ocr', 'llm'], array_keys(require self::root() . '/config/paperdoc.php'));
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
