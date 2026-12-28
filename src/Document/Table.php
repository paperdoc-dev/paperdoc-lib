<?php

declare(strict_types=1);

namespace Paperdoc\Document;

use Paperdoc\Contracts\BlockElementInterface;
use Paperdoc\Document\Style\TableStyle;

final class Table implements BlockElementInterface, \JsonSerializable
{
    /** @var TableRow[] */
    private array $rows = [];

    /** @var float[] Largeurs relatives des colonnes (en pourcentage) */
    private array $columnWidths = [];

    public function __construct(private ?TableStyle $style = null) {}

    /* -------------------------------------------------------------
     | Static Factories
     |------------------------------------------------------------- */

    public static function make(?TableStyle $style = null): static
    {
        return new static($style);
    }

    /* -------------------------------------------------------------
     | DocumentElementInterface
     |------------------------------------------------------------- */

    public function getType(): string { return 'table'; }

    /* -------------------------------------------------------------
     | Rows
     |------------------------------------------------------------- */

    public function addRow(TableRow $row): static
    {
        $this->rows[] = $row;

        return $this;
    }

    /** @return TableRow[] */
    public function getRows(): array { return $this->rows; }

    /**
     * @param string[] $cells
     */
    public function addRowFromArray(array $cells, bool $isHeader = false): TableRow
    {
        $row = new TableRow();
        $row->setHeader($isHeader);

        foreach ($cells as $text) {
            $cell = new TableCell();
            $cell->addElement(
                (new Paragraph())->addRun(new TextRun($text))
            );
            $row->addCell($cell);
        }

        $this->addRow($row);

        return $row;
    }

    /**
     * Raccourci : ajoute une ligne d'en-tête.
     *
     * @param string[] $headers
     */
    public function setHeaders(array $headers): static
    {
        $this->addRowFromArray($headers, isHeader: true);

        return $this;
    }

    /* -------------------------------------------------------------
     | Column Widths
     |------------------------------------------------------------- */

    /**
     * Seul le rapport entre les largeurs compte : les renderers les divisent
     * par leur somme. Des largeurs inutilisables (somme nulle ou infinie)
     * équivalent donc à aucune largeur, soit des colonnes égales.
     *
     * Les chaînes "30" et "30%" valent 30 ; toute autre valeur qui n'est pas
     * un nombre vaut 0, comme une largeur négative.
     *
     * @param float[] $widths Pourcentages (ex: [30, 40, 30])
     */
    public function setColumnWidths(array $widths): static
    {
        $widths = array_map(self::toWidth(...), $widths);
        $total  = array_sum($widths);

        $this->columnWidths = $total > 0.0 && is_finite($total) ? $widths : [];

        return $this;
    }

    private static function toWidth(mixed $width): int|float
    {
        if (is_string($width)) {
            $width = (float) $width;
        }

        if (! is_int($width) && ! is_float($width)) {
            return 0.0;
        }

        // Pas de max() : pour NAN, son résultat dépend de la version de PHP.
        // NAN n'est pas inférieur à 0 : il est gardé et rend la somme
        // inutilisable.
        return $width < 0 ? 0.0 : $width;
    }

    /** @return float[] */
    public function getColumnWidths(): array { return $this->columnWidths; }

    /* -------------------------------------------------------------
     | Style
     |------------------------------------------------------------- */

    public function getStyle(): ?TableStyle { return $this->style; }

    public function setStyle(TableStyle $style): static
    {
        $this->style = $style;

        return $this;
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    public function getColumnCount(): int
    {
        if (empty($this->rows)) {
            return 0;
        }

        return max(array_map(fn (TableRow $r) => count($r->getCells()), $this->rows));
    }

    public function jsonSerialize(): mixed
    {
        return [
            'type'         => 'table',
            'rows'         => $this->rows,
            'columnWidths' => $this->columnWidths,
            'style'        => $this->style,
        ];
    }
}
