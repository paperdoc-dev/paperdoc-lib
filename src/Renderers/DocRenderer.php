<?php

declare(strict_types=1);

namespace Paperdoc\Renderers;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Document\{Paragraph, Table};
use Paperdoc\Support\Ole2\Ole2Writer;

/**
 * Renderer DOC natif (Word 97-2003 Binary File Format).
 *
 * Produit des fichiers .doc valides conformes à [MS-DOC]
 * en utilisant un FIB Word 97 minimal + piece table.
 * Pas de dépendance tierce.
 */
class DocRenderer extends AbstractRenderer
{
    private const FIB_CSW          = 14;  // FibRgW97 uint16 count
    private const FIB_CSLW         = 22;  // FibRgLw97 uint32 count
    private const FIB_CBRGFCLCB    = 93;  // FibRgFcLcb97 fc/lcb pair count, imposed by nFib 0x00C1
    private const FIB_CB_MAC_IDX   = 0;   // cbMac position in FibRgLw97
    private const FIB_CCP_TEXT_IDX = 3;   // ccpText position in FibRgLw97
    private const FIB_CLX_IDX      = 33;  // fcClx/lcbClx pair index in FibRgFcLcb97 (its uint32 66 and 67)

    public function getFormat(): string { return 'doc'; }

    public function render(DocumentInterface $document): string
    {
        return $this->buildDoc($document);
    }

    /* =============================================================
     | Builder
     |============================================================= */

    private function buildDoc(DocumentInterface $document): string
    {
        $text = $this->collectText($document);

        // UTF-16LE non compressé, comme PptRenderer et XlsRenderer : en
        // Windows-1252 tout ce qui sort du latin-1 devenait « ? ».
        // ccpText se compte en caractères (unités UTF-16), pas en octets.
        $textBytes = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $ccpText = intdiv(strlen($textBytes), 2);

        $fibSize = $this->calculateFibSize();
        $textStart = $fibSize;

        $wordDocStream = $this->buildFib($ccpText, $fibSize, strlen($textBytes)) . $textBytes;
        $tableStream   = $this->buildClx($ccpText, $textStart);

        $writer = new Ole2Writer();
        $writer->addStream('WordDocument', $wordDocStream);
        $writer->addStream('0Table', $tableStream);

        return $writer->build();
    }

    /* =============================================================
     | Text Collection
     |============================================================= */

    private function collectText(DocumentInterface $document): string
    {
        $parts = [];

        foreach ($document->getSections() as $section) {
            foreach ($this->flattenBlocks($section->getElements()) as $element) {
                if ($element instanceof Paragraph) {
                    $parts[] = $this->wordText($element->getPlainText());
                } elseif ($element instanceof Table) {
                    foreach ($element->getRows() as $row) {
                        $cells = [];
                        foreach ($row->getCells() as $cell) {
                            $cells[] = $this->wordText($this->textOfCell($cell));
                        }
                        $parts[] = implode("\t", $cells);
                    }
                }
            }
        }

        $text = implode("\r", $parts);

        // Le document principal se termine toujours par une marque de
        // paragraphe, même vide ([MS-DOC] 2.3.1).
        return $text . "\r";
    }

    /**
     * Dans le flux de texte, les caractères de contrôle sont de la
     * structure (fin de cellule, champ, image…) : un saut de ligne s'y
     * écrit 0x0B, et ceux que le texte contiendrait par accident n'y ont
     * pas leur place.
     */
    private function wordText(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\n"], "\x0B", $text);

        return preg_replace('/[\x00-\x08\x0C\x0E-\x1F]/', '', $text) ?? '';
    }

    /* =============================================================
     | FIB (File Information Block) — Word 97
     |============================================================= */

    private function calculateFibSize(): int
    {
        return 32                              // FibBase
             + 2 + self::FIB_CSW * 2           // csw + FibRgW97
             + 2 + self::FIB_CSLW * 4          // cslw + FibRgLw97
             + 2 + self::FIB_CBRGFCLCB * 8     // cbRgFcLcb + pairs
             + 2;                              // cswNew
    }

    private function buildFib(int $ccpText, int $fibSize, int $textSize): string
    {
        $fib = '';

        // FibBase (32 bytes)
        $fib .= pack('v', 0xA5EC);     // wIdent — Word magic
        $fib .= pack('v', 0x00C1);     // nFib — Word 97
        $fib .= pack('v', 0x0000);     // unused
        $fib .= pack('v', 0x0409);     // lid — English US
        $fib .= pack('v', 0x0000);     // pnNext
        // flags: fExtChar=1 (bit 12), fWhichTblStm=0 (bit 9) → use 0Table
        $fib .= pack('v', 0x1000);
        $fib .= pack('v', 0x00BF);     // nFibBack — Word 97 back-compat
        $fib .= pack('V', 0x00000000); // lKey
        $fib .= pack('C', 0);          // envr
        $fib .= pack('C', 0);          // flags2
        $fib .= str_repeat("\x00", 4);  // reserved
        $fib .= pack('V', $fibSize);   // fcMin — first byte of the text
        $fib .= pack('V', $fibSize + $textSize); // fcMac — first byte after it

        // csw + FibRgW97 (14 uint16, all zeroed for minimal file)
        $fib .= pack('v', self::FIB_CSW);
        $fib .= str_repeat("\x00", self::FIB_CSW * 2);

        // cslw + FibRgLw97
        $fib .= pack('v', self::FIB_CSLW);
        $rgLw = str_repeat("\x00", self::FIB_CSLW * 4);
        $rgLw = substr_replace($rgLw, pack('V', $fibSize + $textSize), self::FIB_CB_MAC_IDX * 4, 4);
        // Set ccpText at index 3
        $rgLw = substr_replace($rgLw, pack('V', $ccpText), self::FIB_CCP_TEXT_IDX * 4, 4);
        $fib .= $rgLw;

        // cbRgFcLcb + FibRgFcLcb97
        $fib .= pack('v', self::FIB_CBRGFCLCB);
        $rgFcLcb = str_repeat("\x00", self::FIB_CBRGFCLCB * 8);
        // Set fcClx and lcbClx (bytes 0x1A2 and 0x1A6 of the FIB)
        $clxSize = 21; // 1 + 4 + 8 + 8
        $clxOffset = self::FIB_CLX_IDX * 8;
        $rgFcLcb = substr_replace($rgFcLcb, pack('V', 0), $clxOffset, 4);         // fcClx = 0 (start of table stream)
        $rgFcLcb = substr_replace($rgFcLcb, pack('V', $clxSize), $clxOffset + 4, 4); // lcbClx
        $fib .= $rgFcLcb;

        $fib .= pack('v', 0);          // cswNew — no FibRgCswNew before Word 2000

        return $fib;
    }

    /* =============================================================
     | CLX / Piece Table (in 0Table stream)
     |============================================================= */

    private function buildClx(int $ccpText, int $textStartInWordDoc): string
    {
        // Pcdt header
        $clx  = pack('C', 0x02);              // clxt = Pcdt
        $clx .= pack('V', 16);               // lcb: 8 (CPs) + 8 (PCD)

        // PlcPcd — CP array (n+1 entries for n=1 piece)
        $clx .= pack('V', 0);                // aCP[0]
        $clx .= pack('V', $ccpText);         // aCP[1]

        // PCD[0] (8 bytes)
        $clx .= pack('v', 0x0000);           // ABCr
        // fc: bit 30 clear = texte UTF-16LE, fc est le décalage brut
        // (bit 30 posé signifierait CP1252 avec un décalage à diviser par 2).
        $fc = $textStartInWordDoc;
        $clx .= pack('V', $fc);
        $clx .= pack('v', 0x0000);           // prm

        return $clx;
    }
}
