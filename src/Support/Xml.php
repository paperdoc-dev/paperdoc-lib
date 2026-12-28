<?php

declare(strict_types=1);

namespace Paperdoc\Support;

/**
 * Writing text into XML and reading XML that comes from a file.
 *
 * Shared by every OOXML reader and writer (DOCX, XLSX, PPTX) so that the
 * same text is safe in all of them and the same hostile part is refused by
 * all of them.
 */
final class Xml
{
    /** The richest tags of OOXML, those that declare its namespaces, have about 40. */
    private const MAX_ATTRIBUTES = 256;

    /**
     * Text ready to be written as element content or as an attribute
     * value (single- or double-quoted).
     *
     * Two things can make the result unreadable and are taken care of
     * before escaping: bytes that are not valid UTF-8 (replaced by U+FFFD
     * instead of emptying the whole string, which is what
     * htmlspecialchars() does) and characters XML 1.0 does not allow at
     * all, such as the control characters a PDF or an OCR pass leaves in
     * a text (removed: they cannot be written even as `&#x1;`).
     */
    public static function escape(string $text): string
    {
        return htmlspecialchars(self::clean($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * The same text restricted to what an XML 1.0 document may contain:
     * valid UTF-8, no control character other than tab, line feed and
     * carriage return, no U+FFFE / U+FFFF. Nothing is escaped.
     */
    public static function clean(string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = self::scrub($text);
        }

        // Fast path: nothing below U+0020 except TAB, LF, CR, and no
        // U+FFFE / U+FFFF (EF BF BE / EF BF BF in UTF-8).
        if (strpbrk($text, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0B\x0C\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F") === false
            && ! str_contains($text, "\xEF\xBF\xBE")
            && ! str_contains($text, "\xEF\xBF\xBF")) {
            return $text;
        }

        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
    }

    /**
     * Replaces every byte sequence that is not UTF-8 by U+FFFD.
     */
    private static function scrub(string $text): string
    {
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);

        try {
            return mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    /**
     * Parses an XML part taken from a file.
     *
     * Nothing is fetched from the network or the file system, and a part
     * that declares a document type is refused: OOXML forbids DTDs (Open
     * Packaging Conventions, §8.1.4), and an internal entity declaration
     * is all it takes to make a few hundred bytes expand into gigabytes
     * as soon as the text of the document is read.
     *
     * @return \DOMDocument|null null when the part is empty, not
     *                           well-formed, declares a document type or
     *                           has a tag with hundreds of attributes
     */
    public static function load(string $xml): ?\DOMDocument
    {
        if ($xml === '' || self::hasOverloadedTag($xml)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new \DOMDocument();
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // Checked on the parsed document rather than on the bytes: the
        // part may be UTF-16, and "<!DOCTYPE" may legitimately appear in
        // a comment or a CDATA section.
        if (! $loaded || $dom->doctype !== null) {
            return null;
        }

        return $dom;
    }

    /**
     * The elements of a name inside a node, in document order.
     *
     * To be used instead of a loop over getElementsByTagName(): before PHP
     * 8.3 each step of such a loop starts again from the first element, and
     * a part with 50,000 of them takes minutes.
     *
     * @param  string  $namespace  '*' for any
     * @return \Generator<int, \DOMElement>
     */
    public static function elements(\DOMNode $root, string $name, string $namespace = '*'): \Generator
    {
        $node = $root->firstChild;

        while ($node !== null) {
            if ($node instanceof \DOMElement
                && $node->localName === $name
                && ($namespace === '*' || $node->namespaceURI === $namespace)) {
                yield $node;
            }

            $next = $node->firstChild;

            while ($next === null && $node !== null && ! $node->isSameNode($root)) {
                $next = $node->nextSibling;
                $node = $node->parentNode;
            }

            $node = $next;
        }
    }

    /**
     * Whether a tag has more attributes than any real one: libxml compares
     * each of them with all the others, and a tag of one megabyte, which is
     * nothing in an archive, keeps it busy for half a minute.
     */
    private static function hasOverloadedTag(string $xml): bool
    {
        // The parts of a package are in UTF-8 or UTF-16 (Open Packaging
        // Conventions, §8.1.1); in UTF-16 every tag has null bytes.
        if (str_contains(substr($xml, 0, 4), "\0")) {
            $xml = mb_convert_encoding($xml, 'UTF-8', $xml[0] === "\0" || $xml[0] === "\xFE" ? 'UTF-16BE' : 'UTF-16LE');
        }

        $attribute = '\s++[^\s<>\/=]++\s*+=\s*+(?:"[^"<]*+"|\'[^\'<]*+\')';

        // An error of the expression counts as one: nothing was checked.
        return preg_match('/<[^\s<>\/=]++(?:' . $attribute . '){' . self::MAX_ATTRIBUTES . '}/', $xml) !== 0;
    }
}
