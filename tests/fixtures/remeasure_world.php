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

namespace local_catquizlab;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\engine_policy;
use local_catquizlab\local\engine_use;
use local_catquizlab\local\environment;
use local_catquizlab\local\experiment_container;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_orchestrator;
use local_catquizlab\local\simulated_account;
use local_catquizlab\local\trace_digest;
use local_catquizlab\local\twin_response;

/**
 * Finished runs as the setup makes them, with sittings that ended as a test says, for measuring them again (#215).
 *
 * The runs, their pools, scales, tests, settings and records are the setup's own. The sittings beyond the few it sets up
 * are written in sets: accounts, persons, engine attempts and collected traces whose answers are the twins' own.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait remeasure_world {
    /** @var int The last question usage id given to an engine attempt written here. */
    protected int $usages = 9000000;

    /**
     * An experiment whose runs are set up.
     *
     * @param string[] $strategies The strategies.
     * @param int $replications The replications.
     * @param string[] $variants The pool variants.
     * @param mixed[] $more Overrides of the definition.
     * @return array{experimentid: int, runs: int[]}
     */
    protected function world(
        array $strategies = ['classic'],
        int $replications = 1,
        array $variants = ['ideal'],
        array $more = []
    ): array {
        if (!environment::engine_available() || !environment::adaptivequiz_available()) {
            $this->markTestSkipped('Needs local_catquiz and mod_adaptivequiz: the runs are set up as on a real site.');
        }
        if ((int) get_config('local_catquizlab', experiment_container::SETTING_COURSE) <= 0) {
            $course = $this->getDataGenerator()->create_course();
            set_config(experiment_container::SETTING_COURSE, $course->id, 'local_catquizlab');
        }
        $definition = array_replace_recursive(experiment_definition::example_baseline(), [
            'name' => 'Again ' . random_string(6),
            'replications' => $replications,
            'persons' => ['count' => 1],
            'budgets' => ['global' => ['minitems' => 4, 'maxitems' => 20], 'subscale' => ['minitems' => 1, 'maxitems' => 5]],
        ], $more);
        $definition['pool']['scales'] = ['categories' => 2, 'subcategories' => 2, 'itemspersubscale' => 4];
        $definition['sweep']['factors'] = ['strategy' => $strategies, 'variant' => $variants];
        $experimentid = (int) experiment_service::save($definition)['id'];
        $runs = array_map('intval', experiment_service::create_sweep($experimentid)['runs']);
        foreach ($runs as $runid) {
            $done = run_orchestrator::setup($runid);
            $this->assertTrue($done['ok'], json_encode($done));
            // What the first claim records: the engine's policy.
            engine_policy::check($runid);
        }

        return ['experimentid' => $experimentid, 'runs' => $runs];
    }

    /**
     * Give a run its sittings, the setup's own first, and end it.
     *
     * @param int $runid The run.
     * @param string[] $ends One end per sitting: regular, timeout, error, closed, incomplete, unknown, exhausted, held,
     *     decided, cancelled or open.
     * @param int $status The run's status after it.
     * @return int[] The sittings, in the order of the ends.
     */
    protected function ended(int $runid, array $ends, int $status = registry::STATUS_FINISHED): array {
        global $CFG, $DB;

        // One commit for the lot: a thousand small ones take most of the time.
        $transaction = $DB->start_delegated_transaction();
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        $first = $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id', '*', 0, 1);
        $first = reset($first);
        $n = count($ends);
        $manifest = json_decode($run->manifestjson, true);
        $manifest['config']['definition']['persons']['count'] = $n;
        $DB->update_record('local_catquizlab_run', (object) ['id' => $runid, 'manifestjson' => json_encode($manifest),
            'status' => $status, 'timemodified' => time()]);
        $users = [];
        for ($i = 1; $i < $n; $i++) {
            $name = sprintf('catlab_r%d_x%05d', $runid, $i);
            $users[] = ['username' => $name, 'email' => $name . '@' . simulated_account::DOMAIN,
                'mnethostid' => $CFG->mnet_localhost_id,
                'confirmed' => 1, 'suspended' => 1, 'auth' => 'manual', 'firstname' => 'Sim', 'lastname' => $name,
                'timecreated' => time(), 'timemodified' => time()];
        }
        $DB->insert_records('user', $users);
        $ids = $DB->get_records_select_menu('user', $DB->sql_like('username', '?'), [
            $DB->sql_like_escape('catlab_r' . $runid . '_x') . '%'], 'username', 'id, username');
        $persons = [];
        foreach (array_keys($ids) as $i => $userid) {
            $person = clone $first;
            unset($person->id);
            $person->moodleuserid = $userid;
            $person->twinindex = $i + 1;
            $person->twinid = $first->twinid . '-' . ($i + 1);
            $persons[] = $person;
        }
        $DB->insert_records('local_catquizlab_person', $persons);
        $persons = array_values($DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id'));
        $attempts = [];
        foreach (array_slice($persons, 1) as $person) {
            $attempts[] = ['runid' => $runid, 'personid' => $person->id, 'status' => 0, 'timecreated' => time(),
                'timemodified' => time()];
        }
        $DB->insert_records('local_catquizlab_attempt', $attempts);
        $sittings = $DB->get_records_menu('local_catquizlab_attempt', ['runid' => $runid], 'personid', 'personid, id');
        $out = [];
        foreach ($persons as $person) {
            $out[] = (int) $sittings[$person->id];
        }
        $this->played($runid, array_combine($out, $ends));
        $transaction->allow_commit();

        return $out;
    }

    /**
     * End sittings as if they had been played: an engine attempt each, bound, and what the collection leaves.
     *
     * @param int $runid The run.
     * @param mixed[] $ends Sitting => end, as ended() takes them.
     * @return void
     */
    protected function played(int $runid, array $ends): void {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        $instance = (int) $DB->get_field('course_modules', 'instance', ['id' => $run->testcmid], MUST_EXIST);
        $items = array_values($DB->get_records('local_catquizlab_item', ['runid' => $runid], 'questionid'));
        $scales = $DB->get_fieldset_select('local_catquizlab_scalemap', 'catscaleid', 'runid = ?', [$runid]);
        $people = $DB->get_records_sql('SELECT a.id AS sittingid, p.* FROM {local_catquizlab_attempt} a
            JOIN {local_catquizlab_person} p ON p.id = a.personid WHERE a.runid = ?', [$runid]);
        $engines = [];
        $usage = $this->usages;
        foreach ($ends as $sittingid => $end) {
            if (!in_array($end, ['open', 'cancelled'], true)) {
                $engines[$sittingid] = ['instance' => $instance, 'userid' => $people[$sittingid]->moodleuserid,
                    'uniqueid' => ++$this->usages, 'attemptstate' => 'complete', 'attemptstopcriteria' => $end,
                    'questionsattempted' => $end === 'regular' ? count($items) : 5, 'timecreated' => time() - 100,
                    'timemodified' => time()];
            }
        }
        $DB->insert_records('adaptivequiz_attempt', array_values($engines));
        $bound = $DB->get_records_select_menu(
            'adaptivequiz_attempt',
            'uniqueid > ? AND uniqueid <= ?',
            [$usage, $this->usages],
            '',
            'uniqueid, id'
        );
        $log = [];
        $engine = engine_use::now();
        foreach (array_keys($engines) as $sittingid) {
            $log[] = ['attemptid' => $sittingid, 'runid' => $runid, 'executionid' => 5000 + $sittingid, 'outcome' => 'started',
                'reasoncode' => null, 'timecreated' => time(), 'engine' => $engine];
        }
        foreach ($ends as $sittingid => $end) {
            $person = $people[$sittingid];
            $row = ['id' => $sittingid, 'tries' => 1, 'executionid' => 5000 + $sittingid,
                'engineattemptid' => isset($engines[$sittingid]) ? (int) $bound[$engines[$sittingid]['uniqueid']] : null,
                'timemodified' => time()];
            if (in_array($end, ['open', 'cancelled'], true)) {
                $row['status'] = $end === 'open' ? attempt_scheduler::STATUS_QUEUED : attempt_scheduler::STATUS_CANCELLED;
                $row['executionid'] = $row['tries'] = 0;
                $DB->update_record('local_catquizlab_attempt', (object) $row, true);
                continue;
            }
            if (in_array($end, ['exhausted', 'held', 'decided'], true)) {
                $row = ['status' => attempt_scheduler::STATUS_FAILED, 'tries' => 3, 'lasterror' => 'net::ERR_TIMED_OUT'] + $row;
                $log[] = ['attemptid' => $sittingid, 'runid' => $runid, 'executionid' => $row['executionid'],
                    'outcome' => ['exhausted' => 'failed', 'held' => 'held', 'decided' => 'decided'][$end],
                    'reasoncode' => 'browser_timeout', 'timecreated' => time(), 'engine' => null];
                $DB->update_record('local_catquizlab_attempt', (object) $row, true);
                continue;
            }
            $trace = $this->trace($run, $person, $items, $end === 'regular' ? count($items) : 5, $scales);
            $verdict = ['regular' => [completion_contract::REGULAR, '', 'se'],
                'timeout' => [completion_contract::TECHNICAL, completion_contract::HOST_TIMEOUT, 'timeout'],
                'error' => [completion_contract::TECHNICAL, completion_contract::ENGINE_ERROR, 'errorfetchnextquestion'],
                'closed' => [completion_contract::TECHNICAL, completion_contract::CLOSED_BY_SOMEBODY, 'finished_other'],
                'incomplete' => [completion_contract::INCOMPLETE, '', 'errornoitems'],
                'unknown' => [completion_contract::UNKNOWN, '', 'finished_other']][$end];
            $trace['stopreason'] = $verdict[2];
            $trace = json_encode($trace);
            $digest = json_encode(trace_digest::of(json_decode($trace, true)));
            $DB->update_record('local_catquizlab_attempt', (object) (['status' => attempt_scheduler::STATUS_COLLECTED,
                'tracejson' => $trace, 'tracebytes' => strlen($trace), 'digestjson' => $digest, 'digestbytes' => strlen($digest),
                'runtimems' => 1000, 'completionjson' => json_encode(['rules' => completion_contract::RULES, 'source' => 'worker',
                    'technical' => $verdict[1], 'end' => $verdict[2], 'trace' => 'intact', 'defects' => [],
                    'class' => $verdict[0]])] + $row), true);
            $log[] = ['attemptid' => $sittingid, 'runid' => $runid, 'executionid' => $row['executionid'], 'outcome' => 'collected',
                'reasoncode' => '', 'timecreated' => time(), 'engine' => null];
        }
        $DB->insert_records('local_catquizlab_attemptlog', $log);
    }

    /**
     * What a sitting's engine attempt recorded: its questions, the twin's own answers, an estimate.
     *
     * @param \stdClass $run The run.
     * @param \stdClass $person The person.
     * @param \stdClass[] $items The run's items, in the order it meets them.
     * @param int $length How many of them it met.
     * @param int[] $scales The run's scales.
     * @return mixed[]
     */
    protected function trace(\stdClass $run, \stdClass $person, array $items, int $length, array $scales): array {
        $responses = [];
        foreach (array_slice($this->answers($run, $person, $items), 0, $length, true) as $questionid => $fraction) {
            $responses[$questionid] = ['questionid' => (string) $questionid, 'slot' => count($responses) + 1,
                'timecreated' => 1000 + count($responses), 'fraction' => $fraction];
        }
        $theta = round(sin((int) $person->id), 6);

        return ['items' => array_keys($responses), 'nitems' => count($responses), 'steps' => count($responses),
            'responses' => array_map(static fn(array $r): float => (float) $r['fraction'], $responses),
            'scaleabilities' => array_fill_keys($scales, $theta), 'scalestandarderrors' => array_fill_keys($scales, 0.4),
            'scalesesource' => array_fill_keys($scales, 'engine-scale'),
            'finaltheta' => $theta, 'finalse' => 0.4, 'finalsesource' => 'engine-root',
            'progress' => ['playedquestions' => array_map(static fn(int $id): array => ['id' => $id], array_keys($responses)),
                'responses' => $responses]];
    }

    /**
     * A twin's answers to the run's items.
     *
     * A twin that would answer all of them the same way has no valid result, by the engine's rules, whatever its end: it
     * is given another identity before its first question, so that the ends alone decide here.
     *
     * @param \stdClass $run The run.
     * @param \stdClass $person The person.
     * @param \stdClass[] $items The items.
     * @return float[] Question id => fraction.
     */
    protected function answers(\stdClass $run, \stdClass $person, array $items): array {
        global $DB;

        for ($other = 0; $other < 50; $other++) {
            $out = [];
            foreach ($items as $item) {
                $answer = twin_response::answer($run, $person, $item, [], (int) $item->questionid);
                $out[(int) $item->questionid] = (float) $answer['fraction'];
            }
            if (count(array_unique($out)) > 1) {
                return $out;
            }
            $person->twinid .= 'x';
            $DB->set_field('local_catquizlab_person', 'twinid', $person->twinid, ['id' => $person->id]);
        }
        $this->fail('no twin answers these items both ways');
    }
}
