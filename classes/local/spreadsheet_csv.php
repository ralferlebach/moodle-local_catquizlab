<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_catquizlab\local;

/**
 * CSV that a person opens: rows as RFC 4180 writes them, and text that stays text in a spreadsheet.
 *
 * A spreadsheet reads a cell that begins like a formula as one, quoted or not. A name of that kind — "-2 logits, adaptive",
 * "=B" — is written with an apostrophe in front, which spreadsheets take for "this is text". Numbers are never touched,
 * whatever their sign, and neither is any other text. Without the apostrophe the original is there again; the JSON export
 * and the research package hold every value as it is stored. docs/dev/r-reanalyse.md
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class spreadsheet_csv {
    /** @var string What makes a spreadsheet look twice, at the start or behind blanks: also in the wide forms. */
    protected const START = '/^[\s\x00-\x1f\x{a0}\x{feff}]*[=+\-@\x{ff1d}\x{ff0b}\x{ff0d}\x{ff20}]|^[\t\r\n]/u';

    /**
     * A cell as it is written.
     *
     * @param mixed $value The value.
     * @return mixed The same, or the text with an apostrophe in front.
     */
    public static function cell(mixed $value): mixed {
        if (!is_string($value) || $value === '' || $value === '-' || is_numeric($value)) {
            return $value;
        }
        // A text that begins with an apostrophe before such a start gets another one: taking one away is always right.

        return preg_match(self::START, ltrim(fix_utf8($value), "'")) === 1 ? "'" . $value : $value;
    }

    /**
     * Write a row.
     *
     * @param resource $handle Where to.
     * @param mixed[] $cells The cells.
     * @return void
     */
    public static function row($handle, array $cells): void {
        // The escape given as an empty string: quotes doubled, nothing else (PHP 8.4 deprecates relying on its default).
        fputcsv($handle, array_map([self::class, 'cell'], array_values($cells)), ',', '"', '');
    }
}
