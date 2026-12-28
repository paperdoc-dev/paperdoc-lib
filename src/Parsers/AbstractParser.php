<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Exceptions\ParserException;

abstract class AbstractParser
{
    /**
     * @throws ParserException
     */
    protected function assertFileReadable(string $filename): void
    {
        if (! file_exists($filename) || ! is_readable($filename)) {
            throw new ParserException("Fichier introuvable ou illisible : {$filename}");
        }
    }

    /**
     * Opens an OOXML package (DOCX, XLSX, PPTX).
     *
     * @param string $format name used in the error message ("DOCX"…)
     *
     * @throws ParserException
     */
    protected function openArchive(string $filename, string $format): \ZipArchive
    {
        $zip = new \ZipArchive();

        // An empty file is not a package, yet libzip opens it as an empty
        // archive (and PHP deprecates relying on that): it would be read as
        // a document without content instead of being reported.
        if (filesize($filename) === 0 || $zip->open($filename, \ZipArchive::RDONLY) !== true) {
            throw new ParserException("Impossible d'ouvrir le fichier {$format} : {$filename}");
        }

        return $zip;
    }

    /**
     * Runs the body of a parser and makes sure a damaged or hostile file
     * can only ever surface as a Paperdoc exception.
     *
     * A parser reads bytes it does not control: whatever it failed to
     * anticipate ends in a native error (TypeError, ValueError, division
     * by zero, a warning promoted to ErrorException by the host
     * application…) that callers cannot reasonably catch. Those are
     * reported as a ParserException carrying the original error as
     * `getPrevious()`. Paperdoc exceptions pass through untouched.
     *
     * @param \Closure(): DocumentInterface $parse
     *
     * @throws PaperdocException
     */
    protected function guard(string $filename, \Closure $parse): DocumentInterface
    {
        try {
            return $parse();
        } catch (PaperdocException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ParserException::forFile($filename, $e->getMessage(), $e);
        }
    }
}
