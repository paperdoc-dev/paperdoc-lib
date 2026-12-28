<?php

declare(strict_types=1);

namespace Paperdoc\Support\Spreadsheet;

use Paperdoc\Support\{Cast, Xml};

/**
 * Names for the sheets of one workbook, taken from those of the sections.
 *
 * Excel opens a workbook only when each name has 1 to 31 characters, none
 * of \ / ? * [ ] :, no apostrophe at either end, and differs from the name
 * of every other sheet whatever the case (ECMA-376 §18.2.19 and the naming
 * rules of Excel, the same for .xls and .xlsx).
 *
 * @internal
 */
final class SheetNames
{
    private const MAX_LENGTH = 31;

    /**
     * Names already given, in lower case (PHP turns "2026" into an integer).
     *
     * @var array<int|string, true>
     */
    private array $used = [];

    /** @var array<string, int> where the search for a free "name (2)" resumes */
    private array $nextNumbers = [];

    /**
     * @param int $position of the sheet, from 1, for a name nothing is left of
     */
    public function add(string $name, int $position): string
    {
        // A line break or a tab in an XML attribute is read back as a space:
        // replaced first, so that two names cannot become the same one.
        $name = strtr(Xml::clean($name), "\t\n\r", '   ');
        $name = Cast::asString(preg_replace('/[\\\\\/\?\*\[\]:]+/', '_', $name), $name);
        $name = trim(self::start($name, self::MAX_LENGTH), "'");

        if ($name === '') {
            $name = 'Sheet' . $position;
        }

        $unique = $name;

        // "name (2)" to "name (9)", then the numbers of two digits, whose
        // suffix leaves one character less to the name, and so on. A
        // number that was taken stays so: starting from 2 again for each
        // of the thousands of sections a page may give the same name
        // would take the square of their count.
        for ($first = 2, $end = 10; $this->isUsed($unique); $first = $end, $end *= 10) {
            $start = self::start($name, self::MAX_LENGTH - strlen(" ({$first})"));
            $key = $end . ' ' . mb_strtolower($start, 'UTF-8');
            $n = $this->nextNumbers[$key] ?? $first;

            while ($n < $end && $this->isUsed($unique = "{$start} ({$n})")) {
                $n++;
            }

            $this->nextNumbers[$key] = $n;
        }

        $this->used[mb_strtolower($unique, 'UTF-8')] = true;

        return $unique;
    }

    private function isUsed(string $name): bool
    {
        return isset($this->used[mb_strtolower($name, 'UTF-8')]);
    }

    /**
     * The start of a name that fits in a number of characters, counted
     * the way a workbook counts them: in UTF-16 code units, so that a
     * character outside the Basic Multilingual Plane (an emoji) takes
     * two. Cutting bytes instead would split a character in the middle.
     */
    private static function start(string $name, int $length): string
    {
        $start = '';

        // Cut a first time in characters: a section name can be megabytes.
        foreach (mb_str_split(mb_substr($name, 0, $length, 'UTF-8'), 1, 'UTF-8') as $character) {
            $length -= strlen($character) === 4 ? 2 : 1;

            if ($length < 0) {
                break;
            }

            $start .= $character;
        }

        return $start;
    }
}
