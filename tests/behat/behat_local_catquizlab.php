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
 * Behat steps for the CAT experiment suite.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Steps that set up experiment state a scenario needs.
 *
 * Expanding a sweep goes through the same service the UI and the CLI use, so a
 * scenario cannot accidentally test against runs that were built differently
 * from the ones a real user would get.
 */
class behat_local_catquizlab extends behat_base {
    /**
     * Expand a named experiment into runs.
     *
     * @Given /^the experiment "(?P<name_string>(?:[^"]|\\")*)" has been expanded into runs$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function the_experiment_has_been_expanded_into_runs(string $name): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }

        \local_catquizlab\local\experiment_service::create_sweep((int) $id);
    }

    /**
     * Give every run of an experiment collected sittings, as if they had been played.
     *
     * The results page shows provenance — and with it the stop rules in force —
     * only for runs with collected sittings; a scenario cannot wait for a
     * browser worker to play them.
     *
     * @Given /^the runs of "(?P<name_string>(?:[^"]|\\")*)" have (?P<count_number>\d+) collected sittings each$/
     * @param string $name The experiment name.
     * @param int $count Sittings per run.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function the_runs_have_collected_sittings(string $name, int $count): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }

        /** @var \local_catquizlab_generator $generator */
        $generator = \testing_util::get_data_generator()->get_plugin_generator('local_catquizlab');
        foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $id]) as $run) {
            $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_FINISHED, ['id' => $run->id]);
            for ($i = 0; $i < $count; $i++) {
                $person = $generator->create_person(['runid' => $run->id]);
                $DB->insert_record('local_catquizlab_attempt', (object) [
                    'runid' => $run->id, 'personid' => $person->id,
                    'status' => \local_catquizlab\local\attempt_scheduler::STATUS_COLLECTED,
                    'tries' => 1, 'runtimems' => 4000,
                    'tracejson' => json_encode([
                        'finaltheta' => 0.1 * $i, 'finalse' => 0.34, 'items' => range(1, 15),
                        // A mixed pattern: valid by the engine's definitions (#112).
                        'responses' => array_combine(range(1, 15), array_map(
                            static fn(int $q): float => (float) ($q % 2),
                            range(1, 15)
                        )),
                        'nitems' => 15, 'steps' => 15, 'stopreason' => 'se', 'scaleabilities' => [],
                    ]),
                    'timecreated' => time(), 'timemodified' => time(),
                ]);
            }
        }
    }

    /**
     * Put every run of an experiment into play: two sittings waiting, one being played by a worker.
     *
     * A scenario cannot start a browser worker; stopping (0.7.49) needs something to stop.
     *
     * @Given /^the runs of "(?P<name_string>(?:[^"]|\\")*)" are being played$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function the_runs_are_being_played(string $name): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }

        $slot = 0;
        foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $id]) as $run) {
            $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_RUNNING, ['id' => $run->id]);
            $workerid = 'behat-worker-' . $run->id;
            \local_catquizlab\local\worker_registry::acquire_slot(++$slot, $workerid);
            foreach ([0, 0, 10] as $status) {
                $DB->insert_record('local_catquizlab_attempt', (object) [
                    'runid' => $run->id, 'personid' => 0, 'status' => $status, 'tries' => $status > 0 ? 1 : 0,
                    'leaseowner' => $status > 0 ? $workerid : null, 'leaseexpires' => $status > 0 ? time() + 3600 : 0,
                    'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time(),
                ]);
            }
        }
    }

    /**
     * Open the results of one experiment.
     *
     * @Given /^I open the results of "(?P<name_string>(?:[^"]|\\")*)"$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function i_open_the_results_of(string $name): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        $this->execute('behat_general::i_visit', ['/local/catquizlab/results.php?experimentid=' . $id]);
    }

    /**
     * Give the first run of an experiment a failed sitting with artefacts, as a worker leaves them.
     *
     * @Given /^the first run of "(?P<name_string>(?:[^"]|\\")*)" has a failed sitting with artefacts$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function the_first_run_has_a_failed_sitting_with_artefacts(string $name): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        $run = $DB->get_record_sql(
            'SELECT * FROM {local_catquizlab_run} WHERE experimentid = ? ORDER BY id ASC',
            [$id],
            IGNORE_MULTIPLE
        );
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => 0,
            'status' => \local_catquizlab\local\attempt_scheduler::STATUS_FAILED, 'tries' => 1,
            'lasterror' => 'Execution context was destroyed, most likely because of a navigation.',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $dir = \local_catquizlab\local\artefact_store::execution_dir((int) $run->experimentid, (int) $run->id, $attemptid, 1);
        check_dir_exists($dir, true, true);
        file_put_contents($dir . '/screenshot-last.jpg', 'jpeg');
        file_put_contents($dir . '/dom.html', '<p>page</p>');
        \local_catquizlab\local\attempt_history::record($attemptid, \local_catquizlab\local\attempt_history::FAILED, [
            'tryno' => 1, 'detail' => 'Execution context was destroyed, most likely because of a navigation.',
        ]);
    }

    /**
     * Give the first run of an experiment one collected sitting with a full trace, as the engine keeps it.
     *
     * Items with their parameters, responses and the ability path, and an
     * information the engine would report for them — so that the single-test
     * view has standard errors and test information to show.
     *
     * @Given /^the first run of "(?P<name_string>(?:[^"]|\\")*)" has a collected sitting with a full trace$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function the_first_run_has_a_sitting_with_a_full_trace(string $name): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        $run = $DB->get_record_sql(
            'SELECT * FROM {local_catquizlab_run} WHERE experimentid = ? ORDER BY id ASC',
            [$id],
            IGNORE_MULTIPLE
        );
        $this->add_full_trace_sitting($run, '');
    }

    /**
     * Give every run of an experiment one sitting of the same twin family, with a full trace.
     *
     * @Given /^the runs of "(?P<name_string>(?:[^"]|\\")*)" share twin "(?P<twin_string>(?:[^"]|\\")*)" with full traces$/
     * @param string $name The experiment name.
     * @param string $twin The twin family id.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function the_runs_share_a_twin(string $name, string $twin): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $id], 'id ASC') as $run) {
            $this->add_full_trace_sitting($run, $twin);
        }
    }

    /**
     * One collected sitting with a trace shaped as the engine keeps it.
     *
     * @param \stdClass $run The run.
     * @param string $twin The twin family, or '' for the generator's own.
     * @return void
     */
    protected function add_full_trace_sitting(\stdClass $run, string $twin): void {
        global $DB;

        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_FINISHED, ['id' => $run->id]);

        // Ten items: a sitting the run's own design counts as valid — its minimum is ten questions, its SE bound 1.0
        // (#112: a run is judged by its design where no engine test can be read, as here).
        $played = [];
        $base = [['1.2', '-0.5'], ['0.8', '0.3'], ['1.5', '1.1'], ['1.0', '-1.2'], ['0.9', '0.6']];
        for ($k = 0; $k < 10; $k++) {
            $qid = (string) (11 + $k);
            [$a, $b] = $base[$k % 5];
            $played[$qid] = ['id' => $qid, 'catscaleid' => '5', 'model' => 'raschbirnbaum',
                'discrimination' => $a, 'difficulty' => $b, 'guessing' => '0'];
        }
        $information = 0.0;
        foreach ($played as $item) {
            $information += \local_catquizlab\local\test_flow::item_information($item, 0.2);
        }
        $path = [];
        $responses = [];
        foreach (array_keys($played) as $k => $qid) {
            $estimate = round(0.2 + 0.6 * (-1) ** $k / ($k + 1), 4);
            $path[] = ['step' => $k + 1, 'abilities' => ['1' => $estimate, '5' => $estimate]];
            $responses[$qid] = ['questionid' => $qid, 'fraction' => $k % 3 === 1 ? '0.000' : '1.000'];
        }
        $path[count($path) - 1]['abilities'] = ['1' => 0.2, '5' => 0.2];

        /** @var \local_catquizlab_generator $generator */
        $generator = \testing_util::get_data_generator()->get_plugin_generator('local_catquizlab');
        $person = $generator->create_person(['runid' => $run->id] + ($twin !== '' ? ['twinid' => $twin] : []));
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => $person->id,
            'status' => \local_catquizlab\local\attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'runtimems' => 4000,
            'tracejson' => json_encode([
                'finaltheta' => 0.2, 'finalse' => 1 / sqrt($information), 'information' => $information,
                'items' => array_map('intval', array_keys($played)), 'nitems' => count($played),
                'stopreason' => 'Reached maximum number of questions',
                'scaleabilities' => [],
                'abilitypath' => $path,
                'progress' => [
                    'playedquestions' => $played,
                    'responses' => $responses,
                    'activescales' => [5], 'droppedscales' => [], 'lockedscales' => [],
                ],
            ]),
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        \local_catquizlab\local\attempt_history::record($attemptid, \local_catquizlab\local\attempt_history::COLLECTED, [
            'tryno' => 1,
        ]);
        \local_catquizlab\local\attempt_history::record_outcome_reason($attemptid, 'Reached maximum number of questions');
    }

    /**
     * Open the test-flow tab of an experiment's results.
     *
     * @Given /^I open the test flow of "(?P<name_string>(?:[^"]|\\")*)"$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If no experiment of that name exists.
     */
    public function i_open_the_test_flow_of(string $name): void {
        global $DB;

        $id = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$id) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        $this->execute('behat_general::i_visit', ['/local/catquizlab/results.php?experimentid=' . $id . '&tab=testflow']);
    }

    /**
     * Check the raw content of the last response, for answers that are not HTML (JSON).
     *
     * @Then /^the raw response should contain "(?P<text_string>(?:[^"]|\\")*)"$/
     * @param string $text What it must contain.
     * @return void
     * @throws \Behat\Mink\Exception\ExpectationException If it does not.
     */
    public function the_raw_response_should_contain(string $text): void {
        $content = $this->getSession()->getPage()->getContent();
        if (strpos($content, $text) === false) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'The response does not contain "' . $text . '": ' . substr($content, 0, 300),
                $this->getSession()
            );
        }
    }

    /**
     * Set one budget field of the sweep cell of a strategy, in the experiment form (#96).
     *
     * @When /^I set cell budget "(?P<f_string>[^"]*)" of "(?P<s_string>[^"]*)" in "(?P<n_string>[^"]*)" to "(?P<v_string>[^"]*)"$/
     * @param string $field globalmin, globalmax, subscalemin, subscalemax, semin or semax.
     * @param string $strategy The strategy key.
     * @param string $name The experiment name.
     * @param string $value The value.
     * @return void
     * @throws \coding_exception If the experiment or the cell does not exist.
     */
    public function i_set_the_cell_budget(string $field, string $strategy, string $name, string $value): void {
        global $DB;

        $configjson = $DB->get_field('local_catquizlab_experiment', 'configjson', ['name' => $name]);
        if ($configjson === false) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        $definition = \local_catquizlab\local\experiment_definition::from_json((string) $configjson)->get_normalised();
        $expansion = \local_catquizlab\local\sweep::expand(\local_catquizlab\local\experiment_service::sweep_spec($definition));
        foreach ($expansion['runs'] as $run) {
            if (($run['definition']['strategy'] ?? '') === $strategy) {
                $this->execute('behat_forms::i_set_the_field_to', [
                    \local_catquizlab\form\experiment_form::cell_prefix((string) $run['cellkey']) . $field,
                    $value,
                ]);
                return;
            }
        }
        throw new \coding_exception('No cell of strategy "' . $strategy . '" in "' . $name . '".');
    }

    /**
     * Open the detail page of an experiment's first run.
     *
     * Run ids are database ids, so a scenario cannot know them in advance;
     * matching on a literal "1" only worked while the table happened to start
     * at one.
     *
     * @Given /^I open the first run of "(?P<name_string>(?:[^"]|\\")*)"$/
     * @param string $name The experiment name.
     * @return void
     * @throws \coding_exception If the experiment or its runs are missing.
     */
    public function i_open_the_first_run_of(string $name): void {
        global $DB;

        $experimentid = $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name]);
        if (!$experimentid) {
            throw new \coding_exception('No experiment named "' . $name . '".');
        }
        $runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id', 0, 1);
        if (!$runs) {
            throw new \coding_exception('The experiment "' . $name . '" has no runs.');
        }

        $url = new \moodle_url('/local/catquizlab/runs.php', ['runid' => (int) reset($runs)->id]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Configure a course as the experiment course by its short name.
     *
     * A scenario cannot know the course id in advance, and hard-coding one
     * works only until another fixture is added before it.
     *
     * @Given /^the course "(?P<shortname_string>(?:[^"]|\\")*)" is the experiment course$/
     * @param string $shortname The course short name.
     * @return void
     * @throws \coding_exception If no course with that short name exists.
     */
    public function the_course_is_the_experiment_course(string $shortname): void {
        global $DB;

        $courseid = $DB->get_field('course', 'id', ['shortname' => $shortname]);
        if (!$courseid) {
            throw new \coding_exception('No course with the short name "' . $shortname . '".');
        }

        set_config('experimentcourseid', (int) $courseid, 'local_catquizlab');
    }

    /**
     * Hold all execution through the global control (#194), as an operator would.
     *
     * @Given /^all execution is (?P<mode_string>paused|stopped)$/
     * @param string $mode paused or stopped.
     * @return void
     */
    public function all_execution_is(string $mode): void {
        $admin = get_admin();
        if ($mode === 'paused') {
            \local_catquizlab\local\global_control::pause((int) $admin->id, 'behat');
        } else {
            \local_catquizlab\local\global_control::stop((int) $admin->id, 'behat');
        }
    }

    /**
     * The experiment's place in the line (#195): whether an order for it was accepted.
     *
     * @Then /^the experiment "(?P<name_string>(?:[^"]|\\")*)" should (?P<not_string>not )?be in the line$/
     * @param string $name The experiment's name.
     * @param string $not "not " or "".
     * @return void
     * @throws \coding_exception If it is (not) in the line.
     */
    public function the_experiment_should_be_in_the_line(string $name, string $not = ''): void {
        global $DB;

        $id = (int) $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name], MUST_EXIST);
        $inline = \local_catquizlab\local\execution_queue::entry_of($id) !== null;
        if ($inline === ($not !== '')) {
            throw new \coding_exception('"' . $name . '" is ' . ($inline ? '' : 'not ') . 'in the line.');
        }
    }

    /**
     * Open the batch start's preview for experiments named in order, as the library's selection would (#195).
     *
     * @Given /^I open the batch start of "(?P<names_string>(?:[^"]|\\")*)"$/
     * @param string $names Names, comma separated, in order.
     * @return void
     */
    public function i_open_the_batch_start_of(string $names): void {
        global $DB;

        $ids = [];
        foreach (array_map('trim', explode(',', $names)) as $name) {
            $ids[] = (int) $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name], MUST_EXIST);
        }
        $this->execute('behat_general::i_visit', [(new \moodle_url(
            '/local/catquizlab/batch.php',
            \local_catquizlab\local\execution_queue::batch_params($ids)
        ))->out_as_local_url(false)]);
    }

    /**
     * Make German an installed language of the test site, so that the plugin's own German strings are used.
     *
     * Moodle uses a plugin's lang/de only when the language pack de is installed. The CI site has none; a minimal
     * langconfig in the language directory installs it (core strings fall back to English, the plugin's are German).
     * A site that has the pack already is left as it is.
     *
     * @Given /^the German language is installed$/
     * @return void
     */
    public function the_german_language_is_installed(): void {
        global $CFG;

        if (get_string_manager()->translation_exists('de', false)) {
            return;
        }
        $dir = $CFG->langotherroot . '/de';
        check_dir_exists($dir);
        $config = "<?php\n"
            . "\$string['thislanguage'] = 'Deutsch';\n"
            . "\$string['thislanguageint'] = 'German';\n"
            . "\$string['parentlanguage'] = '';\n"
            . "\$string['locale'] = 'de_DE.UTF-8';\n"
            . "\$string['localewin'] = 'German_Germany.1252';\n"
            . "\$string['decsep'] = ',';\n"
            . "\$string['thousandssep'] = '.';\n"
            . "\$string['alphabet'] = 'A,B,C,D,E,F,G,H,I,J,K,L,M,N,O,P,Q,R,S,T,U,V,W,X,Y,Z';\n";
        file_put_contents($dir . '/langconfig.php', $config);
        get_string_manager()->reset_caches();
    }
}
