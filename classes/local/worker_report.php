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
    /** @var string A whole number. */
    private const NUMBER = 'number';

    /** @var string A text. */
    private const TEXT = 'text';

    /** @var string A text, or null where there was none. */
    private const MAYBE = 'maybe';

    /** @var string Yes, no, or null where it did not come to that. */
    private const FLAG = 'flag';

    /** @var mixed[] The words of a part: any name, one value each. */
    private const WORDS = ['*' => null];

    /** @var mixed[] One response the page received (Recorder in worker/navigation.js). */
    private const RESPONSE = ['status' => self::NUMBER, 'url' => self::TEXT, 'at' => self::NUMBER];

    /** @var mixed[] One submission and the navigations it led to (clickAndSettle() in worker/navigation.js). */
    private const SUBMISSION = [
        'label' => self::TEXT,
        'class' => self::TEXT,
        'context' => ['qubaid' => null, 'slot' => null, 'answered' => null, '?' => true],
        'chain' => ['[]' => ['method' => self::TEXT, 'status' => self::NUMBER, 'url' => self::TEXT, 'location' => self::TEXT,
            'failure' => self::TEXT]],
        'state' => self::MAYBE,
        'navigated' => self::FLAG,
        'error' => self::TEXT,
        'startedat' => self::TEXT,
        'ms' => self::NUMBER,
    ];

    /**
     * @var mixed[] Everything a worker says, by name. null: one value of any kind; a word: one value of that kind; an array: again
     *     by name, with '*' for any other name or the entries of a list, '[]' for a list and nothing else, and '?' where
     *     null may stand instead. What has no entry here is left out. Everything else in the history is the server's word.
     */
    private const SHAPE = [
        'browser' => ['events' => ['*' => self::WORDS], 'statuses' => ['[]' => self::RESPONSE],
            'submits' => ['counts' => ['*' => self::NUMBER], 'last' => ['[]' => self::SUBMISSION]]],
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
        $list = isset($shape['[]']);
        $out = [];
        foreach ($values as $name => $value) {
            if (!$list && !array_key_exists($name, $shape) && !array_key_exists('*', $shape)) {
                continue;
            }
            $form = $list ? $shape['[]'] : (array_key_exists($name, $shape) ? $shape[$name] : $shape['*']);
            if (!is_array($form)) {
                if (self::is_a($value, $form)) {
                    $out[$name] = $value;
                }
            } else if ($value === null && isset($form['?'])) {
                $out[$name] = null;
            } else if (is_array($value) && (!isset($form['[]']) || array_is_list($value))) {
                $kept = self::shaped($value, $form);
                if (!$list || $kept !== []) {
                    $out[$name] = $kept;
                }
            }
        }

        return array_is_list($values) ? array_values($out) : $out;
    }

    /**
     * Whether a value is one of its kind.
     *
     * @param mixed $value The value.
     * @param string|null $kind The kind, or null for any single value.
     * @return bool
     */
    private static function is_a(mixed $value, ?string $kind): bool {
        return match ($kind) {
            self::NUMBER => is_int($value),
            self::TEXT => is_string($value),
            self::MAYBE => $value === null || is_string($value),
            self::FLAG => $value === null || is_bool($value),
            default => !is_array($value),
        };
    }
}
