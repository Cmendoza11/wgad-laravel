<?php

namespace App\Support;

class Csv
{
    /**
     * Spreadsheet apps run cells that start with =, +, - or @ as formulas; prefix them so they stay text.
     */
    public static function cell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }
}
