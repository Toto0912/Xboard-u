<?php

namespace App\Support;

final class SpreadsheetSafe
{
    public const PRE_EXPORT = "'";

    public static function cell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        // Excel/LibreOffice formulas can start with optional whitespace before a prefix.
        if (preg_match('/^[\s]*[=+\-@\t\r]/u', $value)) {
            return self::PRE_EXPORT . $value;
        }
        return $value;
    }

    /**
     * @param array<int, mixed> $row
     * @return array<int, mixed>
     */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}
