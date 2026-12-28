<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Exceptions\RendererException;

/**
 * Renderer CSV natif.
 *
 * Stratégie : extrait les données tabulaires du document.
 * Les paragraphes (et les titres, listes, blocs de code, citations et
 * zones de texte) deviennent des lignes à une seule colonne,
 * les tableaux sont sérialisés ligne par ligne.
 */
class CsvRenderer extends AbstractRenderer
{
    private string $delimiter = ',';
    private string $enclosure = '"';
    private bool   $bom       = true;
    private bool   $escapeFormulas = false;

    public function getFormat(): string { return 'csv'; }

    /* -------------------------------------------------------------
     | Configuration
     |------------------------------------------------------------- */

    public function setDelimiter(string $delimiter): static
    {
        $this->delimiter = $delimiter;

        return $this;
    }

    public function setEnclosure(string $enclosure): static
    {
        $this->enclosure = $enclosure;

        return $this;
    }

    public function setBom(bool $bom): static
    {
        $this->bom = $bom;

        return $this;
    }

    /**
     * Puts an apostrophe before the cells a spreadsheet would run as a
     * formula: those starting with = + - @, a tab or a line break, unless
     * they are numbers. To be turned on when the document comes from
     * someone else and the file is meant for Excel or LibreOffice.
     *
     * Off by default because it changes the data: "@name" or "- item" get
     * the apostrophe too, and whatever reads the file back sees it.
     */
    public function setEscapeFormulas(bool $escapeFormulas = true): static
    {
        $this->escapeFormulas = $escapeFormulas;

        return $this;
    }

    /* -------------------------------------------------------------
     | Render
     |------------------------------------------------------------- */

    public function render(DocumentInterface $document): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RendererException('Impossible d\'ouvrir le flux temporaire.');
        }

        if ($this->bom) {
            fwrite($handle, "\xEF\xBB\xBF");
        }

        foreach ($document->getSections() as $section) {
            foreach ($this->flattenBlocks($section->getElements()) as $element) {
                if ($element instanceof Table) {
                    foreach ($element->getRows() as $row) {
                        $cells = array_map(
                            fn ($cell) => $this->cellText($this->textOfCell($cell)),
                            $row->getCells()
                        );
                        fputcsv($handle, $cells, $this->delimiter, $this->enclosure, '', "\n");
                    }
                } elseif ($element instanceof Paragraph) {
                    $text = $element->getPlainText();

                    if (trim($text) !== '') {
                        fputcsv($handle, [$this->cellText($text)], $this->delimiter, $this->enclosure, '', "\n");
                    }
                }
            }
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content ?: '';
    }

    private function cellText(string $text): string
    {
        if ($this->escapeFormulas && $text !== '' && str_contains("=+-@\t\r\n", $text[0]) && ! is_numeric($text)) {
            return "'" . $text;
        }

        return $text;
    }
}
