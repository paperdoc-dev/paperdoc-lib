<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

use Paperdoc\Exceptions\RendererException;
use Paperdoc\Support\Text\ArabicShaper;

/**
 * Lecteur de fichier TrueType (.ttf) — juste ce qu'il faut pour embarquer
 * une police dans un PDF en CIDFontType2 / Identity-H.
 *
 * Les 14 polices standard n'existent qu'en WinAnsiEncoding : tout ce qui
 * sort du latin-1 y devient « ? ». Embarquer une police est la seule façon
 * d'écrire du cyrillique, du grec, de l'arabe, du CJK ou du thaï dans un
 * PDF.
 *
 * Tables lues : head, hhea, maxp, hmtx, cmap (formats 4 et 12), OS/2, post.
 *
 * La bibliothèque ne livre aucune donnée de police : le fichier est fourni
 * par l'appelant.
 */
final class TrueTypeFont
{
    /**
     * Tables lues ici ou par {@see TrueTypeSubset} : d'une police à
     * contours glyf, le PDF ne reçoit rien d'autre.
     */
    private const USED_TABLES = [
        'head', 'hhea', 'maxp', 'hmtx', 'cmap', 'loca', 'glyf',
        'OS/2', 'post', 'name', 'cvt ', 'fpgm', 'prep', 'gasp',
    ];

    private string $data;

    /** @var array<string, array{offset: int, length: int}> */
    private array $tables = [];

    private int $sfntVersion = 0x00010000;

    private bool $inCollection = false;

    /** @var array<int, int> point de code Unicode → identifiant de glyphe */
    private array $cmap = [];

    /** @var array<int, int> identifiant de glyphe → chasse en unités de police */
    private array $advances = [];

    /** @var array<int, int> chasses converties en 1000em, au fil des demandes */
    private array $widths = [];

    /** @var array<int, int> identifiant de glyphe → approche gauche */
    private array $leftSideBearings = [];

    private int $indexToLocFormat = 0;

    private int $numberOfHMetrics = 0;

    private int $unitsPerEm = 1000;
    private int $numGlyphs = 0;
    private int $ascender = 0;
    private int $descender = 0;
    private int $capHeight = 0;
    private int $italicAngle = 0;
    private int $flags = 32;

    /** @var array{int, int, int, int} */
    private array $bbox = [0, 0, 1000, 1000];

    private string $postScriptName = 'EmbeddedFont';

    /**
     * @throws RendererException si le fichier n'est pas un TrueType exploitable
     */
    public function __construct(string $fileContent, string $sourceLabel = 'police', int $fontIndex = 0)
    {
        $this->data = $fileContent;

        if (strlen($this->data) < 12) {
            throw new RendererException("Fichier TrueType tronqué : {$sourceLabel}");
        }

        $this->readTableDirectory($sourceLabel, $fontIndex);
        $this->readHead();
        $this->readMaxp();
        $this->readHhea();
        $this->readHmtx();
        $this->readCmap($sourceLabel);
        $this->readOs2();
        $this->readPost();
        $this->readName();
    }

    /**
     * @throws RendererException
     */
    public static function fromFile(string $filename, int $fontIndex = 0): self
    {
        if (! is_file($filename) || ! is_readable($filename)) {
            throw new RendererException("Police introuvable ou illisible : {$filename}");
        }

        $content = file_get_contents($filename);

        if ($content === false) {
            throw new RendererException("Impossible de lire la police : {$filename}");
        }

        return new self($content, $filename, $fontIndex);
    }

    /**
     * Les contours sont-ils décrits en CFF (Compact Font Format, typique
     * des .otf) plutôt qu'en glyf ? Cela change la façon dont le PDF doit
     * embarquer la police, et interdit le sous-ensemble.
     */
    public function isCff(): bool
    {
        return isset($this->tables['CFF ']) && ! isset($this->tables['glyf']);
    }

    public function isSubsettable(): bool
    {
        return isset($this->tables['glyf']) && isset($this->tables['loca']);
    }

    public function getData(): string { return $this->data; }

    /**
     * Fichier de police ne contenant que cette face. getData() rend le
     * fichier lu tel quel : pour une collection c'est le conteneur entier,
     * qui n'est pas un programme de police qu'un PDF puisse embarquer.
     *
     * @throws RendererException si les tables de la face se recouvrent
     */
    public function getStandaloneData(): string
    {
        if (! $this->inCollection) {
            return $this->data;
        }

        // Une face tient dans sa collection. Un répertoire abîmé, lui, peut
        // désigner des milliers de fois les mêmes octets : on compte donc
        // chaque table, y compris celles qui partagent un même intervalle.
        if (array_sum(array_column($this->tables, 'length')) > strlen($this->data)) {
            throw new RendererException("Collection TrueType corrompue : {$this->postScriptName}");
        }

        $tables = [];

        foreach ($this->tables as $tag => $entry) {
            $tables[$tag] = substr($this->data, $entry['offset'], $entry['length']);
        }

        return SfntWriter::assemble($this->sfntVersion, $tables);
    }

    public function getUnitsPerEm(): int { return $this->unitsPerEm; }

    public function getIndexToLocFormat(): int { return $this->indexToLocFormat; }

    public function getNumberOfHMetrics(): int { return $this->numberOfHMetrics; }

    /**
     * Contenu brut d'une table, null si absente.
     */
    public function getTable(string $tag): ?string
    {
        if (! isset($this->tables[$tag])) {
            return null;
        }

        $entry = $this->tables[$tag];

        return substr($this->data, $entry['offset'], $entry['length']);
    }

    /**
     * Chasse en unités de police (et non en millièmes d'em), telle qu'elle
     * doit être réécrite dans une table hmtx.
     */
    public function rawAdvance(int $glyphId): int
    {
        return $this->advances[$glyphId] ?? 0;
    }

    public function rawLeftSideBearing(int $glyphId): int
    {
        return $this->leftSideBearings[$glyphId] ?? 0;
    }

    public function getPostScriptName(): string { return $this->postScriptName; }

    public function getNumGlyphs(): int { return $this->numGlyphs; }

    public function getItalicAngle(): int { return $this->italicAngle; }

    public function getFlags(): int { return $this->flags; }

    /** @return array{int, int, int, int} en unités de 1000em */
    public function getBoundingBox(): array
    {
        return array_map(fn (int $v): int => $this->toThousandths($v), $this->bbox);
    }

    public function getAscender(): int { return $this->toThousandths($this->ascender); }

    public function getDescender(): int { return $this->toThousandths($this->descender); }

    public function getCapHeight(): int
    {
        return $this->capHeight !== 0 ? $this->toThousandths($this->capHeight) : $this->getAscender();
    }

    /**
     * Identifiant de glyphe d'un point de code, 0 (.notdef) si absent.
     *
     * Une police peut avoir une lettre arabe sans ses formes contextuelles,
     * qu'elle réserve à ses tables GSUB : le glyphe de la lettre tient lieu
     * de la forme manquante, détaché mais lisible.
     */
    public function glyphForCodepoint(int $codepoint): int
    {
        return $this->cmap[$codepoint] ?? $this->glyphOfBaseLetter($codepoint);
    }

    private function glyphOfBaseLetter(int $codepoint): int
    {
        $letters = ArabicShaper::baseCodepoints($codepoint);

        // Une ligature vaut deux lettres : aucun glyphe seul ne la remplace.
        return count($letters) === 1 ? $this->cmap[$letters[0]] ?? 0 : 0;
    }

    /**
     * Chasse d'un glyphe en unités de 1000em, l'unité des largeurs PDF.
     */
    public function glyphWidth(int $glyphId): int
    {
        return $this->widths[$glyphId] ??= $this->toThousandths($this->advances[$glyphId] ?? 0);
    }

    /**
     * Suite d'identifiants de glyphes correspondant au texte UTF-8.
     *
     * @return int[]
     */
    public function glyphsForText(string $text): array
    {
        $glyphs = [];

        foreach ($this->codepoints($text) as $codepoint) {
            $glyphs[] = $this->glyphForCodepoint($codepoint);
        }

        return $glyphs;
    }

    /**
     * Points de code du texte, dans l'ordre.
     *
     * @return list<int>
     */
    public function codepoints(string $text): array
    {
        $codepoints = [];

        // Par tranches : cette méthode est appelée à chaque mesure, donc à
        // chaque coupure de ligne envisagée, et un unpack par caractère s'y
        // paie cher ; un seul pour tout le texte demanderait un second
        // tableau aussi gros que le résultat.
        foreach (str_split(mb_convert_encoding($text, 'UTF-32BE', 'UTF-8'), 8192) as $chunk) {
            foreach (unpack('N*', $chunk) ?: [] as $codepoint) {
                if (is_int($codepoint)) {
                    $codepoints[] = $codepoint;
                }
            }
        }

        return $codepoints;
    }

    /* =============================================================
     | Lecture des tables
     |============================================================= */

    private function readTableDirectory(string $sourceLabel, int $fontIndex): void
    {
        $base = 0;

        // 'ttcf' : collection de plusieurs polices dans un seul fichier.
        // L'en-tête donne le décalage du répertoire de tables de chacune.
        if ($this->uint32(0) === 0x74746366) {
            $numFonts = $this->uint32(8);

            if ($numFonts === 0) {
                throw new RendererException("Collection TrueType vide : {$sourceLabel}");
            }

            if ($fontIndex < 0 || $fontIndex >= $numFonts) {
                throw new RendererException(sprintf(
                    'Police %d absente de la collection (%d disponible%s) : %s',
                    $fontIndex,
                    $numFonts,
                    $numFonts > 1 ? 's' : '',
                    $sourceLabel,
                ));
            }

            $base = $this->uint32(12 + $fontIndex * 4);
            $this->inCollection = true;
        }

        $version = $this->uint32($base);

        // 0x00010000 = contours TrueType, 'OTTO' = contours CFF.
        // Les deux exposent les mêmes tables de métriques et de cmap.
        if ($version !== 0x00010000 && $version !== 0x4F54544F && $version !== 0x74727565) {
            throw new RendererException(
                "Signature de police inconnue : {$sourceLabel}"
            );
        }

        $this->sfntVersion = $version;
        $numTables = $this->uint16($base + 4);
        $pastTheEnd = [];

        for ($i = 0; $i < $numTables; $i++) {
            $entry = $base + 12 + $i * 16;

            if ($entry + 16 > strlen($this->data)) {
                throw new RendererException("Fichier TrueType tronqué : {$sourceLabel}");
            }

            $tag = substr($this->data, $entry, 4);
            $offset = $this->uint32($entry + 8);
            $length = $this->uint32($entry + 12);

            if ($offset + $length > strlen($this->data)) {
                $pastTheEnd[] = $tag;

                continue;
            }

            $this->tables[$tag] = ['offset' => $offset, 'length' => $length];
        }

        // Le répertoire est en tête : un fichier coupé en cours de transfert
        // l'a toujours au complet, et perd ses contours sans rien dire. Sans
        // glyf la police est embarquée entière, donc toutes ses tables
        // comptent ; avec, une table inutilisée peut manquer sans dommage.
        foreach ($pastTheEnd as $tag) {
            if (! isset($this->tables['glyf']) || in_array($tag, self::USED_TABLES, true)) {
                throw new RendererException(sprintf(
                    'Fichier TrueType tronqué (table « %s ») : %s',
                    preg_replace('/[^\x20-\x7E]/', '?', $tag),
                    $sourceLabel,
                ));
            }
        }

        $required = ['head', 'hhea', 'maxp', 'hmtx', 'cmap'];

        // Sans loca, rien ne situe les contours dans glyf.
        if (isset($this->tables['glyf'])) {
            $required[] = 'loca';
        }

        foreach ($required as $tag) {
            if (! isset($this->tables[$tag])) {
                throw new RendererException("Table TrueType « {$tag} » absente : {$sourceLabel}");
            }
        }

        if (! isset($this->tables['glyf']) && ! isset($this->tables['CFF '])) {
            // CFF2 est le format des polices variables : l'embarquer
            // demanderait d'en figer une instance, ce que PDF ne fait pas.
            if (isset($this->tables['CFF2'])) {
                throw new RendererException(
                    "Police variable (CFF2) non prise en charge, fournir une instance statique : {$sourceLabel}"
                );
            }

            throw new RendererException(
                "Ni contours TrueType (glyf) ni CFF : {$sourceLabel}"
            );
        }
    }

    private function readHead(): void
    {
        $head = $this->tables['head']['offset'];

        $this->unitsPerEm = max(1, $this->uint16($head + 18));
        $this->indexToLocFormat = $this->int16($head + 50);
        $this->bbox = [
            $this->int16($head + 36),
            $this->int16($head + 38),
            $this->int16($head + 40),
            $this->int16($head + 42),
        ];
    }

    private function readMaxp(): void
    {
        $this->numGlyphs = $this->uint16($this->tables['maxp']['offset'] + 4);
    }

    private function readHhea(): void
    {
        $hhea = $this->tables['hhea']['offset'];

        $this->ascender  = $this->int16($hhea + 4);
        $this->descender = $this->int16($hhea + 6);
    }

    private function readHmtx(): void
    {
        $numberOfHMetrics = max(1, $this->uint16($this->tables['hhea']['offset'] + 34));
        $this->numberOfHMetrics = $numberOfHMetrics;
        $hmtx = $this->tables['hmtx']['offset'];

        $last = 0;

        for ($gid = 0; $gid < $this->numGlyphs; $gid++) {
            if ($gid < $numberOfHMetrics) {
                $last = $this->uint16($hmtx + $gid * 4);
                $this->leftSideBearings[$gid] = $this->int16($hmtx + $gid * 4 + 2);
            } else {
                // Au-delà de numberOfHMetrics les glyphes reprennent la
                // dernière chasse : c'est ainsi que les polices monochasse
                // compressent leur table. Seules les approches suivent.
                $this->leftSideBearings[$gid] = $this->int16(
                    $hmtx + $numberOfHMetrics * 4 + ($gid - $numberOfHMetrics) * 2
                );
            }

            $this->advances[$gid] = $last;
        }
    }

    private function readCmap(string $sourceLabel): void
    {
        $cmap = $this->tables['cmap']['offset'];
        $numSubtables = $this->uint16($cmap + 2);

        $candidates = [];

        for ($i = 0; $i < $numSubtables; $i++) {
            $rec = $cmap + 4 + $i * 8;
            $platform = $this->uint16($rec);
            $encoding = $this->uint16($rec + 2);
            $offset = $cmap + $this->uint32($rec + 4);

            // Priorité : Unicode complet (3,10) > BMP (3,1) > Unicode (0,x)
            $priority = match (true) {
                $platform === 3 && $encoding === 10 => 3,
                $platform === 3 && $encoding === 1  => 2,
                $platform === 0 && $encoding <= 6   => 1,
                default                             => 0,
            };

            // Un couple plateforme/encodage n'apparaît qu'une fois : c'est
            // ce qui borne le nombre de sous-tables à lire.
            if ($priority > 0) {
                $candidates["{$platform}/{$encoding}"] ??= ['priority' => $priority, 'offset' => $offset];
            }
        }

        if ($candidates === []) {
            throw new RendererException("Aucune table cmap Unicode exploitable : {$sourceLabel}");
        }

        // Fusion, priorité croissante : une sous-table format 12 n'est pas
        // toujours un sur-ensemble du format 4 — certaines polices n'y
        // mettent que le supplémentaire et laissent l'ASCII au format 4.
        // N'en garder qu'une perdait tout un pan du répertoire.
        usort($candidates, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

        $read = 0;

        foreach ($candidates as $candidate) {
            $format = $this->uint16($candidate['offset']);

            if ($format === 4) {
                $this->readCmapFormat4($candidate['offset'], $sourceLabel);
                $read++;
            } elseif ($format === 12) {
                $this->readCmapFormat12($candidate['offset'], $sourceLabel);
                $read++;
            }
        }

        if ($read === 0 || $this->cmap === []) {
            throw new RendererException(
                "Aucune sous-table cmap au format 4 ou 12 : {$sourceLabel}"
            );
        }
    }

    /**
     * Les segments d'une table valide sont disjoints : ensemble, ils ne
     * couvrent jamais plus de codes que le plan de base n'en compte. Au-delà
     * la table est corrompue, et la suivre coûterait un temps sans rapport
     * avec la taille du fichier.
     */
    private function readCmapFormat4(int $offset, string $sourceLabel): void
    {
        $segCountX2 = $this->uint16($offset + 6);
        $segCount = intdiv($segCountX2, 2);

        $endCodes    = $offset + 14;
        $startCodes  = $endCodes + $segCountX2 + 2;
        $idDeltas    = $startCodes + $segCountX2;
        $idRangeOffs = $idDeltas + $segCountX2;

        if ($idRangeOffs + $segCountX2 > $this->cmapEnd()) {
            throw new RendererException("Table cmap corrompue : {$sourceLabel}");
        }

        $budget = 0x10000;

        for ($seg = 0; $seg < $segCount; $seg++) {
            $end   = $this->uint16($endCodes + $seg * 2);
            $start = $this->uint16($startCodes + $seg * 2);
            $delta = $this->int16($idDeltas + $seg * 2);
            $rangeOffsetPos = $idRangeOffs + $seg * 2;
            $rangeOffset = $this->uint16($rangeOffsetPos);

            if ($start > $end) {
                continue;
            }

            $budget -= $end - $start + 1;

            if ($budget < 0) {
                throw new RendererException("Table cmap corrompue : {$sourceLabel}");
            }

            for ($code = $start; $code <= $end && $code !== 0xFFFF; $code++) {
                if ($rangeOffset === 0) {
                    $gid = ($code + $delta) & 0xFFFF;
                } else {
                    $glyphPos = $rangeOffsetPos + $rangeOffset + ($code - $start) * 2;

                    if ($glyphPos + 2 > strlen($this->data)) {
                        continue;
                    }

                    $gid = $this->uint16($glyphPos);

                    if ($gid !== 0) {
                        $gid = ($gid + $delta) & 0xFFFF;
                    }
                }

                if ($gid !== 0 && $gid < $this->numGlyphs) {
                    $this->cmap[$code] = $gid;
                }
            }
        }
    }

    /**
     * Même borne que pour le format 4, sur l'espace Unicode entier.
     */
    private function readCmapFormat12(int $offset, string $sourceLabel): void
    {
        $nGroups = $this->uint32($offset + 12);

        if ($offset + 16 + $nGroups * 12 > $this->cmapEnd()) {
            throw new RendererException("Table cmap corrompue : {$sourceLabel}");
        }

        $budget = 0x110000;

        for ($g = 0; $g < $nGroups; $g++) {
            $rec = $offset + 16 + $g * 12;

            $start = $this->uint32($rec);
            $end   = $this->uint32($rec + 4);
            $gid   = $this->uint32($rec + 8);

            if ($start > $end || $end > 0x10FFFF) {
                continue;
            }

            $budget -= $end - $start + 1;

            if ($budget < 0) {
                throw new RendererException("Table cmap corrompue : {$sourceLabel}");
            }

            // Un groupe numérote ses glyphes à la suite : il ne peut pas en
            // nommer plus que la police n'en contient.
            $end = min($end, $start + $this->numGlyphs - 1 - $gid);

            for ($code = $start; $code <= $end; $code++) {
                $this->cmap[$code] = $gid + ($code - $start);
            }
        }
    }

    private function cmapEnd(): int
    {
        return $this->tables['cmap']['offset'] + $this->tables['cmap']['length'];
    }

    private function readOs2(): void
    {
        if (! isset($this->tables['OS/2'])) {
            return;
        }

        $os2 = $this->tables['OS/2']['offset'];
        $version = $this->uint16($os2);

        if ($version >= 2 && $os2 + 90 <= strlen($this->data)) {
            $this->capHeight = $this->int16($os2 + 88);
        }

        // fsSelection bit 0 = italique, bit 5 = gras
        $fsSelection = $this->uint16($os2 + 62);

        if (($fsSelection & 0x01) !== 0) {
            $this->flags |= 64; // Italic
        }
    }

    private function readPost(): void
    {
        if (! isset($this->tables['post'])) {
            return;
        }

        $post = $this->tables['post']['offset'];

        // italicAngle est un Fixed 16.16 ; seule la partie entière importe
        // pour le descripteur de police PDF.
        $this->italicAngle = $this->int16($post + 4);

        $isFixedPitch = $this->uint32($post + 12);

        if ($isFixedPitch !== 0) {
            $this->flags |= 1; // FixedPitch
        }
    }

    private function readName(): void
    {
        if (! isset($this->tables['name'])) {
            return;
        }

        $name = $this->tables['name']['offset'];
        $count = $this->uint16($name + 2);
        $stringOffset = $name + $this->uint16($name + 4);

        for ($i = 0; $i < $count; $i++) {
            $rec = $name + 6 + $i * 12;

            if ($rec + 12 > strlen($this->data)) {
                break;
            }

            // nameID 6 = nom PostScript
            if ($this->uint16($rec + 6) !== 6) {
                continue;
            }

            $platform = $this->uint16($rec);
            $length = $this->uint16($rec + 8);
            $offset = $stringOffset + $this->uint16($rec + 10);

            if ($length === 0 || $offset + $length > strlen($this->data)) {
                continue;
            }

            // Un nom PDF ne dépasse pas 127 caractères, soit 254 octets en
            // UTF-16. Lire plus coûterait cher sans rien apporter : une
            // table abîmée peut répéter 65 535 fois une chaîne de 64 Ko.
            $raw = substr($this->data, $offset, min($length, 254));
            $value = $platform === 3
                ? (mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE') ?: '')
                : $raw;

            $value = preg_replace('/[^A-Za-z0-9\-]/', '', $value) ?? '';

            if ($value !== '') {
                $this->postScriptName = substr($value, 0, 127);

                return;
            }
        }
    }

    /* =============================================================
     | Primitives binaires
     |============================================================= */

    private function toThousandths(int $value): int
    {
        return (int) round($value * 1000 / $this->unitsPerEm);
    }

    private function uint16(int $offset): int
    {
        if ($offset + 2 > strlen($this->data)) {
            return 0;
        }

        $unpacked = unpack('n', substr($this->data, $offset, 2));

        return $unpacked !== false && is_int($unpacked[1]) ? $unpacked[1] : 0;
    }

    private function int16(int $offset): int
    {
        $value = $this->uint16($offset);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private function uint32(int $offset): int
    {
        if ($offset + 4 > strlen($this->data)) {
            return 0;
        }

        $unpacked = unpack('N', substr($this->data, $offset, 4));

        return $unpacked !== false && is_int($unpacked[1]) ? $unpacked[1] : 0;
    }
}
