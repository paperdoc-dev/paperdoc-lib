<?php

declare(strict_types=1);

namespace Paperdoc\Ocr\PostProcessing;

use Paperdoc\Support\Cast;

/**
 * Layer 4 — Regex-based entity recognition, validation and normalisation.
 *
 * Detects structured patterns in OCR text (dates, phone numbers, emails,
 * amounts, document identifiers) and normalises them.
 *
 * Also exposes every found entity via $context['entities'].
 */
class PatternValidator implements PostProcessorInterface
{
    /**
     * Each rule: ['name' => string, 'pattern' => regex, 'normalizer' => ?callable, 'type' => string]
     *
     * 'extent' narrows a match down to its leading part that really is the entity ('' = none of
     * it), for what a pattern alone cannot tell. The rest of the match is left as it is.
     *
     * @var list<array{name: string, pattern: string, normalizer: (callable(array<int|string, string>): string)|null, type: string, extent: (callable(string): string)|null}>
     */
    private array $rules;

    /**
     * @param list<array{name: string, pattern: string, normalizer?: callable(array<int|string, string>): string, type: string}> $customRules
     *        Additional rules merged after the built-in set
     */
    public function __construct(array $customRules = [])
    {
        $merged = array_merge(self::builtInRules(), $customRules);
        $this->rules = [];
        foreach ($merged as $rule) {
            $this->rules[] = [
                'name'       => $rule['name'],
                'pattern'    => $rule['pattern'],
                'type'       => $rule['type'],
                'normalizer' => $rule['normalizer'] ?? null,
                'extent'     => $rule['extent'] ?? null,
            ];
        }
    }

    public function getName(): string
    {
        return 'pattern_validator';
    }

    /**
     * @param array<string, mixed> $context
     */
    public function process(string $text, array &$context): string
    {
        $context['entities'] ??= [];

        foreach ($this->rules as $rule) {
            $pattern = $rule['pattern'];
            $normalizer = $rule['normalizer'];
            $type = $rule['type'];
            $extent = $rule['extent'];

            $text = Cast::asString(
                preg_replace_callback(
                    $pattern,
                    function (array $m) use (&$context, $type, $normalizer, $extent): string {
                        $raw = Cast::asString($m[0] ?? null);
                        $matches = [];
                        foreach ($m as $key => $value) {
                            $matches[$key] = Cast::asString($value);
                        }

                        $rest = '';
                        if ($extent !== null) {
                            $entity = $extent($raw);
                            if ($entity === '') {
                                return $raw;
                            }
                            $rest = substr($raw, strlen($entity));
                            $raw = $entity;
                            $matches = [$raw];
                        }

                        $normalized = $normalizer !== null ? $normalizer($matches) : $raw;

                        $entities = Cast::asList($context['entities']);
                        $entities[] = [
                            'type'  => $type,
                            'raw'   => $raw,
                            'value' => $normalized,
                        ];
                        $context['entities'] = $entities;

                        return $normalized . $rest;
                    },
                    $text,
                ),
                $text,
            );
        }

        return $text;
    }

    // ──────────────────────────────────────────────────────────────
    //  Built-in rules
    // ──────────────────────────────────────────────────────────────

    /**
     * Entities are written on one line: the patterns use \h, never \s, so that no rule can
     * join two lines. Normalisers must not guess — a match is often something else.
     *
     * @return list<array{name: string, pattern: string, normalizer: (callable(array<int|string, string>): string)|null, type: string, extent?: callable(string): string}>
     */
    public static function builtInRules(): array
    {
        return [
            // ── IBAN ─────────────────────────────────────────────
            // First: its groups of digits also look like phone numbers.
            [
                'name'    => 'iban',
                'pattern' => '/\b[A-Z]{2}\d{2}[\h\-]?[\dA-Z]{4}[\h\-]?[\dA-Z]{4}[\h\-]?[\dA-Z]{4}(?:[\h\-]?[\dA-Z]{1,4}){0,5}\b/u',
                'type'    => 'iban',
                'extent'  => self::ibanExtent(...),
                'normalizer' => fn (array $m): string => Cast::asString(
                    preg_replace('/[\h\-]/u', '', Cast::asString($m[0] ?? null)),
                ),
            ],

            // ── Dates ────────────────────────────────────────────
            // One separator, used twice, and nothing numeric around: versions, section numbers,
            // IP addresses and dotted phone numbers have the same shape. For the same reason
            // dots need a four-digit year. The other date of a range may stand behind a hyphen.
            [
                'name'    => 'date_dmy_slash',
                'pattern' => '/(?:(?<![\d.\/\-])|(?<=[.\/]\d{4}-)|(?<=[.\/]\d{2}-))'
                    . '(?=(?:0?[1-9]|[12]\d|3[01])\h*[.\/\-]\h*(?:0?[1-9]|1[0-2])\h*[.\/\-]|(?:0?[1-9]|1[0-2])\h*[.\/\-]\h*(?:0?[1-9]|[12]\d|3[01])\h*[.\/\-])'
                    . '(\d{1,2})\h*(?:([\/\-])\h*(\d{1,2})\h*\2\h*(\d{4}|\d{2})|\.\h*(\d{1,2})\h*\.\h*(\d{4}))'
                    . '(?:(?![.\/\-]?\d)|(?=-\d{1,2}([.\/])\d{1,2}\7(?:\d{4}|\d{2})(?![.\/\-]?\d)))/u',
                'type'    => 'date',
                'normalizer' => function (array $m): string {
                    $isDotted = ($m[2] ?? '') === '';
                    $day = Cast::asInt($m[1] ?? null);
                    $month = Cast::asInt($m[$isDotted ? 5 : 3] ?? null);
                    $year = Cast::asString($m[$isDotted ? 6 : 4] ?? null);

                    // Neither the century nor the date itself is certain: fertilisers ("10-10-20"),
                    // sizes and scores are written the same way.
                    if (strlen($year) === 2) {
                        return Cast::asString($m[0] ?? null);
                    }

                    return sprintf('%02d/%02d/%s', $day, $month, $year);
                },
            ],

            // ── Phone numbers ────────────────────────────────────
            // 8 to 15 digits introduced by +, 0 or a bracketed area code: bare groups of digits
            // are years, amounts or references. Two spaces separate columns, not groups.
            [
                'name'    => 'phone_international',
                'pattern' => '/(?<![\w.\/+\-])(?:\+\d{1,3}|\(\d{1,4}\)|0\d{0,3})(?:[\h.\-]?\(?\d{1,4}\)?){1,6}(?![\h.\-]?\d)/u',
                'type'    => 'phone',
                'extent'  => fn (string $match): string => in_array(preg_match_all('/\d/', $match), range(8, 15), true) ? $match : '',
                'normalizer' => fn (array $m): string => Cast::asString(
                    preg_replace('/\h+/u', ' ', Cast::asString($m[0] ?? null)),
                ),
            ],

            // ── Email addresses ──────────────────────────────────
            [
                'name'    => 'email',
                'pattern' => '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/',
                'type'    => 'email',
                'normalizer' => null,
            ],

            // ── URLs ─────────────────────────────────────────────
            [
                'name'    => 'url',
                'pattern' => '#(?:https?://|www\.)[^\s<>\]]+#i',
                'type'    => 'url',
                'normalizer' => null,
            ],

            // ── Monetary amounts ─────────────────────────────────
            [
                'name'    => 'amount',
                'pattern' => '/\b(?:\d{1,3}(?:[\h.,]\d{3})+|\d+)(?:[,.]\d{1,2})?\h*(?:[€$£]|(?:EUR|DA|USD|MAD|DZD|TND)\b)/iu',
                'type'    => 'amount',
                'normalizer' => null,
            ],

            // ── SIRET / SIREN ────────────────────────────────────
            [
                'name'    => 'siret',
                'pattern' => '/\b\d{3}[\h\-]?\d{3}[\h\-]?\d{3}[\h\-]?\d{3}[\h\-]?\d{2}\b/u',
                'type'    => 'siret',
                'normalizer' => fn (array $m): string => Cast::asString(
                    preg_replace('/[\h\-]/u', ' ', Cast::asString($m[0] ?? null)),
                ),
            ],

            // ── Reference / document numbers ─────────────────────
            [
                'name'    => 'reference',
                'pattern' => '/\b(?:R[ée]f|N°|Ref|Dossier)[\s.:]*[\w\-\/]+/iu',
                'type'    => 'reference',
                'normalizer' => null,
            ],

            // ── OCR-broken spaces in long digit sequences (e.g. "691 000 000 DA") ─
            [
                'name'    => 'spaced_number',
                'pattern' => '/\b(\d{1,3}(?:\h\d{3}){1,4})\b/u',
                'type'    => 'number',
                'normalizer' => fn (array $m): string => str_replace(' ', ' ', Cast::asString($m[0] ?? null)),
            ],
        ];
    }

    /**
     * The leading groups that make up a valid IBAN (ISO 13616 check digits), '' if none do.
     *
     * The length depends on the country, so the pattern may run into the next word
     * ("… 7890 189 BIC SOGEFRPP"); a number that fails the check was misread.
     */
    private static function ibanExtent(string $match): string
    {
        while (true) {
            $iban = Cast::asString(preg_replace('/[\h\-]/u', '', $match));
            if (strlen($iban) < 15) {
                return '';
            }

            if (strlen($iban) <= 34 && self::isValidIban($iban)) {
                return $match;
            }

            $shorter = Cast::asString(preg_replace('/[\h\-][\dA-Z]+$/uD', '', $match));
            if ($shorter === $match) {
                return '';
            }
            $match = $shorter;
        }
    }

    private static function isValidIban(string $iban): bool
    {
        $remainder = 0;
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $char) {
            $value = is_numeric($char) ? (int) $char : ord($char) - 55; // A = 10 … Z = 35
            $remainder = ($remainder * ($value > 9 ? 100 : 10) + $value) % 97;
        }

        return $remainder === 1;
    }
}
