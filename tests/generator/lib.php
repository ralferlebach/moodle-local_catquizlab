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
 * Test data generator for local_catquizlab.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Generator for local_catquizlab test data.
 */
class local_catquizlab_generator extends component_generator_base {
    /**
     * Create an experiment definition record.
     *
     * @param array $record Optional field overrides.
     * @return \stdClass The inserted experiment record including its id.
     */
    public function create_experiment(array $record = []): \stdClass {
        global $DB, $USER;

        // A generated experiment carries a complete, valid definition: a
        // behat scenario that opens the editor needs one that survives
        // validation, and a half-filled stub would fail there rather than in
        // the step that is actually being tested.
        $definition = \local_catquizlab\local\experiment_definition::example_baseline();
        foreach (['strategy', 'model', 'replications', 'seed', 'tier'] as $key) {
            if (isset($record[$key])) {
                $definition[$key] = is_numeric($record[$key]) ? (int) $record[$key] : $record[$key];
                unset($record[$key]);
            }
        }
        // Several strategies at once, as a sweep: "fastest,classic,allsubs".
        if (!empty($record['sweepstrategies'])) {
            $definition['sweep']['factors']['strategy'] = array_map('trim', explode(',', (string) $record['sweepstrategies']));
        }
        if (isset($record['name'])) {
            $definition['name'] = $record['name'];
        }
        // Any other part of the definition, laid over the baseline: budgets, pool, persons.
        if (isset($record['definition']) && is_array($record['definition'])) {
            $definition = array_replace_recursive($definition, $record['definition']);
            unset($record['definition']);
        }

        $defaults = [
            'name'         => $definition['name'] ?? ('Experiment '
                . ($DB->count_records('local_catquizlab_experiment') + 1)),
            'tier'         => (string) ($definition['tier'] ?? 'baseline'),
            'configjson'   => json_encode($definition, JSON_UNESCAPED_SLASHES),
            'status'       => 0,
            'usermodified' => $USER->id ?? 0,
            'timecreated'  => time(),
            'timemodified' => time(),
        ];
        $experiment = (object) array_merge($defaults, $record);
        $experiment->id = $DB->insert_record('local_catquizlab_experiment', $experiment);

        return $experiment;
    }

    /**
     * Create a run belonging to an experiment.
     *
     * @param array $record Field overrides; 'experimentid' is created on the fly when omitted.
     * @return \stdClass The inserted run record including its id.
     */
    public function create_run(array $record = []): \stdClass {
        global $DB, $USER;

        if (empty($record['experimentid'])) {
            $record['experimentid'] = $this->create_experiment()->id;
        }

        $defaults = [
            'cellkey'      => 'cell-' . ($DB->count_records('local_catquizlab_run') + 1),
            'seed'         => 42,
            'replication'  => 1,
            'status'       => 0,
            'manifestjson' => null,
            'usermodified' => $USER->id ?? 0,
            'timecreated'  => time(),
            'timemodified' => time(),
        ];
        // A run bound to an activity carries its instance and its course, as run_registry::bind_activity() and the
        // provisioner write them (#187: the claim checks the full identity). Given explicitly, kept as given.
        if (!empty($record['testcmid'])) {
            $cm = $DB->get_record('course_modules', ['id' => (int) $record['testcmid']], 'id, course, instance');
            if ($cm && !array_key_exists('testinstance', $record)) {
                $record['testinstance'] = (int) $cm->instance;
            }
            if ($cm && !array_key_exists('courseid', $record)) {
                $record['courseid'] = (int) $cm->course;
            }
        }
        $run = (object) array_merge($defaults, $record);
        $run->id = \local_catquizlab\local\run_revision::start((int) $DB->insert_record('local_catquizlab_run', $run));

        return $run;
    }

    /**
     * A run's root scale in an engine context of its own, as the materialiser provisions it (#174 AK04): the population
     * guard reads a run's contexts from its scale map, and a run whose test is a stand-in activity has no other (0.7.90:
     * the forecast applies the guard as job_claim does, #181 AK11).
     *
     * @param int $runid The run.
     * @param int|null $contextid Its engine context; null for one of its own.
     * @return \stdClass The scale map row including its id.
     */
    public function create_root_scale(int $runid, ?int $contextid = null): \stdClass {
        global $DB;

        $row = (object) ['runid' => $runid, 'catscaleid' => 1, 'parentcatscaleid' => 0,
            'contextid' => $contextid ?? 1000000 + $runid, 'level' => 0, 'nodekey' => 'root', 'generation' => 1,
            'name' => 'root', 'timecreated' => time(), 'timemodified' => time()];
        $row->id = $DB->insert_record('local_catquizlab_scalemap', $row);

        return $row;
    }

    /**
     * Create a pool variant for an experiment.
     *
     * @param array $record Field overrides; 'experimentid' is created on the fly when omitted.
     * @return \stdClass The inserted pool record including its id.
     */
    public function create_pool(array $record = []): \stdClass {
        global $DB;

        if (empty($record['experimentid'])) {
            $record['experimentid'] = $this->create_experiment()->id;
        }

        $defaults = [
            'variant'            => 'ideal',
            'recipejson'         => json_encode(['seed' => 42]),
            'scaleid'            => null,
            'questioncategoryid' => null,
            'timecreated'        => time(),
            'timemodified'       => time(),
        ];
        $pool = (object) array_merge($defaults, $record);
        $pool->id = $DB->insert_record('local_catquizlab_pool', $pool);

        return $pool;
    }

    /**
     * Create a simulated person belonging to a run.
     *
     * @param array $record Field overrides; 'runid' is created on the fly when omitted.
     * @return \stdClass The inserted person record including its id.
     */
    public function create_person(array $record = []): \stdClass {
        global $DB;

        if (empty($record['runid'])) {
            $record['runid'] = $this->create_run()->id;
        }

        $defaults = [
            'stratum'       => 'conforming',
            'abilityglobal' => 0.0,
            'profilejson'   => json_encode(['global' => 0.0, 'categories' => []]),
            'moodleuserid'  => null,
            'timecreated'   => time(),
            'timemodified'  => time(),
        ];
        $person = (object) array_merge($defaults, $record);
        $person->id = $DB->insert_record('local_catquizlab_person', $person);

        return $person;
    }

    /**
     * Register a live worker process (#184, re-audit 08.12.2026): a report of a sitting is applied only for a worker
     * id the registry holds, live, under the reporter's generation. Tests that hand a lease to a worker id directly
     * register it here, as the claim or the first heartbeat does in a real run. Idempotent: a registered id is kept.
     *
     * @param string $workerid The worker id.
     * @param string $generation Its generation; '' for a process registered before 0.7.98.
     * @param int $slot Its slot.
     * @return \stdClass The registry row.
     */
    public function create_worker(string $workerid, string $generation = '', int $slot = 1): \stdClass {
        global $DB;

        $existing = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid]);
        if ($existing) {
            return $existing;
        }
        $now = time();
        $row = (object) ['workerid' => $workerid, 'slot' => $slot,
            'status' => \local_catquizlab\local\worker_registry::STATUS_RUNNING, 'pid' => null, 'hostname' => null,
            'jobsdone' => 0, 'stoprequested' => 0, 'currentattempt' => 0, 'workerstate' => 'working',
            'heartbeat' => $now, 'timestarted' => $now, 'startsat' => 0,
            'generation' => $generation === '' ? null : $generation, 'timecreated' => $now, 'timemodified' => $now];
        $row->id = $DB->insert_record('local_catquizlab_worker', $row);

        return $row;
    }

    /**
     * The start of an execution in a sitting's history, as the claim writes it: only an execution that was the worker's own is
     * told what became of the sitting, and only its late calls are noted (#222, #223).
     *
     * @param int $attemptid The sitting.
     * @param string $workerid The worker it was handed to.
     * @param int $execution The execution's identity, which is the id of this row.
     * @return void
     */
    public function hand_out(int $attemptid, string $workerid, int $execution = 1): void {
        global $DB;

        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'runid, tries', MUST_EXIST);
        $DB->import_record('local_catquizlab_attemptlog', (object) ['id' => $execution, 'attemptid' => $attemptid,
            'runid' => $sitting->runid, 'tryno' => $sitting->tries, 'executionid' => $execution, 'workerid' => $workerid,
            'outcome' => \local_catquizlab\local\attempt_history::STARTED, 'timecreated' => time()]);
    }

    /**
     * Have what is kept for some seconds read just now: for a test that compares numbers of queries. Whatever is measured
     * when it runs out pays for the next reading, and a comparison is red when that is one of its two sides. The load guard
     * counts its window again every 30 seconds (gate of 25.12.2026), and the share of database connections is read again
     * after 10: two queries more on MariaDB (CI of 02.01.2027).
     *
     * @return void
     */
    public function settle_load_guard(): void {
        set_config('loadguard', json_encode(['checked' => time()]), 'local_catquizlab');
        // Moodle reads the changed settings again: here, and not in what is measured.
        get_config('local_catquizlab');
        (new \ReflectionProperty(\local_catquizlab\local\work_budget::class, 'reading'))->setValue(null, null);
        \local_catquizlab\local\work_budget::limits();
    }
}
