<?php

declare(strict_types=1);

namespace Paperdoc\Document\Style;

use Paperdoc\Contracts\StyleInterface;
use Paperdoc\Support\Color;

final class TextStyle implements StyleInterface, \JsonSerializable
{
    private string $fontFamily    = 'Helvetica';
    private float  $fontSize      = 12.0;
    private string $color         = '#000000';
    private bool   $bold          = false;
    private bool   $italic        = false;
    private bool   $underline     = false;
    private bool   $strikethrough = false;
    private ?string $highlight    = null;

    /**
     * Extra space inserted between glyphs, in points (since v0.8.0).
     * Mirrors the CSS `letter-spacing` property and PDF's `Tc`
     * operator. Common uses: opening-out a section heading
     * (`setLetterSpacing(1.5)`), or marking an acronym in a small-caps
     * style. Negative values pull glyphs closer together. Default: 0pt.
     */
    private float  $letterSpacing = 0.0;

    /* -------------------------------------------------------------
     | Static Factories
     |------------------------------------------------------------- */

    public static function make(): static
    {
        return new static();
    }

    /* -------------------------------------------------------------
     | Getters
     |------------------------------------------------------------- */

    public function getFontFamily(): string  { return $this->fontFamily; }
    public function getFontSize(): float     { return $this->fontSize; }
    public function getColor(): string       { return $this->color; }
    public function isBold(): bool           { return $this->bold; }
    public function isItalic(): bool         { return $this->italic; }
    public function isUnderline(): bool      { return $this->underline; }
    public function isStrikethrough(): bool  { return $this->strikethrough; }
    public function getHighlight(): ?string  { return $this->highlight; }
    public function getLetterSpacing(): float { return $this->letterSpacing; }

    /* -------------------------------------------------------------
     | Fluent Setters
     |------------------------------------------------------------- */

    public function setFontFamily(string $v): static     { $this->fontFamily = $v; return $this; }
    public function setFontSize(float $v): static        { $this->fontSize = $v; return $this; }
    public function setColor(string $v): static          { $this->color = $v; return $this; }
    public function setBold(bool $v = true): static      { $this->bold = $v; return $this; }
    public function setItalic(bool $v = true): static    { $this->italic = $v; return $this; }
    public function setUnderline(bool $v = true): static { $this->underline = $v; return $this; }
    public function setStrikethrough(bool $v = true): static { $this->strikethrough = $v; return $this; }
    public function setHighlight(?string $color = '#FFFF00'): static { $this->highlight = $color; return $this; }
    public function setLetterSpacing(float $v): static   { $this->letterSpacing = $v; return $this; }

    /* -------------------------------------------------------------
     | Serialization
     |------------------------------------------------------------- */

    public function toArray(): array
    {
        return [
            'fontFamily'    => $this->fontFamily,
            'fontSize'      => $this->fontSize,
            'color'         => $this->color,
            'bold'          => $this->bold,
            'italic'        => $this->italic,
            'underline'     => $this->underline,
            'strikethrough' => $this->strikethrough,
            'highlight'     => $this->highlight,
            'letterSpacing' => $this->letterSpacing,
        ];
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /**
     * The text colour as components for renderers that need numbers.
     * Accepts what {@see Color} reads (`#RRGGBB`, `#RGB`, `rgb()`, CSS
     * names); anything else is black.
     *
     * @return array{float, float, float} RGB values 0..1
     */
    public function getColorRgb(): array
    {
        return Color::toRgb($this->color) ?? [0.0, 0.0, 0.0];
    }

    public function getPdfFontName(): string
    {
        $base = match (strtolower($this->fontFamily)) {
            'times', 'times new roman', 'serif' => 'Times',
            'courier', 'courier new', 'monospace' => 'Courier',
            default => 'Helvetica',
        };

        if ($this->bold && $this->italic) {
            return match ($base) {
                'Times'   => 'Times-BoldItalic',
                'Courier' => 'Courier-BoldOblique',
                default   => 'Helvetica-BoldOblique',
            };
        }

        if ($this->bold) {
            return match ($base) {
                'Times'   => 'Times-Bold',
                'Courier' => 'Courier-Bold',
                default   => 'Helvetica-Bold',
            };
        }

        if ($this->italic) {
            return match ($base) {
                'Times'   => 'Times-Italic',
                'Courier' => 'Courier-Oblique',
                default   => 'Helvetica-Oblique',
            };
        }

        return match ($base) {
            'Times'   => 'Times-Roman',
            default   => $base,
        };
    }
}
