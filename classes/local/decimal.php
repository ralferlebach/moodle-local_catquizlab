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
 * Decimal numbers as people write them in the editor, and back (#192).
 *
 * Read: a point or a comma as the decimal mark, whichever language is set — unambiguously, so one mark at most; "1.000,5",
 * "1,2,3" or "0,1.5" are not numbers (they would be guesses), and nothing that cannot be read becomes 0. Written: in the
 * person's language (Moodle's decsep), without rounding. JSON, the database and every calculation stay locale neutral.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class decimal {
    /** @var string A number with at most one decimal mark already made a point. */
    protected const NUMBER = '/^[-+]?(\d+(\.\d*)?|\.\d+)([eE][-+]?\d+)?$/';

    /**
     * A decimal as written, or null when empty, false when it is not one.
     *
     * @param mixed $raw What was typed.
     * @return float|false|null
     */
    public static function parse($raw) {
        $text = str_replace(["\u{00A0}", ' '], '', trim((string) $raw));
        if ($text === '') {
            return null;
        }
        if (substr_count($text, '.') + substr_count($text, ',') > 1) {
            return false;
        }
        $text = str_replace(',', '.', $text);

        return preg_match(self::NUMBER, $text) ? (float) $text : false;
    }

    /**
     * A typed decimal with its mark made the person's language's, the digits as they are; anything else unchanged.
     *
     * @param string $raw What was typed.
     * @param string|null $decsep The language's decimal mark (the current one when null).
     * @return string
     */
    public static function to_locale(string $raw, ?string $decsep = null): string {
        $decsep = $decsep ?? get_string('decsep', 'langconfig');
        if (self::parse($raw) === false || self::parse($raw) === null) {
            return $raw;
        }

        return str_replace([',', '.'], $decsep, trim($raw));
    }

    /**
     * A number written in the person's language, without rounding.
     *
     * @param float|int $value The number.
     * @return string
     */
    public static function localise($value): string {
        if (is_int($value)) {
            return (string) $value;
        }

        return format_float((float) $value, -1, true, true);
    }
}
