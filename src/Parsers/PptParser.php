<?php

declare(strict_types=1);

namespace Paperdoc\Parsers;

use Paperdoc\Contracts\{DocumentInterface, ParserInterface};
use Paperdoc\Document\{Document, Section};
use Paperdoc\Exceptions\ParserException;
use Paperdoc\Support\Ole2\{Ole2Reader, SummaryInformation};

/**
 * Parser pour les fichiers .ppt (PowerPoint 97-2003, format binaire).
 *
 * Stratégie :
 * 1. Ouvrir le fichier OLE2 via le flux « PowerPoint Document »
 * 2. Retrouver les objets (document, slides) par le répertoire des
 *    positions, auquel mène le flux « Current User »
 * 3. Suivre la liste des slides du document, dans son ordre
 * 4. Pour chaque slide, extraire le texte de ses zones de texte :
 *    TextCharsAtom (UTF-16LE) et TextBytesAtom (CP1252). Les masques, les
 *    pages de notes et les étiquettes (CString) ne sont pas son contenu.
 *
 * Référence : [MS-PPT] — PowerPoint (.ppt) Binary File Format
 */
class PptParser extends AbstractParser implements ParserInterface
{
    private const RECORD_DOCUMENT             = 0x03E8;
    private const RECORD_SLIDE                = 0x03EE;
    private const RECORD_NOTES                = 0x03F0;
    private const RECORD_SLIDE_PERSIST_ATOM   = 0x03F3;
    private const RECORD_MAIN_MASTER          = 0x03F8;
    private const RECORD_DRAWING              = 0x040C;
    private const RECORD_OUTLINE_TEXT_REF     = 0x0F9E;
    private const RECORD_TEXT_HEADER_ATOM     = 0x0F9F;
    private const RECORD_TEXT_CHARS_ATOM      = 0x0FA0;
    private const RECORD_TEXT_BYTES_ATOM      = 0x0FA8;
    private const RECORD_HANDOUT              = 0x0FC9;
    private const RECORD_SLIDE_LIST_WITH_TEXT = 0x0FF0;
    private const RECORD_USER_EDIT_ATOM       = 0x0FF5;
    private const RECORD_PERSIST_DIRECTORY    = 0x1772;

    public function supports(string $extension): bool
    {
        return strtolower($extension) === 'ppt';
    }

    public function parse(string $filename): DocumentInterface
    {
        return $this->guard($filename, fn (): DocumentInterface => $this->parseFile($filename));
    }

    private function parseFile(string $filename): DocumentInterface
    {
        $this->assertFileReadable($filename);

        $ole = Ole2Reader::fromFile($filename);
        $document = new Document('ppt');
        $document->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        $this->extractSummaryInfo($ole, $document);

        $streamName = $ole->hasStream('PowerPoint Document') ? 'PowerPoint Document' : null;

        if ($streamName === null) {
            foreach ($ole->getStreamNames() as $name) {
                if (stripos($name, 'powerpoint') !== false) {
                    $streamName = $name;
                    break;
                }
            }
        }

        // Classeur ou document renommé… : un document vide passerait pour
        // le contenu du fichier.
        if ($streamName === null) {
            throw new ParserException("Flux PowerPoint Document introuvable : {$filename} n'est pas une présentation PowerPoint");
        }

        $slides = $this->extractSlideTexts(
            $ole->getStream($streamName),
            // CurrentUserAtom.offsetToCurrentEdit
            $ole->hasStream('Current User', false) ? $this->readUint32($ole->getStream('Current User'), 16) : 0,
        );

        foreach ($slides as $i => $texts) {
            $section = new Section('slide-' . ($i + 1));

            foreach ($texts as $text) {
                $text = trim($text);
                if ($text !== '') {
                    $section->addText($text);
                }
            }

            if (! empty($section->getElements())) {
                $document->addSection($section);
            }
        }

        return $document;
    }

    /* =============================================================
     | Text Extraction
     |============================================================= */

    /**
     * @param int $currentEdit position du dernier UserEditAtom selon le flux « Current User »
     *
     * @return array<int, string[]> textes de chaque slide
     */
    private function extractSlideTexts(string $stream, int $currentEdit): array
    {
        $end = strlen($stream);
        $documents = [];
        $containers = []; // slides, dans l'ordre du flux
        $edit = null;

        foreach ($this->childRecords($stream, 0, $end) as $record) {
            match ($record['type']) {
                self::RECORD_DOCUMENT       => $documents[] = $record,
                self::RECORD_SLIDE          => $containers[] = $record,
                self::RECORD_USER_EDIT_ATOM => $edit = $record['start'] - 8,
                default                     => null,
            };
        }

        if ($this->recordAt($stream, $currentEdit, self::RECORD_USER_EDIT_ATOM) !== null) {
            $edit = $currentEdit;
        }

        [$persist, $documentId] = $this->readPersistDirectory($stream, $edit);

        $current = $this->recordAt($stream, $persist[$documentId] ?? -1, self::RECORD_DOCUMENT);
        $document = $current ?? $documents[count($documents) - 1] ?? null;
        $listed = $document === null ? [] : $this->listSlides($stream, $document);

        // Présentation vide : les slides supprimées sont encore dans le flux.
        if ($current !== null && $listed === []) {
            return [];
        }

        $slides = $this->locateSlides($stream, $listed, $persist);

        // Répertoire inutilisable : la n-ième slide de la liste est la
        // n-ième du flux. Sans liste non plus, il ne reste que celles-ci.
        if (! in_array(true, array_map(is_array(...), $slides), true)) {
            foreach ($containers as $i => $container) {
                if ($listed === [] || isset($listed[$i])) {
                    $slides[$i] = $container;
                }
            }
        }

        if ($slides !== []) {
            $texts = [];

            foreach ($slides as $i => $slide) {
                $texts[$i] = $this->slideTexts($stream, $slide, $listed[$i]['texts'] ?? []);
            }

            return $texts;
        }

        return $this->groupTextsIntoSlides(
            array_values(array_filter($this->looseTexts($stream), static fn (string $text): bool => $text !== '')),
        );
    }

    /**
     * Positions des objets du fichier. Un enregistrement rapide ajoute à la
     * fin du flux les objets modifiés et un répertoire qui ne liste qu'eux :
     * les répertoires se lisent du plus récent au plus ancien, et la
     * première position rencontrée est la bonne.
     *
     * @return array{array<int, int>, int} position par identifiant, identifiant du document
     */
    private function readPersistDirectory(string $stream, ?int $edit): array
    {
        $persist = [];
        $documentId = null;
        $seen = [];
        // Les répertoires d'un fichier valide sont disjoints : à eux tous,
        // ils ne dépassent pas le flux. Sans cette limite, un petit fichier
        // dont ils se recouvrent demanderait un travail sans fin.
        $unread = strlen($stream);

        while ($edit !== null && ! isset($seen[$edit])) {
            $seen[$edit] = true;
            $atom = $this->recordAt($stream, $edit, self::RECORD_USER_EDIT_ATOM);

            if ($atom === null) {
                break;
            }

            $documentId ??= $this->readUint32($stream, $atom['start'] + 16);
            $offset = $this->readUint32($stream, $atom['start'] + 12);
            $directory = isset($seen[$offset]) ? null : $this->recordAt($stream, $offset, self::RECORD_PERSIST_DIRECTORY);
            $seen[$offset] = true;

            if ($directory !== null) {
                $pos = $directory['start'];
                $end = min($directory['end'], $pos + $unread);
                $unread -= $end - $pos;

                while ($pos + 4 <= $end) {
                    // Premier identifiant sur 20 bits, nombre de positions sur 12.
                    $entry = $this->readUint32($stream, $pos);
                    $pos += 4;

                    for ($i = 0; $i < $entry >> 20 && $pos + 4 <= $end; $i++, $pos += 4) {
                        $persist[($entry & 0xFFFFF) + $i] ??= $this->readUint32($stream, $pos);
                    }
                }
            }

            $edit = $this->readUint32($stream, $atom['start'] + 8); // offsetLastEdit
        }

        return [$persist, $documentId ?? 0];
    }

    /**
     * Slides de la présentation, dans l'ordre, avec les textes de leurs
     * espaces réservés : PowerPoint les range ici, et la forme qui les
     * affiche n'en donne que le rang.
     *
     * @param array{type: int, instance: int, start: int, end: int} $document
     *
     * @return list<array{ref: int, texts: list<string>}>
     */
    private function listSlides(string $stream, array $document): array
    {
        $refs = [];
        $texts = [];

        foreach ($this->childRecords($stream, $document['start'], $document['end']) as $list) {
            // Instances 1 et 2 : listes des masques et des pages de notes.
            if ($list['type'] !== self::RECORD_SLIDE_LIST_WITH_TEXT || $list['instance'] !== 0) {
                continue;
            }

            foreach ($this->childRecords($stream, $list['start'], $list['end']) as $record) {
                if ($record['type'] === self::RECORD_SLIDE_PERSIST_ATOM) {
                    $refs[] = $this->readUint32($stream, $record['start']);

                    continue;
                }

                $slide = count($refs) - 1;

                if ($record['type'] === self::RECORD_TEXT_HEADER_ATOM) {
                    // Ouvre un texte, même vide : il compte dans les rangs.
                    $texts[$slide][] = '';

                    continue;
                }

                $text = $this->recordText($stream, $record);

                if ($text !== null) {
                    $texts[$slide][max(0, count($texts[$slide] ?? []) - 1)] = $text;
                }
            }
        }

        $slides = [];

        foreach ($refs as $i => $ref) {
            $slides[] = ['ref' => $ref, 'texts' => array_values($texts[$i] ?? [])];
        }

        return $slides;
    }

    /**
     * @param list<array{ref: int, texts: list<string>}> $listed
     * @param array<int, int>                            $persist
     *
     * @return array<int, array{type: int, instance: int, start: int, end: int}|null> conteneur de chaque slide de la liste
     */
    private function locateSlides(string $stream, array $listed, array $persist): array
    {
        $slides = [];
        $found = [];
        $seen = [];

        foreach ($listed as $i => $slide) {
            $offset = $persist[$slide['ref']] ?? -1;
            // Un conteneur n'appartient qu'à une slide : relu à chaque
            // mention, un petit fichier demanderait un travail sans fin.
            $container = isset($seen[$offset]) ? null : $this->recordAt($stream, $offset, self::RECORD_SLIDE);
            $seen[$offset] = true;
            $slides[$i] = $container;

            if ($container !== null) {
                $found[$i] = $container;
            }
        }

        // Pour la même raison, un conteneur s'arrête où commence le suivant
        // dans le flux, quelle que soit la longueur qu'il annonce : ceux
        // d'un fichier valide sont disjoints.
        uasort($found, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        $next = strlen($stream);

        foreach ($found as $i => $container) {
            $position = $container['start'] - 8;
            $container['end'] = min($container['end'], $next);
            $slides[$i] = $container;
            $next = $position;
        }

        return $slides;
    }

    /**
     * Textes d'une slide, dans l'ordre de ses formes. Ceux de la liste du
     * document qu'aucune forme n'affiche viennent en premier.
     *
     * @param array{type: int, instance: int, start: int, end: int}|null $slide
     * @param list<string>                                               $placeholders
     *
     * @return string[]
     */
    private function slideTexts(string $stream, ?array $slide, array $placeholders): array
    {
        $texts = [];
        $shown = [];

        foreach ($slide === null ? [] : $this->childRecords($stream, $slide['start'], $slide['end']) as $drawing) {
            if ($drawing['type'] !== self::RECORD_DRAWING) {
                continue;
            }

            foreach ($this->atoms($stream, $drawing['start'], $drawing['end']) as $atom) {
                if ($atom['type'] === self::RECORD_OUTLINE_TEXT_REF) {
                    $rank = $this->readUint32($stream, $atom['start']);

                    if (isset($placeholders[$rank]) && ! isset($shown[$rank])) {
                        $texts[] = $placeholders[$rank];
                        $shown[$rank] = true;
                    }

                    continue;
                }

                $texts[] = $this->recordText($stream, $atom) ?? '';
            }
        }

        return [...array_values(array_diff_key($placeholders, $shown)), ...$texts];
    }

    /**
     * Tous les textes du flux, hors masques, notes et documents : dernier
     * recours quand il n'a ni slide ni liste de slides.
     *
     * @return list<string>
     */
    private function looseTexts(string $stream): array
    {
        $texts = [];

        foreach ($this->atoms($stream, 0, strlen($stream)) as $atom) {
            $texts[] = $this->recordText($stream, $atom) ?? '';
        }

        return $texts;
    }

    /**
     * Texte d'un TextCharsAtom ou d'un TextBytesAtom, null pour un autre
     * enregistrement.
     *
     * @param array{type: int, instance: int, start: int, end: int} $record
     */
    private function recordText(string $stream, array $record): ?string
    {
        $encoding = match ($record['type']) {
            self::RECORD_TEXT_CHARS_ATOM => 'UTF-16LE',
            self::RECORD_TEXT_BYTES_ATOM => 'Windows-1252',
            default                      => null,
        };

        if ($encoding === null) {
            return null;
        }

        return $this->cleanText(mb_convert_encoding(
            substr($stream, $record['start'], $record['end'] - $record['start']),
            'UTF-8',
            $encoding,
        ));
    }

    /* =============================================================
     | Records ([MS-PPT] 2.3.1)
     |============================================================= */

    /**
     * Enregistrement à une position donnée, s'il est du type attendu. Un
     * contenu plus long que le flux est coupé à la fin de celui-ci.
     *
     * @return array{type: int, instance: int, start: int, end: int}|null
     */
    private function recordAt(string $stream, int $offset, int $type): ?array
    {
        if ($offset < 0 || $offset + 8 > strlen($stream) || $this->readUint16($stream, $offset + 2) !== $type) {
            return null;
        }

        return [
            'type'     => $type,
            'instance' => $this->readUint16($stream, $offset) >> 4,
            'start'    => $offset + 8,
            'end'      => min(strlen($stream), $offset + 8 + $this->readUint32($stream, $offset + 4)),
        ];
    }

    /**
     * Enregistrements qui se suivent entre deux positions, sans descendre
     * dans leur contenu.
     *
     * @return iterable<array{type: int, instance: int, start: int, end: int}>
     */
    private function childRecords(string $stream, int $pos, int $end): iterable
    {
        while ($pos + 8 <= $end) {
            $record = $this->recordAt($stream, $pos, $this->readUint16($stream, $pos + 2));

            if ($record === null) {
                return;
            }

            $record['end'] = min($end, $record['end']);

            yield $record;

            $pos += 8 + $this->readUint32($stream, $pos + 4);
        }
    }

    /**
     * Atomes compris entre deux positions, à toutes les profondeurs, sans
     * entrer dans les masques, les notes ni les documents.
     *
     * Le contenu d'un conteneur suit son en-tête : passer celui-ci suffit
     * pour y descendre, sans pile et en une seule lecture du flux quelle
     * que soit la profondeur annoncée.
     *
     * @return iterable<array{type: int, instance: int, start: int, end: int}>
     */
    private function atoms(string $stream, int $pos, int $end): iterable
    {
        while ($pos + 8 <= $end) {
            $type = $this->readUint16($stream, $pos + 2);
            $length = $this->readUint32($stream, $pos + 4);

            if (($this->readUint16($stream, $pos) & 0x0F) === 0x0F) {
                $skipped = in_array($type, [self::RECORD_MAIN_MASTER, self::RECORD_NOTES, self::RECORD_HANDOUT], true);
                $pos += 8 + ($skipped ? $length : 0);

                continue;
            }

            if ($pos + 8 + $length > $end) {
                return;
            }

            yield ['type' => $type, 'instance' => 0, 'start' => $pos + 8, 'end' => $pos + 8 + $length];

            $pos += 8 + $length;
        }
    }

    /**
     * Group texts into slides heuristically.
     * Consecutive text blocks are grouped until a short title-like block
     * appears after longer content, indicating a new slide.
     * Only for streams that do not list their slides.
     *
     * @param string[] $texts
     * @return array<int, string[]>
     */
    private function groupTextsIntoSlides(array $texts): array
    {
        if (count($texts) <= 3) {
            return [0 => $texts];
        }

        $slides = [];
        $current = [];
        $prevLen = 0;

        foreach ($texts as $text) {
            $textLen = mb_strlen($text);

            if (! empty($current) && $textLen < 80 && $prevLen > 100) {
                $slides[] = $current;
                $current = [];
            }

            $current[] = $text;
            $prevLen = $textLen;
        }

        $slides[] = $current;

        return $slides;
    }

    private function cleanText(string $text): string
    {
        // 0x0B : saut de ligne à l'intérieur d'un paragraphe.
        $text = str_replace(["\r\n", "\r", "\x0B"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0C\x0E-\x1F]/', '', $text) ?? $text;

        return trim($text);
    }

    /* =============================================================
     | Metadata
     |============================================================= */

    private function extractSummaryInfo(Ole2Reader $ole, Document $document): void
    {
        if (! $ole->hasStream(SummaryInformation::STREAM, false)) {
            return;
        }

        try {
            $summary = SummaryInformation::fromStream($ole->getStream(SummaryInformation::STREAM));

            $title  = $summary->text(SummaryInformation::TITLE);
            $author = $summary->text(SummaryInformation::AUTHOR);
        } catch (\Throwable) {
            // Non-critical
            return;
        }

        if ($title !== null) {
            $document->setTitle($title);
        }

        if ($author !== null) {
            $document->setMetadata('author', $author);
        }
    }

    /* =============================================================
     | Helpers
     |============================================================= */

    private function readUint16(string $data, int $offset): int
    {
        if ($offset + 2 > strlen($data)) {
            return 0;
        }

        $parts = unpack('v', $data, $offset);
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

        $parts = unpack('V', $data, $offset);
        if ($parts === false || ! isset($parts[1]) || ! is_int($parts[1])) {
            return 0;
        }

        return $parts[1];
    }
}
