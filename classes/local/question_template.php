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

/**
 * Question template: render a multiple-choice item from a spec.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Renders a templated multiple-choice question for a materialised item (E2.1).
 *
 * A template is a plain array with a question-text template, a 'single' flag
 * (a dichotomous item is single-choice 1-of-4; a polytomous item is single-choice
 * with one option per ordered response category, ascending by credit) and a list
 * of option templates each carrying a grading fraction (1.0 correct, 0 for a
 * distractor, k/m for the k-th of m graded categories). Both the
 * question text and each option text may use placeholders — {scalename},
 * {scalelabel}, {scalenumber}, {itemname}, {itemnumber}, {itemid}, {itemkey},
 * {difficulty}, {discrimination}, {guessing} — which are filled from the item
 * spec. Rendering is pure and testable; the engine-side question and item
 * creation consume its output.
 *
 * The defaults name the scale by its label in the blueprint (K1.2) and the item
 * by its canonical key, not by the engine scale's name, which carries the run:
 * the same item reads the same in every run of a replication (#154). They are
 * rendered in the site's language, whoever triggers the provisioning, for the
 * same reason. {scalename} stays available to own templates.
 */
class question_template {
    /**
     * Default single-choice (dichotomous) template: 1 correct of 4.
     *
     * @return array<mixed>
     */
    public static function default_dichotomous(): array {
        return [
            'name'         => '{itemname} — {scalelabel}',
            'questiontext' => self::text('question:text_single'),
            'single'       => true,
            'options'      => [
                ['text' => self::text('question:correct'), 'fraction' => 1.0],
                ['text' => self::text('question:distractor', 'A'), 'fraction' => 0.0],
                ['text' => self::text('question:distractor', 'B'), 'fraction' => 0.0],
                ['text' => self::text('question:distractor', 'C'), 'fraction' => 0.0],
            ],
        ];
    }

    /**
     * Default ordered-category (polytomous) template.
     *
     * @param int $categories The number of response categories the model declares.
     * @return array<mixed>
     */
    public static function default_polytomous(int $categories = 4): array {
        $categories = max(2, $categories);
        $top = $categories - 1;

        // One option per ordered response category, ascending by credit, so the
        // category k the oracle picks is the k-th option. The number of
        // categories follows the model, because a GPCM item with five
        // categories cannot be answered on a four-option question — the fifth
        // category would be unreachable and the item silently truncated.
        $labels = [];
        foreach ([0, 1, 2, 3, 4] as $k) {
            $labels[$k] = self::text('question:level_' . $k);
        }

        $options = [];
        for ($k = 0; $k <= $top; $k++) {
            $label = $k === $top ? self::text('question:level_full')
                : ($labels[$k] ?? self::text('question:levelplain', $k));
            $options[] = [
                'text'     => self::text('question:leveloption', (object) ['k' => $k, 'label' => $label]),
                'fraction' => $top > 0 ? round($k / $top, 7) : 0.0,
            ];
        }

        return [
            'name'         => self::text('question:name_poly'),
            'questiontext' => self::text('question:text_poly'),
            // Shuffling is disabled on save, so the definition order is the
            // on-screen order and category k stays the k-th option.
            'single'       => true,
            'options'      => $options,
        ];
    }

    /**
     * Render a question from an item spec and a template.
     *
     * @param array<mixed> $item The item spec (scalename, scalenumber, itemname, itemnumber,
     *                    itemid, difficulty, discrimination, guessing).
     * @param array<mixed>|null $template The template; defaults to dichotomous, or polytomous
     *                    when $item['polytomous'] is truthy.
     * @return array{name: string, questiontext: string, single: bool, idnumber: string,
     *     answers: list<array{fraction: float, text: string}>}
     */
    public static function render(array $item, ?array $template = null): array {
        if ($template === null) {
            $polytomous = !empty($item['polytomous'])
                || (isset($item['model']) && model_catalog::has((string) $item['model'])
                    && model_catalog::is_polytomous((string) $item['model']));
            // Categories come from the model when the item carries them, from
            // the threshold count when it carries steps, and otherwise from the
            // documented default of four.
            $steps = (array) ($item['steps'] ?? []);
            $categories = (int) ($item['categories'] ?? ($steps !== [] ? count($steps) + 1 : 4));
            $template = $polytomous
                ? self::default_polytomous($categories)
                : self::default_dichotomous();
        }

        $answers = [];
        foreach ($template['options'] ?? [] as $option) {
            $answers[] = [
                'text'     => self::substitute((string) ($option['text'] ?? ''), $item),
                'fraction' => (float) ($option['fraction'] ?? 0.0),
            ];
        }

        return [
            'name'         => self::substitute((string) ($template['name'] ?? '{itemname}'), $item),
            'questiontext' => self::substitute((string) ($template['questiontext'] ?? ''), $item),
            'single'       => (bool) ($template['single'] ?? true),
            'answers'      => $answers,
            // The identifier the question carries into the question bank and
            // through an XML export. Prefixed with the run, because several
            // runs share one question category and an ID number has to be
            // unique within it.
            'idnumber'     => self::idnumber($item),
        ];
    }

    /**
     * The ID number a rendered question carries.
     *
     * The lab's item name lives only in its own table otherwise, so a question
     * exported to another site — or simply looked at in the question bank —
     * could not be traced back to the item it represents.
     *
     * The run id is part of it because several runs share one question
     * category and an ID number has to be unique within it.
     *
     * @param array<mixed> $item The item spec.
     * @return string Empty when the item has no name to identify it by.
     */
    public static function idnumber(array $item): string {
        $itemname = trim((string) ($item['itemname'] ?? ''));
        if ($itemname === '') {
            return '';
        }
        $runid = (int) ($item['runid'] ?? 0);

        return $runid > 0 ? 'r' . $runid . '-' . $itemname : $itemname;
    }

    /**
     * Replace {placeholder} tokens in a string from the item spec.
     *
     * @param string $text The template text.
     * @param array<mixed> $item The item spec.
     * @return string
     */
    protected static function substitute(string $text, array $item): string {
        $keys = ['scalename', 'scalelabel', 'scalenumber', 'itemname', 'itemnumber', 'itemid', 'itemkey',
            'difficulty', 'discrimination', 'guessing'];

        $replacements = [];
        foreach ($keys as $key) {
            $replacements['{' . $key . '}'] = self::stringify($item[$key] ?? '');
        }

        return strtr($text, $replacements);
    }

    /**
     * A string of the plugin in the site's language: the same question text whoever provisions the run (#154).
     *
     * @param string $key The string key.
     * @param mixed $a Its argument.
     * @return string
     */
    protected static function text(string $key, $a = null): string {
        global $CFG;

        return get_string_manager()->get_string($key, 'local_catquizlab', $a, (string) ($CFG->lang ?? 'en'));
    }

    /**
     * Render a spec value as a string, trimming float noise to 4 decimals.
     *
     * @param mixed $value The value.
     * @return string
     */
    protected static function stringify($value): string {
        if (is_float($value)) {
            return (string) round($value, 4);
        }
        return (string) $value;
    }
}
