<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Renderers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Enum\Format;
use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\DocumentManager;

/**
 * Saving over a file replaces it once the document is rendered: one that
 * cannot be rendered leaves the file as it was.
 */
class SaveOverExistingFileTest extends TestCase
{
    /**
     * @return iterable<string, array{Format}>
     */
    public static function formats(): iterable
    {
        foreach (['pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'html', 'md', 'csv'] as $extension) {
            yield $extension => [Format::from($extension)];
        }
    }

    #[DataProvider('formats')]
    public function test_a_document_that_cannot_be_rendered_leaves_the_file_as_it_was(Format $format): void
    {
        $document = $this->createStub(DocumentInterface::class);
        $document->method('getSections')->willThrowException(new \LogicException('broken document'));

        $path = tempnam(sys_get_temp_dir(), 'paperdoc_save_');
        $this->assertIsString($path);
        file_put_contents($path, 'previous export');

        try {
            DocumentManager::save($document, $path, $format);
            $this->fail('The document cannot be rendered.');
        } catch (RendererException $e) {
            $this->assertInstanceOf(\LogicException::class, $e->getPrevious());
            $this->assertStringEqualsFile($path, 'previous export');
        } finally {
            @unlink($path);
        }
    }
}
