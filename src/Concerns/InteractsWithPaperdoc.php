<?php

declare(strict_types=1);

namespace Paperdoc\Concerns;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Enum\Format;
use Paperdoc\Support\DocumentManager;

/**
 * Trait pour intégrer Paperdoc dans n'importe quel composant
 * (Controller, Action, Livewire Component, etc.).
 */
trait InteractsWithPaperdoc
{
    protected function createDocument(Format|string $format, string $title = ''): DocumentInterface
    {
        return DocumentManager::create($format, $title);
    }

    /**
     * @param array{ocr?: bool|string, llm?: bool, language?: string, format?: Format|string} $options
     */
    protected function openDocument(string $filename, array $options = []): DocumentInterface
    {
        return DocumentManager::open($filename, $options);
    }

    protected function saveDocument(
        DocumentInterface $document,
        string $filename,
        Format|string|null $format = null,
    ): void {
        DocumentManager::save($document, $filename, $format);
    }

    /**
     * @param array{ocr?: bool|string, llm?: bool, language?: string, format?: Format|string} $options
     */
    protected function convertDocument(
        string $sourceFile,
        string $targetFile,
        Format|string $targetFormat,
        array $options = [],
    ): void {
        DocumentManager::convert($sourceFile, $targetFile, $targetFormat, $options);
    }

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    protected function documentThumbnail(
        DocumentInterface $document,
        int $maxWidth = 300,
        int $maxHeight = 300,
    ): ?array {
        return DocumentManager::thumbnail($document, $maxWidth, $maxHeight);
    }

    protected function documentThumbnailDataUri(
        DocumentInterface $document,
        int $maxWidth = 300,
        int $maxHeight = 300,
    ): ?string {
        return DocumentManager::thumbnailDataUri($document, $maxWidth, $maxHeight);
    }

    protected function documentThumbnailBase64(
        DocumentInterface $document,
        int $maxWidth = 300,
        int $maxHeight = 300,
    ): ?string {
        return DocumentManager::thumbnailBase64($document, $maxWidth, $maxHeight);
    }
}
