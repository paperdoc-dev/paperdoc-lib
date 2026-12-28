<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Support;

/**
 * Builds a \005SummaryInformation stream as [MS-OLEPS] specifies.
 */
trait BuildsSummaryInformation
{
    /**
     * @param array<int, array{0: int, 1: string}> $properties property id => [VT_* type, raw value with its final zero]
     * @param int|null                             $codePage   value of property 1, not written when null
     */
    private function buildSummaryInformation(array $properties, ?int $codePage): string
    {
        // Values are packed after the table of (id, offset) pairs.
        $values = [];

        if ($codePage !== null) {
            $values[1] = pack('V', 2) . pack('v', $codePage) . "\x00\x00";   // VT_I2, padded to 4 bytes
        }

        foreach ($properties as $id => [$type, $raw]) {
            $values[$id] = pack('V', $type);

            if ($type === 30 || $type === 31) {                              // VT_LPSTR: bytes, VT_LPWSTR: characters
                $values[$id] .= pack('V', $type === 31 ? intdiv(strlen($raw), 2) : strlen($raw));
            }

            $values[$id] .= str_pad($raw, (int) ceil(strlen($raw) / 4) * 4, "\x00");
        }

        $table = '';
        $data = '';

        foreach ($values as $id => $value) {
            $table .= pack('V', $id) . pack('V', 8 + count($values) * 8 + strlen($data));
            $data .= $value;
        }

        return pack('v', 0xFFFE) . pack('v', 0) . pack('V', 0x00020006) . str_repeat("\x00", 16)
            . pack('V', 1) . "\xE0\x85\x9F\xF2\xF9\x4F\x68\x10\xAB\x91\x08\x00\x2B\x27\xB3\xD9" . pack('V', 48)
            . pack('V', 8 + strlen($table . $data)) . pack('V', count($values)) . $table . $data;
    }
}
