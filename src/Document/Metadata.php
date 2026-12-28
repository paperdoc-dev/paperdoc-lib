<?php

declare(strict_types=1);

namespace Paperdoc\Document;

use Paperdoc\Factory\Payload;

/**
 * Typed document properties — the standardised "author / subject /
 * keywords / created / modified / language" payload found in
 * `docProps/core.xml` (DOCX/XLSX/PPTX), XMP metadata (PDF) and
 * `<meta>` tags (HTML).
 *
 * Kept deliberately separate from `Document::getMetadata()` (a loose
 * key/value bag used for library-internal extras like `source_file`).
 */
final class Metadata implements \JsonSerializable
{
    /**
     * What toArray() writes, and what databases and JavaScript write: a full
     * date, then a time and its offset from UTC, both optional.
     */
    private const ISO_DATE = '/^(-?\d{4}-\d{2}-\d{2})(?:[T ]\d{2}:\d{2}(?::[0-5]\d(?:\.\d+)?)?'
        . '(?: ?(?:Z|UTC|GMT|[+-]\d{2}(?::?\d{2})?))?)?$/Di';

    public function __construct(
        private string $author = '',
        private string $subject = '',
        private string $description = '',
        private string $keywords = '',
        private ?\DateTimeImmutable $createdAt = null,
        private ?\DateTimeImmutable $modifiedAt = null,
        private string $language = '',
    ) {}

    /* -------------------------------------------------------------
     | Static Factories
     |------------------------------------------------------------- */

    public static function make(): static
    {
        return new static();
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new static(
            author:      Payload::string($data, 'author', ''),
            subject:     Payload::string($data, 'subject', ''),
            description: Payload::string($data, 'description', ''),
            keywords:    Payload::string($data, 'keywords', ''),
            createdAt:   self::dateFromPayload($data, 'createdAt'),
            modifiedAt:  self::dateFromPayload($data, 'modifiedAt'),
            language:    Payload::string($data, 'language', ''),
        );
    }

    /* -------------------------------------------------------------
     | Accessors
     |------------------------------------------------------------- */

    public function getAuthor(): string      { return $this->author; }
    public function getSubject(): string     { return $this->subject; }
    public function getDescription(): string { return $this->description; }
    public function getKeywords(): string    { return $this->keywords; }
    public function getLanguage(): string    { return $this->language; }

    public function getCreatedAt(): ?\DateTimeImmutable  { return $this->createdAt; }
    public function getModifiedAt(): ?\DateTimeImmutable { return $this->modifiedAt; }

    /* -------------------------------------------------------------
     | Fluent setters
     |------------------------------------------------------------- */

    public function setAuthor(string $author): static           { $this->author      = $author;      return $this; }
    public function setSubject(string $subject): static         { $this->subject     = $subject;     return $this; }
    public function setDescription(string $description): static { $this->description = $description; return $this; }
    public function setKeywords(string $keywords): static       { $this->keywords    = $keywords;    return $this; }
    public function setLanguage(string $language): static       { $this->language    = $language;    return $this; }

    public function setCreatedAt(?\DateTimeInterface $createdAt): static
    {
        $this->createdAt = self::toDateTime($createdAt);

        return $this;
    }

    public function setModifiedAt(?\DateTimeInterface $modifiedAt): static
    {
        $this->modifiedAt = self::toDateTime($modifiedAt);

        return $this;
    }

    /* -------------------------------------------------------------
     | Conversion helpers
     |------------------------------------------------------------- */

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'author'      => $this->author,
            'subject'     => $this->subject,
            'description' => $this->description,
            'keywords'    => $this->keywords,
            'createdAt'   => $this->createdAt?->format(\DateTimeInterface::ATOM),
            'modifiedAt'  => $this->modifiedAt?->format(\DateTimeInterface::ATOM),
            'language'    => $this->language,
        ];
    }

    public function jsonSerialize(): mixed
    {
        return array_filter(
            $this->toArray(),
            static fn (mixed $v) => $v !== '' && $v !== null,
        );
    }

    /* -------------------------------------------------------------
     | Internal
     |------------------------------------------------------------- */

    private static function toDateTime(?\DateTimeInterface $value): ?\DateTimeImmutable
    {
        return $value === null || $value instanceof \DateTimeImmutable
            ? $value
            : \DateTimeImmutable::createFromInterface($value);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function dateFromPayload(array $data, string $key): ?\DateTimeImmutable
    {
        $value = $data[$key] ?? null;

        if ($value === null || $value instanceof \DateTimeInterface) {
            return self::toDateTime($value);
        }

        if (! is_string($value)) {
            throw Payload::unexpected($key, 'a date', $value);
        }

        $text = trim($value);

        if ($text === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($text);
        } catch (\Exception $e) {
            throw Payload::unexpected($key, 'a date', $value, $e);
        }

        // PHP completes a text with the current date and time ("2024" is
        // today at 20:24, "x" a time zone) and moves a date that does not
        // exist (30 February is 1 March).
        if (preg_match(self::ISO_DATE, $text, $match) !== 1 || $date->format('Y-m-d') !== $match[1]) {
            throw Payload::unexpected($key, 'a date such as 2024-01-31T12:00:00+00:00', $value);
        }

        return $date;
    }
}
