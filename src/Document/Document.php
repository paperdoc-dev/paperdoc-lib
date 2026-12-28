<?php

declare(strict_types=1);

namespace Paperdoc\Document;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\Style\{PdfProtection, RunningElement, TextStyle, Watermark};
use Paperdoc\Enum\Format;
use Paperdoc\Exceptions\InvalidDocumentException;
use Paperdoc\Factory\{DocumentHydrator, Payload};
use Paperdoc\Support\ThumbnailGenerator;

final class Document implements DocumentInterface, \JsonSerializable
{
    /** @var Section[] */
    private array $sections = [];

    /** @var array<string, mixed> */
    private array $metadata = [];

    /**
     * True when `source_file` was read from a payload: the path is then the
     * choice of whoever wrote it, and is kept without ever being opened.
     */
    private bool $foreignSourceFile = false;

    /** Format `source_file` was opened as, null for the one of its extension. */
    private ?string $sourceFormat = null;

    private ?Metadata $properties = null;

    private TextStyle $defaultTextStyle;

    private ?RunningElement $header = null;

    private ?RunningElement $footer = null;

    private ?Watermark $watermark = null;

    private ?PdfProtection $protection = null;

    private string $format;

    public function __construct(
        Format|string $format,
        private string $title = '',
    ) {
        $this->format = $format instanceof Format ? $format->value : $format;
        $this->defaultTextStyle = new TextStyle();
    }

    /* -------------------------------------------------------------
     | Static Factories
     |------------------------------------------------------------- */

    public static function make(Format|string $format, string $title = ''): static
    {
        return new static($format, $title);
    }

    /**
     * @param array<string, mixed> $data what jsonSerialize() gives, once decoded
     *
     * @throws InvalidDocumentException when a value cannot be used
     */
    public static function fromArray(array $data): static
    {
        $format = $data['format'] ?? Format::PDF;
        $document = new static(
            $format instanceof Format ? $format : Payload::string($data, 'format'),
            Payload::string($data, 'title', ''),
        );

        foreach (Payload::bag($data, 'metadata') as $key => $value) {
            $document->setMetadata($key, $value);
        }

        $document->foreignSourceFile = isset($document->metadata['source_file']);

        $properties = Payload::map('properties', $data['properties'] ?? null);
        $protection = Payload::map('protection', $data['protection'] ?? null);

        $document->setProperties($properties !== null ? Metadata::fromArray($properties) : null);
        $document->setProtection($protection !== null ? PdfProtection::fromArray($protection) : null);
        $document->setDefaultTextStyle(
            DocumentHydrator::textStyleFromArrayOrNull(Payload::map('defaultTextStyle', $data['defaultTextStyle'] ?? null))
                ?? new TextStyle()
        );
        $document->setHeader(DocumentHydrator::runningElementFromArrayOrNull(Payload::map('header', $data['header'] ?? null)));
        $document->setFooter(DocumentHydrator::runningElementFromArrayOrNull(Payload::map('footer', $data['footer'] ?? null)));
        $document->setWatermark(DocumentHydrator::watermarkFromArrayOrNull($data['watermark'] ?? null));

        foreach (Payload::maps('sections', $data['sections'] ?? null) as $sectionData) {
            $document->addSection(Section::fromArray($sectionData));
        }

        return $document;
    }

    /**
     * @throws InvalidDocumentException when the JSON is malformed or does
     *                                  not describe a document
     */
    public static function fromJson(string $json): static
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidDocumentException('Invalid document JSON: ' . $e->getMessage(), 0, $e);
        }

        return static::fromArray(
            Payload::map('document', $data) ?? throw Payload::unexpected('document', 'an object', null)
        );
    }

    /* -------------------------------------------------------------
     | Title & Format
     |------------------------------------------------------------- */

    public function getTitle(): string  { return $this->title; }
    public function getFormat(): string { return $this->format; }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    /* -------------------------------------------------------------
     | Sections
     |------------------------------------------------------------- */

    /** @return Section[] */
    public function getSections(): array { return $this->sections; }

    public function addSection(?Section $section = null): static
    {
        $this->sections[] = $section ?? Section::make();

        return $this;
    }

    public function openSection(?Section $section = null): Section
    {
        $section ??= Section::make();
        $this->sections[] = $section;

        return $section;
    }

    public function removeSection(int $index): static
    {
        unset($this->sections[$index]);
        $this->sections = array_values($this->sections);

        return $this;
    }

    /* -------------------------------------------------------------
     | Metadata (loose key/value bag: source_file, custom extras…)
     |------------------------------------------------------------- */

    /** @return array<string, mixed> */
    public function getMetadata(): array { return $this->metadata; }

    public function setMetadata(string $key, mixed $value): static
    {
        $this->metadata[$key] = $value;

        if ($key === 'source_file') {
            $this->foreignSourceFile = false;
            $this->sourceFormat = null;
        }

        return $this;
    }

    /**
     * The format `source_file` was opened as, when its name does not tell:
     * the thumbnail of the document is made from that file.
     *
     * @internal
     */
    public function setSourceFormat(?string $extension): static
    {
        $this->sourceFormat = $extension;

        return $this;
    }

    /* -------------------------------------------------------------
     | Properties (typed: author / subject / created-at / …)
     |------------------------------------------------------------- */

    public function getProperties(): ?Metadata { return $this->properties; }

    public function setProperties(?Metadata $properties): static
    {
        $this->properties = $properties;

        return $this;
    }

    /* -------------------------------------------------------------
     | Thumbnail (dynamic – scans sections for the first image)
     |------------------------------------------------------------- */

    public function getFirstImage(): ?Image
    {
        foreach ($this->sections as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof Image) {
                    return $element;
                }
            }
        }

        return null;
    }

    /**
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    public function getThumbnail(
        int $maxWidth = ThumbnailGenerator::DEFAULT_WIDTH,
        int $maxHeight = ThumbnailGenerator::DEFAULT_HEIGHT,
        int $quality = ThumbnailGenerator::DEFAULT_QUALITY,
    ): ?array {
        $fromFile = $this->thumbnailFromSourceFile($maxWidth, $maxHeight, $quality);

        if ($fromFile !== null) {
            return $fromFile;
        }

        $image = $this->getFirstImage();

        if ($image !== null) {
            $result = $image->getThumbnail($maxWidth, $maxHeight, $quality);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    public function getThumbnailDataUri(
        int $maxWidth = ThumbnailGenerator::DEFAULT_WIDTH,
        int $maxHeight = ThumbnailGenerator::DEFAULT_HEIGHT,
        int $quality = ThumbnailGenerator::DEFAULT_QUALITY,
    ): ?string {
        $thumb = $this->getThumbnail($maxWidth, $maxHeight, $quality);

        if ($thumb === null) {
            return null;
        }

        return 'data:' . $thumb['mimeType'] . ';base64,' . base64_encode($thumb['data']);
    }

    public function getThumbnailBase64(
        int $maxWidth = ThumbnailGenerator::DEFAULT_WIDTH,
        int $maxHeight = ThumbnailGenerator::DEFAULT_HEIGHT,
        int $quality = ThumbnailGenerator::DEFAULT_QUALITY,
    ): ?string {
        $thumb = $this->getThumbnail($maxWidth, $maxHeight, $quality);

        return $thumb !== null ? base64_encode($thumb['data']) : null;
    }

    /**
     * Fallback: render the first page of the source file as a thumbnail.
     *
     * Not for a document re-opened from JSON: the application that knows
     * its file calls `setMetadata('source_file', $path)` again.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    private function thumbnailFromSourceFile(int $maxWidth, int $maxHeight, int $quality): ?array
    {
        $sourceFile = $this->metadata['source_file'] ?? null;

        if ($this->foreignSourceFile || ! is_string($sourceFile) || ! file_exists($sourceFile)) {
            return null;
        }

        return ThumbnailGenerator::fromFile($sourceFile, $maxWidth, $maxHeight, $quality, format: $this->sourceFormat);
    }

    /* -------------------------------------------------------------
     | Default Text Style
     |------------------------------------------------------------- */

    public function getDefaultTextStyle(): TextStyle { return $this->defaultTextStyle; }

    public function setDefaultTextStyle(TextStyle $style): static
    {
        $this->defaultTextStyle = $style;

        return $this;
    }

    /* -------------------------------------------------------------
     | Header / Footer (running elements)
     |------------------------------------------------------------- */

    public function getHeader(): ?RunningElement { return $this->header; }
    public function getFooter(): ?RunningElement { return $this->footer; }

    public function setHeader(?RunningElement $header): static
    {
        $this->header = $header;

        return $this;
    }

    public function setFooter(?RunningElement $footer): static
    {
        $this->footer = $footer;

        return $this;
    }

    public function getWatermark(): ?Watermark { return $this->watermark; }

    public function setWatermark(?Watermark $watermark): static
    {
        $this->watermark = $watermark;

        return $this;
    }

    public function getProtection(): ?PdfProtection { return $this->protection; }

    public function setProtection(?PdfProtection $protection): static
    {
        $this->protection = $protection;

        return $this;
    }

    /* -------------------------------------------------------------
     | JsonSerializable
     |------------------------------------------------------------- */

    public function jsonSerialize(): mixed
    {
        $result = [
            'format'   => $this->format,
            'title'    => $this->title,
            'metadata' => $this->metadata,
            'sections' => $this->sections,
        ];

        if ($this->properties !== null) {
            $result['properties'] = $this->properties;
        }

        if ($this->header !== null) {
            $result['header'] = $this->header;
        }

        if ($this->footer !== null) {
            $result['footer'] = $this->footer;
        }

        if ($this->watermark !== null) {
            $result['watermark'] = $this->watermark;
        }

        if ($this->protection !== null) {
            $result['protection'] = $this->protection;
        }

        $result['defaultTextStyle'] = $this->defaultTextStyle;

        return $result;
    }
}
