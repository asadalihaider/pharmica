<?php

namespace App\Modules\Stock;

/**
 * Splits CSV text into its lines, numbered from 1 (the header), for the catalog import and the
 * store activation CSV (Q-113, Q-114). Line endings may be LF, CRLF or CR; a UTF-8 byte order
 * mark before the header is dropped. A field cannot span lines.
 */
final class CsvLines
{
    /** @return array<int, string> line number => line */
    public static function split(string $csv): array
    {
        if (str_starts_with($csv, "\u{FEFF}")) {
            $csv = substr($csv, 3);
        }

        $lines = preg_split('/\r\n|\n|\r/', $csv);

        if ($lines === false || $lines === ['']) {
            return [];
        }

        return array_combine(range(1, count($lines)), $lines);
    }
}
