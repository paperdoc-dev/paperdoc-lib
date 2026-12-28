<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Document\Style\{ParagraphStyle, TextStyle};
use Paperdoc\Enum\Alignment;
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Memory;
use Paperdoc\Support\Ole2\{Ole2Reader, SummaryInformation};

/**
 * Parser pour les fichiers .doc (Word 97-2003, format binaire).
 *
 * Stratégie :
 * 1. Ouvrir le fichier OLE2 Compound Document
 * 2. Lire le flux « WordDocument » pour le FIB (File Information Block)
 * 3. Lire le flux « 0Table » ou « 1Table » pour la Piece Table (CLX)
 * 4. Assembler le texte à partir des morceaux (pieces)
 * 5. Découper en paragraphes sur les marqueurs 0x0D
 * 6. Extraire les metadata depuis le flux « \005SummaryInformation »
 *
 * Référence : [MS-DOC] — Word (.doc) Binary File Format
 *
 * @phpstan-type Fib array{isWord97: bool, ccpText: int, fcClx: int, lcbClx: int, fcPlcfBtePapx: int, lcbPlcfBtePapx: int, tableName: string, fibEndOffset: int}
 * @phpstan-type Piece array{pos: int, fc: int, bytes: int, unit: int}
 */
class DocParser extends AbstractParser implements ParserInterface
{
    /**
     * Marqueurs posés dans le texte à la place des marques que les
     * propriétés de paragraphe désignent : fin de ligne de tableau, et
     * fin de paragraphe à l'intérieur d'une cellule. Ce sont des
     * caractères de contrôle que Word n'emploie pas.
     */
    private const ROW_END = "\x1C";
    private const CELL_PARAGRAPH = "\x1D";

    private const PARAGRAPH_IN_TABLE = 1;
    private const PARAGRAPH_ROW_END = 2;

    /**
     * Mémoire que prennent les objets du modèle, mesurée sous PHP 8.2 et
     * 8.5 et arrondie au-dessus : une cellule avec son paragraphe, une
     * ligne (et le tableau qu'elle peut ouvrir), un paragraphe, une
     * marque sans texte.
     */
    private const BYTES_PER_CELL = 920;
    private const BYTES_PER_ROW = 640;
    private const BYTES_PER_PARAGRAPH = 530;
    private const BYTES_PER_MARK = 56;

    public function supports(string $extension): bool
    {
        return strtolower($extension) === 'doc';
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $ole = Ole2Reader::fromFile($filename);

        $document = new Document('doc');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        // Classeur ou présentation renommés, .docx chiffré… : un document
        // vide passerait pour le contenu du fichier. Le document Word
        // incorporé dans un autre fichier n'en est pas le contenu non plus.
        if (! $ole->hasStream('WordDocument', false)) {
            throw new ParserException("Flux WordDocument introuvable : {$filename} n'est pas un document Word");
        }

        $this->extractSummaryInfo($ole, $document);

        $text = $this->extractText($ole);

        $section = new Section('main');
        $this->buildElements($text, $section);
        $document->addSection($section);

        return $document;
    }

    /* =============================================================
     | Text Extraction via FIB + Piece Table
     |============================================================= */

    private function extractText(Ole2Reader $ole): string
    {
        $wordDoc = $ole->getStream('WordDocument');

        if (strlen($wordDoc) < 68) {
            throw $this->incomplete('le flux WordDocument');
        }

        $fib = $this->parseFib($wordDoc);

        // fcClx est un décalage dans le flux table : 0 est une valeur valide
        // (CLX en tête de flux). Seul lcbClx dit si la Piece Table existe.
        if ($fib['lcbClx'] > 0) {
            try {
                return $this->extractTextFromPieceTable($ole, $wordDoc, $this->getTableStream($ole, $fib), $fib);
            } catch (ParserException $e) {
                // Word 6 et 95 ont un autre FIB : ce qui y est lu comme
                // une Piece Table n'en est pas une, et le texte reste à
                // chercher dans le flux.
                if ($fib['isWord97']) {
                    throw $e;
                }
            }
        }

        if ($fib['ccpText'] > 0) {
            $text = $this->extractInlineText($wordDoc, $fib);

            if ($text !== '') {
                return $text;
            }
        }

        $text = $this->fallbackTextExtraction($wordDoc);

        // Un document vide se reconnaît à son FIB, et se réduit à une marque
        // de paragraphe : ici le texte existe mais n'a pas été trouvé.
        if ($text === '' && ($fib['ccpText'] > 1 || $this->readUint16($wordDoc, 0) !== 0xA5EC)) {
            throw $this->incomplete('le texte du document');
        }

        return $text;
    }

    private function incomplete(string $what): ParserException
    {
        return new ParserException("Fichier Word tronqué ou endommagé : {$what} est introuvable ou incomplet");
    }

    /**
     * Extrait le texte directement depuis WordDocument quand il n'y a pas de CLX.
     * Scan depuis après le FIB pour trouver un bloc UTF-16LE ou CP1252.
     *
     * @param Fib $fib
     */
    private function extractInlineText(string $wordDoc, array $fib): string
    {
        $ccpText = $fib['ccpText'];
        $searchStart = $fib['fibEndOffset'];
        $streamLen = strlen($wordDoc);

        $startOffset = $this->findUtf16LETextStart($wordDoc, $searchStart, $ccpText);

        if ($startOffset !== null) {
            $byteLen = $ccpText * 2;

            if ($startOffset + $byteLen <= $streamLen) {
                $raw = substr($wordDoc, $startOffset, $byteLen);

                return $this->withoutMarkers(mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE'));
            }
        }

        $startOffset = $this->findCp1252TextStart($wordDoc, $searchStart, $ccpText);

        if ($startOffset !== null && $startOffset + $ccpText <= $streamLen) {
            $raw = substr($wordDoc, $startOffset, $ccpText);

            return $this->withoutMarkers(mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'));
        }

        return '';
    }

    /**
     * Un texte lu sans Piece Table n'a pas de tableaux : ROW_END et
     * CELL_PARAGRAPH n'y sont que des caractères parasites.
     */
    private function withoutMarkers(string $text): string
    {
        return str_replace([self::ROW_END, self::CELL_PARAGRAPH], '', $text);
    }

    /**
     * Cherche le debut d'un bloc UTF-16LE (pattern: octet, \x00, octet, \x00)
     * dans les positions candidates alignees a 512 octets.
     */
    private function findUtf16LETextStart(string $data, int $searchFrom, int $ccpText): ?int
    {
        $candidates = [];

        $aligned = (int) (ceil($searchFrom / 512) * 512);

        for ($offset = $aligned; $offset <= $aligned + 4096 && $offset + 20 <= strlen($data); $offset += 512) {
            $candidates[] = $offset;
        }

        foreach ($candidates as $offset) {
            if ($this->looksLikeUtf16LE($data, $offset) && $offset + $ccpText * 2 <= strlen($data)) {
                return $offset;
            }
        }

        return null;
    }

    private function looksLikeUtf16LE(string $data, int $offset): bool
    {
        $sampleLen = min(40, strlen($data) - $offset);

        if ($sampleLen < 10) {
            return false;
        }

        $nullCount = 0;
        $printable = 0;

        for ($i = 0; $i < $sampleLen; $i += 2) {
            $lo = ord($data[$offset + $i]);
            $hi = ord($data[$offset + $i + 1]);

            if ($hi === 0 && ($lo >= 0x20 || $lo === 0x0D || $lo === 0x0A || $lo === 0x09)) {
                $nullCount++;
                $printable++;
            }
        }

        return $printable >= ($sampleLen / 2) * 0.6;
    }

    private function findCp1252TextStart(string $data, int $searchFrom, int $ccpText): ?int
    {
        $aligned = (int) (ceil($searchFrom / 512) * 512);

        for ($offset = $aligned; $offset <= $aligned + 4096 && $offset + 20 <= strlen($data); $offset += 512) {
            $readable = 0;

            for ($i = 0; $i < min(40, strlen($data) - $offset); $i++) {
                $b = ord($data[$offset + $i]);

                if (($b >= 0x20 && $b <= 0x7E) || $b >= 0x80 || $b === 0x0D || $b === 0x0A) {
                    $readable++;
                }
            }

            if ($readable >= 30 && $offset + $ccpText <= strlen($data)) {
                return $offset;
            }
        }

        return null;
    }

    /**
     * @return Fib
     */
    private function parseFib(string $wordDoc): array
    {
        $nFib = $this->readUint16($wordDoc, 2);
        // 0x00C1 est la version de Word 97 et des suivants ; 0x00C0 et
        // 0x00C2 en sont des variantes ([MS-DOC] 2.5.2, note 11).
        $isWord97 = $nFib >= 0x00C0;
        $flags = $this->readUint16($wordDoc, 10);

        // fEncrypted couvre le chiffrement et le masquage XOR ([MS-DOC]
        // 2.5.2) : le texte serait lu, et rendu, sous sa forme chiffrée.
        if (($flags & 0x0100) !== 0) {
            throw new ParserException('Les documents Word protégés par mot de passe ne sont pas supportés');
        }

        $whichTable = ($flags >> 9) & 1;

        $pos = 32;
        $csw = $this->readUint16($wordDoc, $pos);
        $pos += 2 + $csw * 2;

        $cslw = $this->readUint16($wordDoc, $pos);
        $pos += 2;

        $fibRgLwStart = $pos;
        $pos += $cslw * 4;

        $ccpText = ($cslw > 3) ? $this->readInt32($wordDoc, $fibRgLwStart + 3 * 4) : 0;

        $cbRgFcLcb = $this->readUint16($wordDoc, $pos);
        $pos += 2;
        $rgFcLcbStart = $pos;
        $pos += $cbRgFcLcb * 8;

        if ($isWord97 && $pos > strlen($wordDoc)) {
            throw $this->incomplete('le FIB');
        }

        // FibRgCswNew n'existe qu'à partir de Word 2000 (nFib >= 0x0101) —
        // [MS-DOC] 2.5.1. Sur un fichier Word 97 (nFib = 0x00C1) le FIB
        // s'arrête ici : lire un cswNew imaginaire consomme le début du
        // texte et projette fibEndOffset hors du flux.
        if ($nFib >= 0x0101 && $pos + 2 <= strlen($wordDoc)) {
            $cswNew = $this->readUint16($wordDoc, $pos);
            $pos += 2 + $cswNew * 2;
        }

        // [MS-DOC] 2.5.6 numérote les paires fc/lcb de FibRgFcLcb97 :
        // fcClx/lcbClx forment la paire d'indice 33 (les uint32 n° 66 et
        // 67, octet 0x1A2 du FIB), fcPlcfBtePapx/lcbPlcfBtePapx celle
        // d'indice 13.
        [$fcClx, $lcbClx] = $this->readFcLcb($wordDoc, $rgFcLcbStart, $cbRgFcLcb, 33);
        [$fcPapx, $lcbPapx] = $this->readFcLcb($wordDoc, $rgFcLcbStart, $cbRgFcLcb, 13);

        // paperdoc <= 1.1.5 prenait le n° du champ pour celui de la paire
        // et rangeait le CLX à l'indice 66 d'un tableau de 67 paires.
        // Aucun autre producteur n'écrit cette forme, que rien d'autre ne
        // permet de reconnaître : ces fichiers doivent rester lisibles.
        if ($lcbClx === 0 && $cbRgFcLcb === 67) {
            [$fcClx, $lcbClx] = $this->readFcLcb($wordDoc, $rgFcLcbStart, $cbRgFcLcb, 66);
        }

        return [
            'isWord97'       => $isWord97,
            'ccpText'        => max($ccpText, 0),
            'fcClx'          => $fcClx,
            'lcbClx'         => $lcbClx,
            'fcPlcfBtePapx'  => $fcPapx,
            'lcbPlcfBtePapx' => $lcbPapx,
            'tableName'      => $whichTable === 1 ? '1Table' : '0Table',
            'fibEndOffset'   => $pos,
        ];
    }

    /**
     * @return array{0: int, 1: int} fc et lcb de la paire, [0, 0] si le FIB ne va pas jusque-là
     */
    private function readFcLcb(string $wordDoc, int $rgFcLcbStart, int $cbRgFcLcb, int $index): array
    {
        if ($index >= $cbRgFcLcb) {
            return [0, 0];
        }

        return [
            $this->readUint32($wordDoc, $rgFcLcbStart + $index * 8),
            $this->readUint32($wordDoc, $rgFcLcbStart + $index * 8 + 4),
        ];
    }

    /**
     * @param Fib $fib
     *
     * @throws ParserException
     */
    private function getTableStream(Ole2Reader $ole, array $fib): string
    {
        $name = $fib['tableName'];

        if ($ole->hasStream($name, false)) {
            return $ole->getStream($name);
        }

        $alt = $name === '1Table' ? '0Table' : '1Table';

        if ($ole->hasStream($alt, false)) {
            return $ole->getStream($alt);
        }

        throw $this->incomplete('le flux table');
    }

    /**
     * @param Fib $fib
     *
     * @throws ParserException si le texte ou la structure des tableaux sort des flux
     */
    private function extractTextFromPieceTable(Ole2Reader $ole, string $wordDoc, string $tableStream, array $fib): string
    {
        $fcClx  = $fib['fcClx'];
        $lcbClx = $fib['lcbClx'];

        if ($fcClx + $lcbClx > strlen($tableStream)) {
            throw $this->incomplete('la Piece Table');
        }

        $clxData = substr($tableStream, $fcClx, $lcbClx);

        [$text, $pieces] = $this->parseClx($clxData, $wordDoc, $fib['ccpText']);

        $text = $this->markTableStructure($text, $pieces, $ole, $wordDoc, $tableStream, $fib);

        return mb_convert_encoding($text, 'UTF-8', 'UTF-16LE');
    }

    /**
     * Parse la structure CLX et assemble le texte du document principal
     * via les Piece Descriptors.
     *
     * Le texte est rendu en UTF-16LE, une unité par caractère Word : les
     * positions de caractère (CP) de [MS-DOC] s'y retrouvent telles
     * quelles, ce qu'un texte UTF-8 ne permet pas.
     *
     * @return array{0: string, 1: list<Piece>} le texte et l'emplacement de chaque morceau
     *
     * @throws ParserException
     */
    private function parseClx(string $clxData, string $wordDoc, int $ccpText): array
    {
        $pos = 0;
        $clxLen = strlen($clxData);

        while ($pos < $clxLen) {
            $type = ord($clxData[$pos]);

            if ($type === 1) {
                $cbGrpprl = $this->readUint16($clxData, $pos + 1);
                $pos += 3 + $cbGrpprl;
            } elseif ($type === 2) {
                $pos++;

                break;
            } else {
                $pos++;
            }
        }

        if ($pos >= $clxLen) {
            throw $this->incomplete('la Piece Table');
        }

        $pcdt_lcb = $this->readUint32($clxData, $pos);
        $pos += 4;

        $pcdSize = 8;
        $n = (int) (($pcdt_lcb - 4) / (4 + $pcdSize));

        if ($n <= 0 || $pos + ($n + 1) * 4 + $n * $pcdSize > $clxLen) {
            throw $this->incomplete('la Piece Table');
        }

        $cpArr = [];
        for ($i = 0; $i <= $n; $i++) {
            $cpArr[] = $this->readUint32($clxData, $pos + $i * 4);
        }
        $pos += ($n + 1) * 4;

        $text = '';
        $pieces = [];
        $streamLen = strlen($wordDoc);

        for ($i = 0; $i < $n; $i++) {
            $cpStart = $cpArr[$i];
            $cpEnd   = $cpArr[$i + 1];

            // Le document principal occupe les CP [0, ccpText[ ; ce qui
            // suit (notes, en-têtes, zones de texte) n'en fait pas partie.
            if ($ccpText > 0) {
                if ($cpStart >= $ccpText) {
                    break;
                }

                $cpEnd = min($cpEnd, $ccpText);
            }

            $charCount = $cpEnd - $cpStart;

            if ($charCount <= 0) {
                continue;
            }

            $pcdOffset = $pos + $i * $pcdSize;

            $fc = $this->readUint32($clxData, $pcdOffset + 2);

            // Bit 30 (fCompressed) : un octet par caractère, à l'offset
            // fc / 2 ; sinon UTF-16LE à l'offset fc.
            $isCompressed = ($fc & 0x40000000) !== 0;
            $fcRaw = $fc & 0x3FFFFFFF;

            $unit = $isCompressed ? 1 : 2;
            $fileOffset = $isCompressed ? intdiv($fcRaw, 2) : $fcRaw;
            $byteCount = $charCount * $unit;

            if ($fileOffset + $byteCount > $streamLen) {
                throw $this->incomplete('le texte du document');
            }

            // Chaque caractère occupe au moins un octet du flux : une
            // Piece Table qui en annonce davantage fait relire les mêmes
            // octets, et quelques Ko de descripteurs deviendraient des
            // Go de texte.
            if (intdiv(strlen($text), 2) + $charCount > $streamLen) {
                break;
            }

            $raw = substr($wordDoc, $fileOffset, $byteCount);

            $pieces[] = [
                'pos'   => intdiv(strlen($text), 2),
                'fc'    => $fileOffset,
                'bytes' => $byteCount,
                'unit'  => $unit,
            ];

            $text .= $isCompressed ? mb_convert_encoding($raw, 'UTF-16LE', 'Windows-1252') : $raw;
        }

        return [$text, $pieces];
    }

    /* =============================================================
     | Tableaux : propriétés de paragraphe (PAPX)
     |============================================================= */

    /**
     * Dans le texte, une cellule se termine par 0x07 et la ligne par un
     * 0x07 de plus, que rien ne distingue de la marque d'une cellule vide
     * ([MS-DOC] 2.4.3). Seules les propriétés de paragraphe le disent :
     * sprmPFTtp sur la marque de fin de ligne, sprmPFInTable sur les
     * paragraphes d'une cellule. Les marques concernées deviennent
     * ROW_END et CELL_PARAGRAPH ; sans ces propriétés le texte est rendu
     * tel quel. Un fichier qui les annonce mais n'en contient plus
     * qu'une partie est refusé : ses lignes seraient mal découpées.
     *
     * @param list<Piece> $pieces
     * @param Fib         $fib
     *
     * @throws ParserException
     */
    private function markTableStructure(
        string $text,
        array $pieces,
        Ole2Reader $ole,
        string $wordDoc,
        string $tableStream,
        array $fib,
    ): string {
        // Les deux marqueurs ne sont pas des caractères Word ; un fichier
        // qui en contiendrait malgré tout ne doit pas fabriquer de lignes.
        $text = $this->replaceUnit($text, self::ROW_END, "\x00");
        $text = $this->replaceUnit($text, self::CELL_PARAGRAPH, "\x00");

        if (! str_contains($text, "\x07\x00")) {
            return $text;
        }

        $fcPlc  = $fib['fcPlcfBtePapx'];
        $lcbPlc = $fib['lcbPlcfBtePapx'];

        // PlcBtePapx : n + 1 offsets puis n numéros de page (4 octets chacun).
        if ($lcbPlc < 12) {
            return $text;
        }

        if ($fcPlc + $lcbPlc > strlen($tableStream)) {
            throw $this->incomplete('la table des propriétés de paragraphe');
        }

        usort($pieces, static fn (array $a, array $b): int => $a['fc'] <=> $b['fc']);

        $count  = intdiv($lcbPlc - 4, 8);
        $pnBase = $fcPlc + ($count + 1) * 4;
        $dataStream = null;
        $hugeBudget = 0;

        /** @var array<int, int> $hugeFlags indicateurs par position dans le flux Data */
        $hugeFlags = [];

        /** @var array<int, true> $seen */
        $seen = [];

        for ($i = 0; $i < $count; $i++) {
            // PnFkpPapx : numéro de page sur 22 bits, la page fait 512 octets.
            $pn = $this->readUint32($tableStream, $pnBase + $i * 4) & 0x3FFFFF;

            if (isset($seen[$pn])) {
                continue;
            }

            $seen[$pn] = true;
            $page = substr($wordDoc, $pn * 512, 512);

            if (strlen($page) < 512) {
                throw $this->incomplete('une page de propriétés de paragraphe');
            }

            // PapxFkp : rgfc[cpara + 1], rgbx[cpara] (13 octets, le premier
            // est l'offset du PapxInFkp en mots de 16 bits), cpara en
            // dernier octet.
            $cpara  = ord($page[511]);
            $bxBase = ($cpara + 1) * 4;

            if ($bxBase + $cpara * 13 > 511) {
                continue;
            }

            for ($j = 0; $j < $cpara; $j++) {
                $papxOffset = ord($page[$bxBase + $j * 13]) * 2;

                if ($papxOffset === 0) {
                    continue;
                }

                $hugeOffset = null;
                $flags = $this->tableFlags($this->papxGrpprl($page, $papxOffset), $hugeOffset);

                if ($hugeOffset !== null) {
                    if ($dataStream === null) {
                        $dataStream = $ole->hasStream('Data', false) ? $ole->getStream('Data') : '';
                        $hugeBudget = strlen($dataStream);
                    }

                    if (! isset($hugeFlags[$hugeOffset])) {
                        // Ces blocs ne se chevauchent pas : ensemble, ils
                        // tiennent dans le flux. Au-delà, des paragraphes
                        // se partagent les mêmes octets pour faire durer
                        // la lecture.
                        $size = $this->readUint16($dataStream, $hugeOffset);

                        if ($hugeOffset + 2 + $size > strlen($dataStream)) {
                            throw $this->incomplete('le flux Data');
                        }

                        $hugeBudget -= $size;
                        $hugeFlags[$hugeOffset] = $hugeBudget < 0
                            ? 0
                            : $this->tableFlags(substr($dataStream, $hugeOffset + 2, $size));
                    }

                    $flags = $hugeFlags[$hugeOffset];
                }

                if ($flags === 0) {
                    continue;
                }

                // La marque de paragraphe est le dernier caractère avant fcLim.
                $index = $this->characterBefore($pieces, $this->readUint32($page, ($j + 1) * 4));

                if ($index === null) {
                    continue;
                }

                $mark = substr($text, $index * 2, 2);

                if ($mark === "\x07\x00" && ($flags & self::PARAGRAPH_ROW_END) !== 0) {
                    $text[$index * 2] = self::ROW_END;
                } elseif ($mark === "\x0D\x00" && ($flags & self::PARAGRAPH_IN_TABLE) !== 0) {
                    $text[$index * 2] = self::CELL_PARAGRAPH;
                }
            }
        }

        return $text;
    }

    /**
     * Remplace un caractère (unité UTF-16LE < 0x100) par un autre.
     */
    private function replaceUnit(string $utf16, string $search, string $replacement): string
    {
        $offset = 0;

        while (($found = strpos($utf16, $search . "\x00", $offset)) !== false) {
            if ($found % 2 === 0) {
                $utf16[$found] = $replacement;
            }

            $offset = $found + 1;
        }

        return $utf16;
    }

    /**
     * Les sprm (grpprl) d'un PapxInFkp : cb, ou 0 suivi de cb', puis
     * l'istd du style sur 2 octets ([MS-DOC] 2.9.175).
     */
    private function papxGrpprl(string $page, int $offset): string
    {
        $cb = ord($page[$offset]);

        if ($cb === 0) {
            $size  = ord($page[$offset + 1]) * 2;
            $start = $offset + 2;
        } else {
            $size  = $cb * 2 - 1;
            $start = $offset + 1;
        }

        return substr($page, $start + 2, max(0, $size - 2));
    }

    /**
     * Lit dans un grpprl si le paragraphe est dans un tableau
     * (sprmPFInTable) et s'il est la marque de fin de ligne (sprmPFTtp).
     *
     * @param int|null $hugeOffset reçoit la position, dans le flux Data, des propriétés qui remplacent celles-ci
     *
     * @return int combinaison de PARAGRAPH_IN_TABLE et PARAGRAPH_ROW_END
     */
    private function tableFlags(string $grpprl, ?int &$hugeOffset = null): int
    {
        $flags = 0;
        $pos = 0;
        $len = strlen($grpprl);

        while ($pos + 2 <= $len) {
            $sprm = $this->readUint16($grpprl, $pos);
            $pos += 2;
            $size = $this->sprmOperandSize($sprm, $grpprl, $pos);

            if ($size === 0 || $pos + $size > $len) {
                break;
            }

            if ($sprm === 0x2416 || $sprm === 0x2417) {
                $bit = $sprm === 0x2416 ? self::PARAGRAPH_IN_TABLE : self::PARAGRAPH_ROW_END;
                $flags = ord($grpprl[$pos]) !== 0 ? $flags | $bit : $flags & ~$bit;
            } elseif ($sprm === 0x6645 || $sprm === 0x6646) {
                // sprmPHugePapx : les propriétés ne tenaient pas dans la
                // page (ligne de tableau à nombreuses colonnes) ; elles
                // sont dans le flux Data, précédées de leur taille.
                $hugeOffset = $this->readUint32($grpprl, $pos);
            }

            $pos += $size;
        }

        return $flags;
    }

    /**
     * Taille de l'opérande d'un sprm, donnée par ses 3 bits de poids fort
     * (spra) — [MS-DOC] 2.6.1. 0 si elle ne peut pas être lue.
     */
    private function sprmOperandSize(int $sprm, string $grpprl, int $pos): int
    {
        switch ($sprm >> 13) {
            case 0:
            case 1:
                return 1;
            case 2:
            case 4:
            case 5:
                return 2;
            case 3:
                return 4;
            case 7:
                return 3;
        }

        if ($pos >= strlen($grpprl)) {
            return 0;
        }

        // sprmTDefTable et sprmTDefTable10 : taille sur 2 octets, qui
        // compte le reste de l'opérande plus un.
        if ($sprm === 0xD608 || $sprm === 0xD606) {
            return $this->readUint16($grpprl, $pos) + 1;
        }

        $cb = ord($grpprl[$pos]);

        // sprmPChgTabs : 255 signale une taille à recalculer d'après les
        // deux listes de taquets (4 octets par taquet supprimé, 3 par
        // taquet ajouté).
        if ($sprm === 0xC615 && $cb === 255) {
            if ($pos + 1 >= strlen($grpprl)) {
                return 0;
            }

            $deleted = ord($grpprl[$pos + 1]);
            $addedAt = $pos + 2 + $deleted * 4;

            if ($addedAt >= strlen($grpprl)) {
                return 0;
            }

            return 3 + $deleted * 4 + ord($grpprl[$addedAt]) * 3;
        }

        return 1 + $cb;
    }

    /**
     * Position, dans le texte assemblé, du caractère qui précède l'octet
     * $fcLim du flux WordDocument.
     *
     * @param list<Piece> $pieces triés par fc croissant
     */
    private function characterBefore(array $pieces, int $fcLim): ?int
    {
        $low = 0;
        $high = count($pieces) - 1;
        $found = null;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);

            if ($pieces[$mid]['fc'] < $fcLim) {
                $found = $pieces[$mid];
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        if ($found === null) {
            return null;
        }

        $offset = $fcLim - $found['fc'];

        if ($offset > $found['bytes'] || $offset % $found['unit'] !== 0) {
            return null;
        }

        return $found['pos'] + intdiv($offset, $found['unit']) - 1;
    }

    /**
     * Extraction de secours : cherche les blocs de texte lisibles
     * directement dans le flux WordDocument.
     */
    private function fallbackTextExtraction(string $wordDoc): string
    {
        $text = '';
        $len = strlen($wordDoc);

        $start = min(2048, $len);

        $buffer = '';

        for ($i = $start; $i < $len; $i++) {
            $byte = ord($wordDoc[$i]);

            if ($byte >= 0x20 && $byte <= 0x7E || $byte === 0x0D || $byte === 0x0A || $byte === 0x09) {
                $buffer .= chr($byte);
            } else {
                if (mb_strlen($buffer) >= 3) {
                    $text .= $buffer;
                }
                $buffer = '';
            }
        }

        if (mb_strlen($buffer) >= 3) {
            $text .= $buffer;
        }

        return $text;
    }

    /* =============================================================
     | Summary Information (metadata)
     |============================================================= */

    private function extractSummaryInfo(Ole2Reader $ole, Document $document): void
    {
        if (! $ole->hasStream(SummaryInformation::STREAM, false)) {
            return;
        }

        try {
            $summary = SummaryInformation::fromStream($ole->getStream(SummaryInformation::STREAM));

            $title    = $summary->text(SummaryInformation::TITLE);
            $author   = $summary->text(SummaryInformation::AUTHOR);
            $comments = $summary->text(SummaryInformation::COMMENTS);
        } catch (\Throwable) {
            // Metadata non critique
            return;
        }

        if ($title !== null) {
            $document->setTitle($title);
        }

        if ($author !== null) {
            $document->setMetadata('author', $author);
        }

        if ($comments !== null) {
            $document->setMetadata('comments', $comments);
        }
    }

    /* =============================================================
     | Build Document Elements
     |============================================================= */

    private function buildElements(string $text, Section $section): void
    {
        $text = $this->resolveFields($text);

        if (! str_contains($text, self::ROW_END)) {
            $text = $this->cellMarksAsText($text);
            $this->assertFitsInMemory($text);
            $this->addParagraphs($text, $section);

            return;
        }

        $this->assertFitsInMemory($text);

        $rows = explode(self::ROW_END, $text);
        $tail = array_pop($rows);
        $table = null;

        foreach ($rows as $row) {
            $cells = explode("\x07", $row);

            // Chaque cellule se termine par sa marque : le dernier segment
            // est ce qui sépare la dernière cellule de la fin de ligne.
            if (count($cells) > 1 && $cells[count($cells) - 1] === '') {
                array_pop($cells);
            }

            // Les paragraphes d'une cellule portent CELL_PARAGRAPH : une
            // vraie fin de paragraphe dans le premier segment sépare donc
            // le texte qui précède le tableau de sa première cellule.
            $break = $this->lastParagraphBreak($cells[0]);

            if ($break !== null) {
                $this->addParagraphs($this->cellMarksAsText(substr($cells[0], 0, $break)), $section);
                $cells[0] = substr($cells[0], $break + 1);
                $table = null;
            }

            if ($table === null) {
                $table = new Table();
                $section->addElement($table);
            }

            $table->addRow($this->buildRow($cells));
        }

        $this->addParagraphs($this->cellMarksAsText($tail), $section);
    }

    /**
     * Une marque d'un octet devient près d'un Ko d'objets : quelques
     * centaines de Ko de texte peuvent dépasser memory_limit, une erreur
     * fatale que l'appelant ne peut pas intercepter.
     *
     * @throws ParserException
     */
    private function assertFitsInMemory(string $text): void
    {
        $available = Memory::available();

        if ($available === null) {
            return;
        }

        $cells = substr_count($text, "\x07");
        $marks = preg_match_all('/[\r\n\x0C\x0E\x1D]/', $text) ?: 0;
        // Un paragraphe vide n'est pas gardé : seules comptent les marques
        // qui terminent du texte.
        $paragraphs = preg_match_all('/[^\x07\r\n\x0C\x0E\x1C\x1D][\r\n\x0C\x0E\x1D]/', $text) ?: 0;

        // Le texte est encore découpé en lignes, en cellules puis en
        // paragraphes, chaque découpe en étant une copie.
        $needed = strlen($text) * 3
            + $cells * self::BYTES_PER_CELL
            + substr_count($text, self::ROW_END) * self::BYTES_PER_ROW
            + $paragraphs * self::BYTES_PER_PARAGRAPH
            + $marks * self::BYTES_PER_MARK;

        if ($needed > $available) {
            throw new ParserException(sprintf(
                'Document trop volumineux pour la mémoire disponible : %d cellules et %d paragraphes demandent environ %d Mo, il en reste %d',
                $cells,
                $paragraphs,
                intdiv($needed, 1024 * 1024) + 1,
                intdiv($available, 1024 * 1024),
            ));
        }
    }

    /**
     * Un champ s'écrit 0x13 instruction 0x14 résultat 0x15, le résultat
     * étant facultatif ([MS-DOC] 2.8.25) : seul le résultat est du texte
     * (« HYPERLINK "http://…" » n'en est pas, le libellé du lien si).
     * Les champs s'imbriquent, dans l'instruction comme dans le résultat.
     */
    private function resolveFields(string $text): string
    {
        if (! str_contains($text, "\x13")) {
            return $text;
        }

        // Le texte est gardé en morceaux, qu'on retire par la fin quand ils
        // se révèlent être une instruction : recopier un texte qui grandit
        // à chaque champ rendrait quadratique un document qui en imbrique
        // (ou en laisse ouverts) des milliers.
        $parts = [];
        /** @var list<array{from: int, inResult: bool}> $open champs ouverts : premier morceau, et où l'on en est */
        $open = [];
        $pos = 0;
        $len = strlen($text);

        while ($pos < $len) {
            $run = strcspn($text, "\x13\x14\x15", $pos);

            if ($run > 0) {
                $parts[] = substr($text, $pos, $run);
                $pos += $run;
            }

            if ($pos >= $len) {
                break;
            }

            $mark = $text[$pos++];

            if ($mark === "\x13") {
                $open[] = ['from' => count($parts), 'inResult' => false];

                continue;
            }

            $field = array_pop($open);

            if ($field === null) {
                continue;
            }

            if (! $field['inResult']) {
                while (count($parts) > $field['from']) {
                    array_pop($parts);
                }
            }

            if ($mark === "\x14") {
                $open[] = ['from' => $field['from'], 'inResult' => true];
            }
        }

        // Un champ jamais refermé (fichier tronqué) n'emporte pas la fin
        // du document : ce qui suit sa marque est resté dans les morceaux.
        return implode('', $parts);
    }

    /**
     * Rend les marques de cellule que les propriétés de paragraphe n'ont
     * pas permis d'attribuer à une ligne : une ligne par paragraphe,
     * cellules séparées par une tabulation — la forme que DocRenderer
     * écrit. La marque doublée y vaut fin de ligne, ce qu'une cellule
     * vide produit aussi : c'est le mieux que le texte seul permette.
     */
    private function cellMarksAsText(string $text): string
    {
        return str_replace(["\x07\x07", "\x07", self::CELL_PARAGRAPH], ["\r", "\t", "\r"], $text);
    }

    /**
     * Position de la dernière fin de paragraphe (0x0D, saut de page ou
     * de section 0x0C, saut de colonne 0x0E).
     */
    private function lastParagraphBreak(string $text): ?int
    {
        $last = null;

        foreach (["\r", "\n", "\x0C", "\x0E"] as $break) {
            $pos = strrpos($text, $break);

            if ($pos !== false && ($last === null || $pos > $last)) {
                $last = $pos;
            }
        }

        return $last;
    }

    private function addParagraphs(string $text, Section $section): void
    {
        foreach ($this->splitParagraphs($text) as $para) {
            if ($para !== '') {
                $section->addText($para);
            }
        }
    }

    /**
     * @param list<string> $cells
     */
    private function buildRow(array $cells): TableRow
    {
        $row = new TableRow();

        foreach ($cells as $content) {
            $cell = new TableCell();
            $paragraphs = array_filter(
                $this->splitParagraphs(str_replace(self::CELL_PARAGRAPH, "\r", $content)),
                static fn (string $para): bool => $para !== '',
            );

            foreach ($paragraphs === [] ? [''] : $paragraphs as $para) {
                $cell->addElement((new Paragraph())->addRun(new TextRun($para)));
            }

            $row->addCell($cell);
        }

        return $row;
    }

    /**
     * @return list<string> le texte de chaque paragraphe, débarrassé des caractères de structure
     */
    private function splitParagraphs(string $text): array
    {
        $paragraphs = [];

        foreach (preg_split('/\r\n|[\r\n\x0C\x0E]/', $text) ?: [] as $para) {
            // 0x0B est le saut de ligne manuel — « \n » dans un run, comme
            // pour <br> ou <w:br/> —, 0x1E le trait d'union insécable.
            $para = strtr($para, ["\x0B" => "\n", "\x1E" => '-']);

            // Le reste (0x01 image, 0x02 appel de note, 0x05 commentaire,
            // 0x08 dessin, 0x1F césure facultative…) n'a pas de texte.
            $para = preg_replace('/[\x00-\x08\x0E-\x1F]/', '', $para) ?? '';

            // Les tabulations des bords sont gardées : dans une ligne de
            // tableau rendue en texte, elles tiennent la place des
            // cellules vides.
            $paragraphs[] = trim($para) === '' ? '' : trim($para, " \n");
        }

        return $paragraphs;
    }

    /* =============================================================
     | Binary Reading Helpers
     |============================================================= */

    private function readUint16(string $data, int $offset): int
    {
        if ($offset + 2 > strlen($data)) {
            return 0;
        }

        $parts = unpack('v', substr($data, $offset, 2));
        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            return 0;
        }

        return $parts[1];
    }

    private function readUint32(string $data, int $offset): int
    {
        if ($offset + 4 > strlen($data)) {
            return 0;
        }

        $parts = unpack('V', substr($data, $offset, 4));
        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            return 0;
        }

        return $parts[1];
    }

    private function readInt32(string $data, int $offset): int
    {
        if ($offset + 4 > strlen($data)) {
            return 0;
        }

        $parts = unpack('V', substr($data, $offset, 4));
        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            return 0;
        }

        $val = $parts[1];

        if ($val >= 0x80000000) {
            return $val - 0x100000000;
        }

        return $val;
    }
}
