<?php

declare(strict_types=1);

namespace Paperdoc\Contracts;

interface ParserInterface
{
    /**
     * The built-in parsers report every failure — unreadable file, damaged
     * or unsupported content — as a {@see \Paperdoc\Exceptions\ParserException},
     * which is a \RuntimeException.
     *
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function parse(string $filename): DocumentInterface;

    public function supports(string $extension): bool;
}
