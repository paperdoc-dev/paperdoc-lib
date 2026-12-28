<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Llm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Exceptions\LlmException;
use Paperdoc\Llm\ProviderFactory;

/**
 * The HTTP layer of the providers, against a stand-in server on the loopback interface:
 * ext-curl where it is loaded, PHP streams elsewhere.
 */
class HttpProviderTransportTest extends TestCase
{
    private const API_KEY = 'sk-test/' . self::SECRET; // "/" is escaped in JSON

    private const SECRET = '0123456789abcdef';

    /** @var resource|null */
    private static $server = null;

    private static string $router = '';

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('proc_open')) {
            return;
        }

        self::$router = (string) tempnam(sys_get_temp_dir(), 'pd_llm_');
        // 401 echoes the request headers, as some OpenAI-compatible gateways do.
        file_put_contents(self::$router, <<<'PHP'
            <?php
            header('Content-Type: application/json');
            if (str_contains($_SERVER['REQUEST_URI'], 'denied')) {
                http_response_code(401);
                echo json_encode(['error' => 'Invalid credentials', 'headers' => getallheaders()]);
            } else {
                echo json_encode(['choices' => [['message' => ['content' => 'corrected text']]]]);
            }
            PHP);

        self::$port = self::freePort();
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$router],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::$server = $server === false ? null : $server;

        for ($i = 0; $i < 100 && self::$server !== null; $i++) {
            $connection = @fsockopen('127.0.0.1', self::$port, $code, $message, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server, 9);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$router !== '') {
            unlink(self::$router);
            self::$router = '';
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('Needs proc_open().');
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function requests(): array
    {
        return [
            'success'     => ['v1', false],
            'HTTP error'  => ['denied', false],
            'unreachable' => ['v1', true],
        ];
    }

    #[DataProvider('requests')]
    public function test_no_php_diagnostic_on_any_path(string $path, bool $unreachable): void
    {
        $diagnostics = [];
        // PHPUnit masks everything but fatal errors: the handler would see no deprecation.
        $reporting = error_reporting(E_ALL);
        set_error_handler(function (int $level, string $message) use (&$diagnostics): bool {
            if ((error_reporting() & $level) !== 0) {
                $diagnostics[] = $message;
            }

            return true;
        });

        try {
            $answer = $this->ask($path, $unreachable ? self::freePort() : self::$port);
        } catch (LlmException) {
            $answer = null;
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }

        $this->assertSame([], $diagnostics);
        $this->assertSame($path === 'v1' && ! $unreachable ? 'corrected text' : null, $answer);
    }

    public function test_api_key_never_reaches_an_exception(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->ask('denied', self::$port);
            $this->fail('HTTP 401 must throw.');
        } catch (LlmException $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
            $this->assertStringContainsString('Invalid credentials', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());

            $libraryCalls = array_filter(
                $e->getTrace(),
                fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Paperdoc\\Llm\\'),
            );
            $this->assertNotSame([], $libraryCalls);
            $this->assertStringNotContainsString(
                self::SECRET,
                print_r(array_column($libraryCalls, 'args'), true),
            );
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    private function ask(string $path, int $port): string
    {
        return ProviderFactory::make([
            'provider' => 'openai',
            'model'    => 'stub',
            'api_key'  => self::API_KEY,
            'base_url' => "http://127.0.0.1:{$port}/{$path}",
        ])->chat('system', [['type' => 'text', 'text' => 'hello']], ['timeout' => 5]);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }
}
