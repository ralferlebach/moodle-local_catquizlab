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

namespace local_catquizlab\output;

/**
 * A select box whose options are text.
 *
 * Moodle's html_writer::select() escapes the values and writes the labels as they are: a label has to be escaped by whoever
 * calls it, and a name typed by a person was not (#223). Here every label is plain text and escaped in one place.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class menu {
    /**
     * The select box.
     *
     * @param mixed[] $options Value => label, plain text; or groups: [[group label => [value => label]], …].
     * @param string $name The field.
     * @param string|int|mixed[] $selected The value chosen, or several.
     * @param string[]|bool $nothing The entry for nothing chosen, as html_writer::select() takes it.
     * @param mixed[] $attributes The attributes of the element.
     * @return string
     */
    public static function select(
        array $options,
        string $name,
        string|int|array $selected = '',
        array|bool $nothing = false,
        array $attributes = []
    ): string {
        $nothing = is_array($nothing) ? self::escaped($nothing) : $nothing;
        $selected = is_array($selected) ? array_map(static fn(mixed $one): string => (string) $one, $selected) : (string) $selected;

        return \html_writer::select(self::escaped($options), $name, $selected, $nothing, $attributes);
    }

    /**
     * The labels escaped, those within groups too. A group's own label html_writer writes as an attribute, escaped.
     *
     * @param mixed[] $options The options.
     * @return mixed[]
     */
    private static function escaped(array $options): array {
        return array_map(static fn(mixed $label): mixed => is_array($label) ? self::escaped($label) : s((string) $label), $options);
    }
}
