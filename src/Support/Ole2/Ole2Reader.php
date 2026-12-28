<?php

declare(strict_types=1);

namespace Paperdoc\Support\Ole2;

use Paperdoc\Exceptions\ParserException;

/**
 * Lecteur natif du format OLE2 Compound Binary File (Microsoft Structured Storage).
 *
 * Implémente la lecture des fichiers composites binaires (.doc, .xls, .ppt)
 * conformément à la spécification [MS-CFB].
 *
 * Structure :
 *  - Header (512 octets, complétés à un secteur) : magic, taille secteurs, FAT, directory
 *  - FAT : chaîne de secteurs pour chaque flux
 *  - Mini-FAT : chaîne pour les petits flux (< 4096 octets)
 *  - Directory : entrées nommées (Root, WordDocument, 1Table, etc.)
 */
class Ole2Reader
{
    private const MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    private const ENDOFCHAIN = 0xFFFFFFFE;

    private string $data;

    private int $sectorSize;
    private int $miniSectorSize;
    private int $miniStreamCutoff;

    /** @var int[] */
    private array $fat = [];

    /** @var int[] */
    private array $miniFat = [];

    /** @var Ole2DirEntry[] */
    private array $directory = [];

    /** @var array<int, int> pour chaque entrée atteinte par l'arborescence, le storage qui la contient (0 : la racine) */
    private array $parents = [];

    private string $miniStream = '';

    /**
     * @throws ParserException
     */
    public function __construct(string $fileContent)
    {
        $this->data = $fileContent;

        if (strlen($this->data) < 512) {
            throw new ParserException('Fichier OLE2 trop court');
        }

        $magic = substr($this->data, 0, 8);

        if ($magic !== self::MAGIC) {
            throw new ParserException('Signature OLE2 invalide');
        }

        $this->parseHeader();
        $this->buildFat();
        $this->readDirectory();
        $this->mapStorages();
        $this->buildMiniFat();
        $this->loadMiniStream();
    }

    /**
     * @throws ParserException
     */
    public static function fromFile(string $filename): self
    {
        if (! file_exists($filename) || ! is_readable($filename)) {
            throw new ParserException("Fichier introuvable ou illisible : {$filename}");
        }

        $content = file_get_contents($filename);
        if ($content === false) {
            throw new ParserException("Impossible de lire le fichier : {$filename}");
        }

        return new self($content);
    }

    /**
     * Lit un flux (stream) par son nom. Quand un objet incorporé en a un
     * du même nom, c'est celui du fichier lui-même qui est lu.
     *
     * @throws ParserException si le flux n'existe pas
     */
    public function getStream(string $name): string
    {
        $entry = $this->findEntry($name);

        if ($entry === null) {
            throw new ParserException("Flux OLE2 introuvable : {$name}");
        }

        if ($entry->size < $this->miniStreamCutoff && $entry->size > 0) {
            return $this->readMiniStream($entry->startSector, $entry->size);
        }

        return $this->readStream($entry->startSector, $entry->size);
    }

    /**
     * Vérifie si un flux existe.
     *
     * @param bool $includeEmbedded false pour ignorer les flux qui n'existent que dans un
     *                              objet incorporé (storage), et non dans le fichier lui-même
     */
    public function hasStream(string $name, bool $includeEmbedded = true): bool
    {
        return $this->findEntry($name, $includeEmbedded) !== null;
    }

    /**
     * @return string[] Noms de tous les flux disponibles
     */
    public function getStreamNames(): array
    {
        $names = [];

        foreach ($this->directory as $entry) {
            if ($entry->type === Ole2DirEntry::TYPE_STREAM && $entry->name !== '') {
                $names[] = $entry->name;
            }
        }

        return $names;
    }

    /* =============================================================
     | Header Parsing
     |============================================================= */

    private function parseHeader(): void
    {
        $sectorPow = $this->readUint16(30);
        $miniPow   = $this->readUint16(32);

        // [MS-CFB] fixe 512 ou 4096 octets par secteur et 64 par
        // mini-secteur. Hors de ces bornes (larges), l'en-tête est du bruit :
        // un décalage de 64 bits ou plus donnerait des secteurs de taille
        // nulle et des boucles qui n'avancent plus.
        if ($sectorPow < 7 || $sectorPow > 20 || $miniPow < 1 || $miniPow > $sectorPow) {
            throw new ParserException('En-tête OLE2 invalide');
        }

        $this->sectorSize      = 1 << $sectorPow;
        $this->miniSectorSize  = 1 << $miniPow;
        $this->miniStreamCutoff = $this->readUint32(56);
    }

    /* =============================================================
     | FAT (File Allocation Table)
     |============================================================= */

    private function buildFat(): void
    {
        $this->fat = [];

        $numFatSectors    = $this->readUint32(44);
        $difatStart       = $this->readInt32(68);
        $numDifatSectors  = $this->readUint32(72);

        $difatEntries = [];
        for ($i = 0; $i < 109; $i++) {
            $sect = $this->readInt32(76 + $i * 4);
            if ($sect >= 0 && $sect < self::ENDOFCHAIN) {
                $difatEntries[] = $sect;
            }
        }

        $length = strlen($this->data);
        $entriesPerSector = intdiv($this->sectorSize, 4) - 1;

        // Le compteur de l'en-tête n'est pas fiable (jusqu'à 2^32) : la
        // chaîne DIFAT s'arrête au premier secteur hors du fichier ou déjà
        // parcouru.
        /** @var array<int, true> $visited */
        $visited = [];
        $current = $difatStart;

        while ($current >= 0 && $current < self::ENDOFCHAIN && $numDifatSectors > 0 && ! isset($visited[$current])) {
            $visited[$current] = true;
            $offset = $this->sectorOffset($current);

            if ($offset + $this->sectorSize > $length) {
                break;
            }

            for ($i = 0; $i < $entriesPerSector; $i++) {
                $sect = $this->readInt32($offset + $i * 4);
                if ($sect >= 0 && $sect < self::ENDOFCHAIN) {
                    $difatEntries[] = $sect;
                }
            }

            $current = $this->readInt32($offset + $entriesPerSector * 4);
            $numDifatSectors--;
        }

        $entries = intdiv($this->sectorSize, 4);

        // Des secteurs FAT annoncés manquent à la liste et des secteurs du
        // fichier n'ont pas d'entrée : les chaînes qui y passent seraient
        // coupées, et le document rendu vide ou incomplet sans le dire.
        if (count($difatEntries) < $numFatSectors
            && count($difatEntries) * $entries < intdiv($length, $this->sectorSize) - 1) {
            throw new ParserException('Table d\'allocation OLE2 incomplète');
        }

        // Une entrée de FAT par secteur du fichier : au-delà, la liste des
        // secteurs FAT se répète ou ment, et la suivre ferait grossir la
        // table sans rapport avec la taille du fichier.
        $maxEntries = intdiv($length, $this->sectorSize) + $entries;

        foreach ($difatEntries as $fatSector) {
            $offset = $this->sectorOffset($fatSector);

            // L'indice dans la FAT est le numéro du secteur : un secteur FAT
            // absent du fichier (tronqué) décalerait tous les suivants. La
            // table s'arrête là, et les lectures de chaînes s'arrêtent sur
            // la première entrée manquante.
            if ($offset + $this->sectorSize > $length || count($this->fat) >= $maxEntries) {
                break;
            }

            for ($i = 0; $i < $entries; $i++) {
                $this->fat[] = $this->readUint32($offset + $i * 4);
            }
        }
    }

    /* =============================================================
     | Directory
     |============================================================= */

    private function readDirectory(): void
    {
        $this->directory = [];
        $dirStart = $this->readInt32(48);

        $dirData = $this->readStream($dirStart);

        $entrySize = 128;
        $count = (int) floor(strlen($dirData) / $entrySize);

        for ($i = 0; $i < $count; $i++) {
            $raw = substr($dirData, $i * $entrySize, $entrySize);

            if (strlen($raw) < $entrySize) {
                break;
            }

            $entry = new Ole2DirEntry();

            $nameLen = self::u16(substr($raw, 64, 2));
            $nameLen = min($nameLen, 64);

            if ($nameLen > 2) {
                $nameRaw = substr($raw, 0, $nameLen - 2);
                $entry->name = mb_convert_encoding($nameRaw, 'UTF-8', 'UTF-16LE');
            }

            $entry->type        = ord($raw[66]);
            $entry->startSector = self::u32(substr($raw, 116, 4));
            $entry->size        = self::u32(substr($raw, 120, 4));
            $entry->left        = self::u32(substr($raw, 68, 4));
            $entry->right       = self::u32(substr($raw, 72, 4));
            $entry->child       = self::u32(substr($raw, 76, 4));

            $this->directory[] = $entry;
        }
    }

    /**
     * Rattache chaque entrée au storage qui la contient : un objet
     * incorporé (un document Word dans un autre) a ses propres flux, sous
     * les mêmes noms, et l'ordre des entrées ne dit pas lesquels sont ceux
     * du fichier — [MS-CFB] 2.6.
     */
    private function mapStorages(): void
    {
        $this->parents = [];

        foreach ($this->directory as $id => $entry) {
            if ($id !== 0 && $entry->type !== Ole2DirEntry::TYPE_STORAGE) {
                continue;
            }

            // Tous les frères sont parcourus, sans se fier à leur ordre :
            // tous les producteurs n'écrivent pas un arbre trié. Une entrée
            // n'est visitée qu'une fois, quels que soient les liens.
            $pending = [$entry->child];

            while ($pending !== []) {
                $current = array_pop($pending);

                if ($current === 0 || ! isset($this->directory[$current]) || isset($this->parents[$current])) {
                    continue;
                }

                $this->parents[$current] = $id;
                $pending[] = $this->directory[$current]->left;
                $pending[] = $this->directory[$current]->right;
            }
        }
    }

    /* =============================================================
     | Mini-FAT & Mini-Stream
     |============================================================= */

    private function buildMiniFat(): void
    {
        $this->miniFat = [];
        $miniFatStart = $this->readInt32(60);

        if ($miniFatStart < 0 || $miniFatStart >= self::ENDOFCHAIN) {
            return;
        }

        $miniFatData = $this->readStream($miniFatStart);
        $entries = (int) floor(strlen($miniFatData) / 4);

        for ($i = 0; $i < $entries; $i++) {
            $this->miniFat[] = self::u32(substr($miniFatData, $i * 4, 4));
        }
    }

    private function loadMiniStream(): void
    {
        $this->miniStream = '';

        if (empty($this->directory)) {
            return;
        }

        $root = $this->directory[0];

        if ($root->startSector < self::ENDOFCHAIN && $root->size > 0) {
            $this->miniStream = $this->readStream($root->startSector, $root->size);
        }
    }

    /* =============================================================
     | Stream Reading
     |============================================================= */

    private function readStream(int $startSector, int $maxSize = PHP_INT_MAX): string
    {
        $result = '';
        $current = $startSector;
        $remaining = $maxSize;

        /** @var array<int, true> $visited */
        $visited = [];

        while ($current >= 0 && $current < self::ENDOFCHAIN && $remaining > 0) {
            // Une FAT malformée ou hostile peut renvoyer un secteur sur sa
            // propre chaîne. $maxSize vaut PHP_INT_MAX pour le directory et
            // la mini-FAT : sans ce garde-fou la boucle concatène jusqu'à
            // épuisement mémoire (erreur fatale, non rattrapable).
            if (isset($visited[$current])) {
                break;
            }

            $visited[$current] = true;

            $offset = $this->sectorOffset($current);
            $chunk = min($this->sectorSize, $remaining);

            if ($offset + $chunk > strlen($this->data)) {
                break;
            }

            $result .= substr($this->data, $offset, $chunk);
            $remaining -= $chunk;

            if (! isset($this->fat[$current])) {
                break;
            }

            $current = $this->fat[$current];
        }

        if (strlen($result) > $maxSize) {
            $result = substr($result, 0, $maxSize);
        }

        return $result;
    }

    private function readMiniStream(int $startMiniSector, int $size): string
    {
        $result = '';
        $current = $startMiniSector;
        $remaining = $size;

        /** @var array<int, true> $visited */
        $visited = [];

        while ($current >= 0 && $current < self::ENDOFCHAIN && $remaining > 0) {
            if (isset($visited[$current])) {
                break;
            }

            $visited[$current] = true;

            $offset = $current * $this->miniSectorSize;
            $chunk = min($this->miniSectorSize, $remaining);

            if ($offset + $chunk > strlen($this->miniStream)) {
                break;
            }

            $result .= substr($this->miniStream, $offset, $chunk);
            $remaining -= $chunk;

            if (! isset($this->miniFat[$current])) {
                break;
            }

            $current = $this->miniFat[$current];
        }

        return $result;
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    /**
     * L'entrée de ce nom : de préférence celle que la racine contient, à
     * défaut une que l'arborescence n'atteint pas (liens absents ou
     * abîmés), et en dernier lieu celle d'un objet incorporé.
     */
    private function findEntry(string $name, bool $includeEmbedded = true): ?Ole2DirEntry
    {
        $nameLower = strtolower($name);
        $unlinked = null;
        $embedded = null;

        foreach ($this->directory as $id => $entry) {
            if (strtolower($entry->name) !== $nameLower) {
                continue;
            }

            $parent = $this->parents[$id] ?? null;

            if ($parent === 0) {
                return $entry;
            }

            if ($parent === null) {
                $unlinked ??= $entry;
            } else {
                $embedded ??= $entry;
            }
        }

        return $unlinked ?? ($includeEmbedded ? $embedded : null);
    }

    private function sectorOffset(int $sector): int
    {
        // L'en-tête (512 octets) occupe un secteur entier quand ils sont
        // plus grands : version 4, secteurs de 4096 octets — [MS-CFB] 2.2.
        return max(512, $this->sectorSize) + $sector * $this->sectorSize;
    }

    private function readUint16(int $offset): int
    {
        return self::u16(substr($this->data, $offset, 2));
    }

    private function readUint32(int $offset): int
    {
        return self::u32(substr($this->data, $offset, 4));
    }

    private function readInt32(int $offset): int
    {
        $val = self::u32(substr($this->data, $offset, 4));

        if ($val >= 0x80000000) {
            return (int) ($val - 0x100000000);
        }

        return $val;
    }

    private static function u16(string $bin): int
    {
        $parts = unpack('v', $bin);

        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            throw new ParserException('OLE2: failed to unpack uint16');
        }

        return $parts[1];
    }

    private static function u32(string $bin): int
    {
        $parts = unpack('V', $bin);

        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            throw new ParserException('OLE2: failed to unpack uint32');
        }

        return $parts[1];
    }
}
