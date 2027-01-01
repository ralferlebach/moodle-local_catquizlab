<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_catquizlab\local;

/**
 * What a worker says about an execution, in the shape the pages read it (#223).
 *
 * A report is JSON from outside. The run page, the logs and the exports take a word here and a list there; a list where a
 * word belongs ended the run page with an error for as long as the row was kept. What does not have its shape is left out,
 * when it is stored and again when it is read, because rows written before are still there.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class worker_report {
    /** @var mixed[] The words of a part: any name, one value each. */
    private const WORDS = ['*' => null];

    /**
     * @var mixed[] Everything a worker says, by name ('*': any other name, or the entries of a list). null: one value;
     *     true: kept as it is, shown nowhere; an array: again by name. Everything else in the history is the server's word.
     */
    private const SHAPE = [
        'browser' => ['events' => ['*' => self::WORDS], 'statuses' => true, 'submits' => true],
        'transport' => self::WORDS,
        'artefacts' => ['files' => self::WORDS, '*' => null],
        'truncated' => self::WORDS,
        'reconciliations' => ['*' => ['server' => self::WORDS, '*' => null]],
        'reopenings' => ['*' => ['statuses' => self::WORDS, '*' => null]],
        'progress' => ['serverend' => self::WORDS, '*' => null],
    ];

    /**
     * A report as the worker sent it: its own parts only, each in its shape.
     *
     * @param mixed[] $said The decoded report.
     * @return mixed[]
     */
    public static function of(array $said): array {
        return self::shaped(array_intersect_key($said, self::SHAPE), self::SHAPE);
    }

    /**
     * A stored diagnosis as the pages read it: the worker's parts in their shape, the server's as they are.
     *
     * @param mixed[] $diagnosis The decoded diagnosis.
     * @return mixed[]
     */
    public static function within(array $diagnosis): array {
        $own = self::of($diagnosis);
        foreach (array_keys(array_intersect_key($diagnosis, self::SHAPE)) as $part) {
            if (!isset($own[$part])) {
                unset($diagnosis[$part]);
            }
        }

        return array_replace($diagnosis, $own);
    }

    /**
     * The values that have their shape, in their order.
     *
     * @param mixed[] $values The values.
     * @param mixed[] $shape Their shape, as SHAPE.
     * @return mixed[]
     */
    private static function shaped(array $values, array $shape): array {
        $out = [];
        foreach ($values as $name => $value) {
            $form = array_key_exists($name, $shape) ? $shape[$name] : ($shape['*'] ?? null);
            if (is_array($form) && is_array($value)) {
                $out[$name] = self::shaped($value, $form);
            } else if ($form === true || ($form === null && !is_array($value))) {
                $out[$name] = $value;
            }
        }

        return array_is_list($values) ? array_values($out) : $out;
    }
}
