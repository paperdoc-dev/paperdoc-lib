<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

use Paperdoc\Exceptions\ParserException;

/**
 * The indirect objects of a PDF file (ISO 32000-1 §7.3.10, §7.5.7) and what
 * its trailers say.
 *
 * The file is read from one end to the other rather than through its cross
 * reference table, which is the first thing a damaged file loses. What lies
 * inside a stream is never taken for the structure of the file: an object
 * ends where its /Length says, as long as an `endstream` stands there. When
 * an object is defined several times — the file was saved incrementally —
 * the definition written last counts.
 *
 * Objects are kept as offsets and copied when they are asked for.
 *
 * @internal
 *
 * @phpstan-import-type Filter from StreamFilters
 */
final class PdfObjects
{
    /**
     * A PDF value. Strings are read as a whole: they may hold any delimiter.
     */
    private const VALUE = '(?:(?&dict)|(?&array)|(?&string)|(?&hex)|\d++\s++\d++\s++R\b|\/[^\s\/<>\[\]()%{}]*+|[^\s\/<>\[\]()%{}]++)';

    private const GRAMMAR = '(?(DEFINE)'
        . '(?<string>\((?:[^()\\\\]++|\\\\.|(?&string))*+\))'
        . '(?<hex><[0-9A-Fa-f\s]*+>)'
        . '(?<array>\[(?:[^\[\]()<>%]++|(?&string)|(?&dict)|(?&hex)|(?&array)|%[^\r\n]*+)*+\])'
        . '(?<dict><<(?:[^<>()%]++|(?&string)|(?&hex)|(?&dict)|%[^\r\n]*+)*+>>)'
        . ')';

    /** Start of an object, or of a trailer. */
    private const HEADER = '/(?<![\d.])(\d{1,10})\s{1,99}+\d{1,5}\s{1,99}+obj(?![a-z])|\btrailer\b/';

    /** What ends an object, whichever comes first; without `endobj`, the next header does. */
    private const FOOTER = '/>>\s*+stream(?:\r\n|\r|\n)?|endobj|[\r\n]\s{0,99}+(?:\d{1,10}\s{1,99}+\d{1,5}\s{1,99}+obj(?![a-z])|xref\b|trailer\b|startxref\b)/';

    /** Objects looked up one inside the other to find a value. */
    private const MAX_REFERENCES = 16;

    /**
     * Where each object is written: offset and end of its value (the
     * dictionary, for a stream), offset and end of its stream data.
     *
     * @var array<int, int>
     */
    private array $starts = [];

    /** @var array<int, int> */
    private array $ends = [];

    /** @var array<int, int> */
    private array $streamStarts = [];

    /** @var array<int, int> */
    private array $streamEnds = [];

    /** @var array<int, int> object → index in $containers, for the objects that are not in the file itself */
    private array $containerOf = [];

    /** @var list<string> decoded object streams, and objects added since */
    private array $containers = [];

    /** @var array<string, array<int, int>> /Type → objects that mention it */
    private array $types = [];

    /** @var array<string, string> /Root, /Info and /Encrypt, from the trailer written last */
    private array $trailer = [];

    /** @var array<int, int>|null objects that are just a number, for indirect /Length entries */
    private ?array $integers = null;

    /** No `endstream` is left past this offset. */
    private int $lastEndStream = PHP_INT_MAX;

    public function __construct(private readonly string $raw)
    {
        $this->scan();
        $this->unpackObjectStreams();
    }

    /* =============================================================
     | Objects
     |============================================================= */

    public function has(int $number): bool
    {
        return isset($this->starts[$number]);
    }

    /**
     * Value of an object — the dictionary only when it is a stream — or an
     * empty string when there is no such object.
     */
    public function text(int $number): string
    {
        if (! isset($this->starts[$number])) {
            return '';
        }

        $container = $this->containerOf[$number] ?? null;
        $start = $this->starts[$number];

        return trim(substr($container === null ? $this->raw : $this->containers[$container], $start, $this->ends[$number] - $start));
    }

    public function add(int $number, string $value): void
    {
        $this->containers[] = $value;
        $this->starts[$number] = 0;
        $this->ends[$number] = strlen($value);
        $this->containerOf[$number] = array_key_last($this->containers);
    }

    /**
     * @param  'Catalog'|'ObjStm'|'Page'|'XRef' $type
     * @return list<int> objects whose dictionary, or one inside it, is of this /Type
     */
    public function ofType(string $type): array
    {
        return array_values($this->types[$type] ?? []);
    }

    /* =============================================================
     | Streams
     |============================================================= */

    public function isStream(int $number): bool
    {
        return isset($this->streamStarts[$number]);
    }

    /**
     * Data of a stream as stored in the file, '' when the object is none.
     */
    public function rawStream(int $number): string
    {
        return isset($this->streamStarts[$number])
            ? substr($this->raw, $this->streamStarts[$number], $this->streamEnds[$number] - $this->streamStarts[$number])
            : '';
    }

    /**
     * Decoded data of a stream; '' when the object is no stream or uses a
     * filter that does not lead to text or numbers.
     *
     * @param int|null $prefix only this many bytes are needed
     *
     * @throws ParserException when the decoded data would not fit in memory
     */
    public function stream(int $number, ?int $prefix = null): string
    {
        [$data, $left] = StreamFilters::decode($this->rawStream($number), $this->filters($number), $prefix);

        return $left === [] ? $data : '';
    }

    /**
     * @return list<Filter>
     */
    public function filters(int $number): array
    {
        $entries = $this->entries($this->text($number));

        if (! isset($entries['Filter'])) {
            return [];
        }

        return StreamFilters::chain(
            array_map(static fn (string $name): string => ltrim($name, '/'), $this->items($entries['Filter'])),
            array_map(
                fn (string $params): array => array_map($this->resolve(...), $this->entries($params)),
                $this->items($entries['DecodeParms'] ?? ''),
            ),
        );
    }

    /* =============================================================
     | Values
     |============================================================= */

    /**
     * Entries of a dictionary, as written; those of the dictionaries it
     * contains are not among them.
     *
     * @return array<string, string> key → value
     */
    public function entries(string $dictionary): array
    {
        $dictionary = $this->resolve($dictionary);
        $entries = [];
        $start = strpos($dictionary, '<<');

        if ($start === false || preg_match_all(
            '/' . self::GRAMMAR . '\G\s*+(?:%[^\r\n]*+\s*+)*+\/(?<key>[^\s\/<>\[\]()%{}]*+)\s*+(?<value>' . self::VALUE . ')/s',
            $dictionary,
            $matches,
            PREG_SET_ORDER,
            $start + 2,
        ) === false) {
            return [];
        }

        foreach ($matches as $match) {
            $entries[$match['key']] = $match['value'];
        }

        return $entries;
    }

    /**
     * Items of an array, themselves resolved; a single value is an array of
     * one item.
     *
     * @return list<string>
     */
    public function items(string $value): array
    {
        return array_map($this->resolve(...), $this->rawItems($value));
    }

    /**
     * @return list<string>
     */
    private function rawItems(string $value): array
    {
        $array = $this->resolve($value);

        if (! str_starts_with($array, '[')) {
            return $value === '' ? [] : [$value];
        }

        $found = preg_match_all(
            '/' . self::GRAMMAR . '\G\s*+(?:%[^\r\n]*+\s*+)*+(?<value>' . self::VALUE . ')/s',
            $array,
            $matches,
            PREG_PATTERN_ORDER,
            1,
        );

        return $found === false ? [] : $matches['value'];
    }

    /**
     * Numbers of the objects an array refers to.
     *
     * @return list<int>
     */
    public function references(string $value): array
    {
        $numbers = [];

        foreach ($this->rawItems($value) as $item) {
            $number = $this->reference($item);

            if ($number !== null) {
                $numbers[] = $number;
            }
        }

        return $numbers;
    }

    /**
     * Number of the object a value refers to.
     */
    public function reference(string $value): ?int
    {
        return preg_match('/^\s*+(\d{1,10})\s++\d++\s++R\b/', $value, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * The value itself when it is written as a reference to an object.
     */
    public function resolve(string $value): string
    {
        for ($i = 0; $i < self::MAX_REFERENCES; $i++) {
            $number = $this->reference($value);

            if ($number === null) {
                return $value;
            }

            $value = $this->text($number);
        }

        return '';
    }

    /**
     * Bytes of a string value, literal or hexadecimal; null when the value
     * is something else.
     */
    public function string(string $value): ?string
    {
        $value = $this->resolve($value);

        return match (true) {
            str_starts_with($value, '(') => self::unescape(substr($value, 1, -1)),
            str_starts_with($value, '<') && ! str_starts_with($value, '<<') => self::hexBytes($value),
            default => null,
        };
    }

    /**
     * Resolves the escape sequences of a literal string (§7.3.4.2) in one
     * pass: \n \r \t \b \f \( \) \\, octal codes of one to three digits,
     * and a backslash at the end of a line, which continues the string.
     * A backslash before any other character is dropped.
     */
    public static function unescape(string $raw): string
    {
        if (! str_contains($raw, '\\')) {
            return $raw;
        }

        return preg_replace_callback(
            '/\\\\(?:([0-7]{1,3})|(\r\n|\r|\n)|(.))/s',
            static function (array $m): string {
                if ($m[1] !== '') {
                    return chr(((int) octdec($m[1])) & 0xFF);
                }

                if ($m[2] !== '') {
                    return '';
                }

                return match ($m[3]) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'b' => "\x08",
                    'f' => "\x0C",
                    default => $m[3],
                };
            },
            $raw,
        ) ?? $raw;
    }

    public static function hexBytes(string $hex): string
    {
        $digits = preg_replace('/[^0-9A-Fa-f]+/', '', $hex) ?? '';

        // A missing last digit is a zero (§7.3.4.3).
        return (string) hex2bin(strlen($digits) % 2 === 0 ? $digits : $digits . '0');
    }

    /* =============================================================
     | Trailer and pages
     |============================================================= */

    /**
     * Entries of the document information dictionary.
     *
     * @return array<string, string>
     */
    public function information(): array
    {
        return $this->entries($this->trailer['Info'] ?? '');
    }

    /**
     * Whether a trailer names an encryption dictionary. Without any trailer
     * left, the dictionary itself gives the file away.
     */
    public function isEncrypted(): bool
    {
        if ($this->trailer !== []) {
            return ($this->trailer['Encrypt'] ?? 'null') !== 'null';
        }

        return preg_match('/\/Filter\s*\/Standard\b[^>]{0,2000}\/[OU]\s*[(<]/s', $this->raw) === 1;
    }

    /**
     * Page objects in reading order: that of the page tree. Pages it does
     * not mention have been removed from the document; they only count when
     * the tree is broken.
     *
     * @return list<int>
     */
    public function pages(): array
    {
        $pages = [];
        $isBroken = false;

        foreach ([$this->reference($this->trailer['Root'] ?? ''), ...array_reverse($this->ofType('Catalog'))] as $catalog) {
            $root = $catalog === null ? null : $this->reference($this->entries($this->text($catalog))['Pages'] ?? '');

            if ($root !== null) {
                [$pages, $isBroken] = $this->pagesBelow($root);

                if ($pages !== []) {
                    break;
                }
            }
        }

        return $pages === [] || $isBroken
            ? array_values(array_unique([...$pages, ...$this->ofType('Page')]))
            : $pages;
    }

    /**
     * Walks down the page tree, without recursion: its depth is up to the
     * file.
     *
     * @return array{0: list<int>, 1: bool} [pages, whether some of the tree is missing]
     */
    private function pagesBelow(int $root): array
    {
        $pages = [];
        $isBroken = false;
        $visited = [];
        $stack = [$root];

        while ($stack !== []) {
            $number = array_pop($stack);

            if (isset($visited[$number])) {
                continue;
            }

            $visited[$number] = true;
            $entries = $this->entries($this->text($number));

            if (isset($entries['Kids'])) {
                foreach (array_reverse($this->references($entries['Kids'])) as $kid) {
                    $stack[] = $kid;
                }
            } elseif ($entries === [] && ! isset($this->types['Page'][$number])) {
                $isBroken = true;
            } elseif (($entries['Type'] ?? '') !== '/Pages') {
                $pages[] = $number;
            }
        }

        return [$pages, $isBroken];
    }

    /* =============================================================
     | Reading the file
     |============================================================= */

    private function scan(): void
    {
        $position = 0;
        $trailers = [];

        while (preg_match(self::HEADER, $this->raw, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
            $position = $m[0][1] + strlen($m[0][0]);

            if (isset($m[1])) {
                $position = $this->readObject((int) $m[1][0], $position);
            } else {
                $trailers[$position] = substr($this->raw, $position, self::MAX_TRAILER_BYTES);
            }
        }

        foreach (array_keys($this->starts) as $number) {
            $this->classify($number);
        }

        // A cross reference stream is a trailer too.
        foreach ($this->ofType('XRef') as $number) {
            $trailers[$this->starts[$number]] = $this->text($number);
        }

        ksort($trailers);

        foreach ($trailers as $trailer) {
            $trailer = explode('startxref', $trailer, 2)[0];
            preg_match_all('/\/(Root|Info|Encrypt)\s*+(\d++\s++\d++\s++R\b|<<)/', $trailer, $m, PREG_SET_ORDER);

            foreach ($m as [, $key, $value]) {
                $this->trailer[$key] = $value;
            }
        }
    }

    /** What is read of a trailer: far more than its handful of entries take. */
    private const MAX_TRAILER_BYTES = 4096;

    /**
     * @param  int $start just after `obj`
     * @return int offset just past the object
     */
    private function readObject(int $number, int $start): int
    {
        unset($this->streamStarts[$number], $this->streamEnds[$number]);
        $this->starts[$number] = $start;

        if (preg_match(self::FOOTER, $this->raw, $m, PREG_OFFSET_CAPTURE, $start) !== 1) {
            return $this->ends[$number] = strlen($this->raw);
        }

        [$footer, $end] = $m[0];

        if (! str_starts_with($footer, '>>')) {
            $this->ends[$number] = $end;

            return $footer === 'endobj' ? $end + strlen($footer) : $end;
        }

        $this->ends[$number] = $end + 2;
        $this->streamStarts[$number] = $end + strlen($footer);

        return $this->streamEnds[$number] = $this->streamEnd(
            $this->streamStarts[$number],
            substr($this->raw, $start, $end - $start),
        );
    }

    /**
     * Offset just past the data of the stream that starts at $start.
     */
    private function streamEnd(int $start, string $dictionary): int
    {
        if (preg_match('/\/Length\s++(\d{1,12})(\s++\d++\s++R\b)?/', $dictionary, $m) === 1) {
            $length = isset($m[2]) ? ($this->integer((int) $m[1]) ?? -1) : (int) $m[1];
            $end = $start + $length;

            if ($length >= 0 && $end <= strlen($this->raw)
                && preg_match('/\G\s{0,4}(?:endstream|\S{0,12}\s{0,4}endobj)/', $this->raw, $m, 0, $end) === 1) {
                return $end;
            }
        }

        $end = $start < $this->lastEndStream ? strpos($this->raw, 'endstream', $start) : false;

        if ($end === false) {
            // Cut short: what follows belongs to it up to the next object.
            $this->lastEndStream = min($this->lastEndStream, $start);

            return preg_match(self::FOOTER, $this->raw, $m, PREG_OFFSET_CAPTURE, $start) === 1
                ? $m[0][1]
                : strlen($this->raw);
        }

        // It may be that of a stream further on, when this one lost its own.
        if (preg_match(
            '/endobj\s{1,99}+\d{1,10}\s{1,99}+\d{1,5}\s{1,99}+obj(?![a-z])/',
            substr($this->raw, $start, $end - $start),
            $m,
            PREG_OFFSET_CAPTURE,
        ) === 1) {
            $end = $start + $m[0][1];
        }

        // The line end before the keyword is not data.
        foreach (["\r\n", "\n", "\r"] as $eol) {
            if ($end - strlen($eol) >= $start && substr($this->raw, $end - strlen($eol), strlen($eol)) === $eol) {
                return $end - strlen($eol);
            }
        }

        return $end;
    }

    /**
     * Value of an object that is a number and nothing else.
     */
    private function integer(int $number): ?int
    {
        if ($this->integers === null) {
            preg_match_all(
                '/(?<!\d)(\d{1,10})\s{1,99}+\d{1,5}\s{1,99}+obj\s{0,99}+(\d{1,12})\s{0,99}+endobj/',
                $this->raw,
                $m,
            );
            $this->integers = array_combine(array_map('intval', $m[1]), array_map('intval', $m[2]));
        }

        return $this->integers[$number] ?? null;
    }

    private function classify(int $number): void
    {
        foreach (array_keys($this->types) as $type) {
            unset($this->types[$type][$number]);
        }

        if (preg_match_all('/\/Type\s*+\/(Catalog|ObjStm|Page|XRef)\b/', $this->text($number), $m) > 0) {
            foreach ($m[1] as $type) {
                $this->types[$type][$number] = $number;
            }
        }
    }

    /**
     * Unpacks the objects stored inside object streams (PDF 1.5+): /N pairs
     * "number offset", then, from /First on, the objects themselves.
     */
    private function unpackObjectStreams(): void
    {
        $streams = [];

        foreach ($this->ofType('ObjStm') as $number) {
            $streams[$this->starts[$number]] = $number;
        }

        ksort($streams);
        /** @var array<int, int> $origins object → offset of the object stream it comes from */
        $origins = [];

        foreach ($streams as $origin => $stream) {
            $entries = $this->entries($this->text($stream));
            $first = (int) $this->resolve($entries['First'] ?? '');
            $data = $this->stream($stream);

            if ($data === '' || $first < 1 || $first > strlen($data)) {
                continue;
            }

            $count = preg_match_all(
                '/(\d{1,10})\s++(\d{1,10})/',
                substr($data, 0, $first),
                $pairs,
                PREG_SET_ORDER,
            );
            $pairs = array_slice($pairs, 0, min((int) $count, (int) $this->resolve($entries['N'] ?? '')));

            // An object ends where the next one starts, whatever the order
            // they are listed in.
            $offsets = array_unique(array_map(static fn (array $pair): int => (int) $pair[2], $pairs));
            $offsets[] = strlen($data) - $first;
            sort($offsets);
            $ends = array_combine(array_slice($offsets, 0, -1), array_slice($offsets, 1));
            // Objects do not overlap: no more can come out than went in.
            $left = strlen($data);
            $this->containers[] = $data;
            $container = array_key_last($this->containers);

            foreach ($pairs as [, $number, $offset]) {
                $number = (int) $number;
                $length = ($ends[(int) $offset] ?? 0) - (int) $offset;
                $left -= max(0, $length);

                if ($length <= 0 || $left < 0
                    // The definition written last counts.
                    || (isset($this->starts[$number]) && ($origins[$number] ?? $this->starts[$number]) > $origin)) {
                    continue;
                }

                $this->starts[$number] = $first + (int) $offset;
                $this->ends[$number] = $first + (int) $offset + $length;
                $this->containerOf[$number] = $container;
                $origins[$number] = $origin;
                unset($this->streamStarts[$number], $this->streamEnds[$number]);
                $this->classify($number);
            }
        }
    }
}
