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

/**
 * What the engine actually holds for a run's test, against what it should hold.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Reads a provisioned test back from the engine and compares it (#101, #104).
 *
 * Provisioning writes settings; the engine stores them as it sees fit. The only
 * proof that a run tests what its definition says is the engine's own record of
 * the test — so that record is read back, field by field, and compared with
 * what this plugin intended to send.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provisioning_check {
    /**
     * The engine's settings of a run's test, as stored there now.
     *
     * @param int $runid The run.
     * @return array<mixed>|null
     */
    public static function engine_settings(int $runid): ?array {
        return self::engine_settings_of([$runid])[$runid] ?? null;
    }

    /**
     * The engine's settings of the tests of several runs, in one query (#199 AK02: three a run).
     *
     * @param int[] $runids The runs.
     * @return array<int, array<mixed>> Run => settings; a run without a readable test is left out.
     */
    public static function engine_settings_of(array $runids): array {
        global $DB;

        $out = [];
        foreach (array_chunk(array_values(array_unique($runids)), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $rows = $DB->get_records_sql(
                "SELECT r.id, t.json
                   FROM {local_catquizlab_run} r
                   JOIN {course_modules} cm ON cm.id = r.testcmid
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'adaptivequiz'
                   JOIN {local_catquiz_tests} t ON t.componentid = cm.instance AND t.component = :component
                  WHERE r.id $insql AND r.testcmid > 0",
                $params + ['component' => test_binder::TEST_COMPONENT]
            );
            foreach ($rows as $row) {
                $settings = json_decode((string) $row->json, true);
                if (is_array($settings)) {
                    $out[(int) $row->id] = $settings;
                }
            }
        }

        return $out;
    }

    /**
     * Compare a run's test in the engine with what its definition asks for.
     *
     * @param int $runid The run.
     * @return array{ok: bool, differences: string[], checked: array<string, array{expected: mixed, actual: mixed}>}
     */
    public static function compare(int $runid): array {
        global $DB;

        // The run's own definition, from where the run keeps it: the manifest's
        // config block, not the manifest itself.
        $record = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $definition = $record ? run_registry::definition_for($record) : null;
        $settings = self::engine_settings($runid);

        if (!is_array($definition) || $definition === [] || $settings === null) {
            return [
                'ok'          => false,
                'differences' => [get_string('check:notest', 'local_catquizlab')],
                'checked'     => [],
            ];
        }

        $options = test_provisioner::options_from_definition($definition);
        $expected = [
            'strategy'               => (int) $options['teststrategy'],
            'maxquestions'           => (int) $options['maxquestions'],
            'minquestions'           => (int) $options['minquestions'],
            'maxquestionspersubscale' => (int) $options['maxquestionspersubscale'],
            'minquestionspersubscale' => (int) $options['minquestionspersubscale'],
            'se_min'                 => round((float) $options['se_min'], 4),
            'se_max'                 => round((float) $options['se_max'], 4),
            'includepilot'           => !empty($options['includepilot']) ? 1 : 0,
        ];
        $actual = [
            'strategy'               => (int) ($settings['catquiz_selectteststrategy'] ?? 0),
            'maxquestions'           => (int) ($settings['maxquestionsgroup']['catquiz_maxquestions'] ?? PHP_INT_MIN),
            'minquestions'           => (int) ($settings['maxquestionsgroup']['catquiz_minquestions'] ?? PHP_INT_MIN),
            'maxquestionspersubscale' => (int) ($settings['maxquestionsscalegroup']['catquiz_maxquestionspersubscale']
                ?? PHP_INT_MIN),
            'minquestionspersubscale' => (int) ($settings['maxquestionsscalegroup']['catquiz_minquestionspersubscale']
                ?? PHP_INT_MIN),
            'se_min'                 => round((float) ($settings['catquiz_standarderrorgroup']['catquiz_standarderror_min']
                ?? -1), 4),
            'se_max'                 => round((float) ($settings['catquiz_standarderrorgroup']['catquiz_standarderror_max']
                ?? -1), 4),
            'includepilot'           => !empty($settings['catquiz_includepilotquestions']) ? 1 : 0,
        ];

        // The root scale as the engine holds it (#102): its range is what the
        // engine can estimate within, and must be the range the simulated
        // abilities were drawn from.
        $range = ability_distribution::of($definition);
        $root = $DB->get_records_select(
            'local_catquizlab_scalemap',
            'runid = :runid AND parentcatscaleid = 0',
            ['runid' => $runid],
            'generation DESC, id DESC',
            'id, catscaleid',
            0,
            1
        );
        $root = reset($root);
        if ($root !== false && $DB->get_manager()->table_exists('local_catquiz_catscales')) {
            $scale = $DB->get_record('local_catquiz_catscales', ['id' => $root->catscaleid], 'id, minscalevalue, maxscalevalue');
            $expected['scale_min'] = round($range['min'], 4);
            $expected['scale_max'] = round($range['max'], 4);
            $actual['scale_min'] = $scale ? round((float) $scale->minscalevalue, 4) : null;
            $actual['scale_max'] = $scale ? round((float) $scale->maxscalevalue, 4) : null;
        }

        $differences = [];
        $checked = [];
        foreach ($expected as $field => $value) {
            $checked[$field] = ['expected' => $value, 'actual' => $actual[$field] ?? null];
            if (($actual[$field] ?? null) !== $value) {
                $differences[] = get_string('check:difference', 'local_catquizlab', (object) [
                    'field'    => $field,
                    'expected' => json_encode($value),
                    'actual'   => json_encode($actual[$field] ?? null),
                ]);
            }
        }

        return ['ok' => $differences === [], 'differences' => $differences, 'checked' => $checked];
    }
}
