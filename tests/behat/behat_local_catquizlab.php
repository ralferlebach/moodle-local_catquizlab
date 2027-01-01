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
                        'finaltheta' => 0.1 * $i, 'finalse' => 0.34, 'finalsesource' => 'engine-root', 'items' => range(1, 15),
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
                'finaltheta' => 0.2, 'finalse' => 1 / sqrt($information),
                    'finalsesource' => 'engine-root', 'information' => $information,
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
     * A site that has the pack already is left as it is. Every call empties the string caches, the runner's and the site's.
     *
     * @Given /^the German language is installed$/
     * @return void
     */
    public function the_german_language_is_installed(): void {
        global $CFG;

        // The file itself decides, not translation_exists(): the runner's string manager lives across scenarios and
        // remembers a German the dataroot reset after the previous scenario has removed again. And the runner's user
        // field definitions keep the languages of the first user made in it; from Moodle 5 on a new user's language is
        // cleaned against them, so a German user would become an English one: they are read again too.
        $dir = $CFG->langotherroot . '/de';
        if (is_readable($dir . '/langconfig.php')) {
            get_string_manager()->reset_caches();
            \core_user::reset_caches();
            return;
        }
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
        \core_user::reset_caches();
    }
    /** @var string What the last direct request answered: its status and the start of its page. */
    protected static $lastdirect = '';

    /**
     * Send a global control action straight to the page, as a script or a forged form would (#194 DoD03): a POST from
     * the logged-in browser, with or without its session key — not through the page's buttons.
     *
     * @When /^I send the global control action "(pause|stop|resume)" (with the|without the|with a wrong) sesskey$/
     * @param string $action pause, stop or resume.
     * @param string $with "with the", "without the" or "with a wrong".
     * @return void
     */
    public function i_send_the_global_control_action(string $action, string $with): void {
        $body = 'action=global' . $action . '&confirm=1&reason=behat-direct';
        $script = 'return (function() {'
            . 'var x = new XMLHttpRequest();'
            . 'x.open("POST", M.cfg.wwwroot + "/local/catquizlab/runs.php", false);'
            . 'x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");'
            . 'x.send(' . json_encode($body) . self::sesskey_part($with) . ');'
            . self::ANSWER_TEXT
            . '})();';
        self::$lastdirect = (string) $this->getSession()->evaluateScript($script);
    }

    /**
     * The script's last statement for a direct request: its status and the text of the page's main region. Moodle 5
     * pages carry far more navigation markup than Moodle 4.5; a cut of the raw HTML ended before the error message
     * (CI 16.12.2026: "Not refused for the session key" on 5.2 and 5.3), so the answer is read as a document.
     */
    protected const ANSWER_TEXT = 'var d = new DOMParser().parseFromString(x.responseText, "text/html");'
        . 'var m = d.querySelector("#region-main") || d.querySelector("[role=main]") || d.body;'
        . 'return x.status + "|" + (m ? m.textContent : x.responseText);';

    /**
     * The session key part of a direct request's body: the browser's, none, or a forged one.
     *
     * @param string $with "with the", "without the" or "with a wrong".
     * @return string JavaScript to append to the body.
     */
    protected static function sesskey_part(string $with): string {
        if ($with === 'with the') {
            return ' + "&sesskey=" + M.cfg.sesskey';
        }

        return $with === 'with a wrong' ? ' + "&sesskey=forged0000"' : '';
    }

    /**
     * The last direct request was refused, and why: the session key or the capability (#194 DoD03).
     *
     * @Then /^the last direct request should have been refused for (?P<why_string>the session key|the missing capability)$/
     * @param string $why What refused it.
     * @return void
     * @throws \coding_exception If it was not refused so.
     */
    public function the_last_direct_request_should_have_been_refused(string $why): void {
        // Without the key Moodle says the parameter is missing; with a wrong one, that the session timed out.
        $expected = $why === 'the session key'
            ? [get_string('invalidsesskey', 'error'), get_string('missingparam', 'error', 'sesskey')]
            : [get_string('nopermissions', 'error', '')];
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(self::$lastdirect), ENT_QUOTES));
        $found = false;
        foreach ($expected as $message) {
            $found = $found || strpos($text, trim(preg_replace('/\s+/', ' ', substr($message, 0, 40)))) !== false;
        }
        if (!$found) {
            $at = strpos($text, 'Log o');
            throw new \coding_exception('Not refused for ' . $why . ': ' . substr($text, $at === false ? 0 : $at, 900));
        }
    }

    /**
     * The global control's state, read from the server (#194).
     *
     * @Then /^all execution should be (?P<mode_string>running|paused|stopped)$/
     * @param string $mode running, paused or stopped.
     * @return void
     * @throws \coding_exception If it is another.
     */
    public function all_execution_should_be(string $mode): void {
        $modes = ['running' => \local_catquizlab\local\global_control::RUNNING,
            'paused' => \local_catquizlab\local\global_control::PAUSED,
            'stopped' => \local_catquizlab\local\global_control::STOPPED];
        $actual = \local_catquizlab\local\global_control::mode();
        if ($actual !== $modes[$mode]) {
            throw new \coding_exception('All execution is ' . $actual . ', not ' . $mode . '.');
        }
    }

    /**
     * Open the Continue of an experiment through its button on the experiment's progress page (#182, #186): the page's
     * own POST with the browser's session key.
     *
     * @When /^I open the continue of "(?P<name_string>(?:[^"]|\\")*)"$/
     * @param string $name The experiment.
     * @return void
     */
    public function i_open_the_continue_of(string $name): void {
        global $DB;

        $id = (int) $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name], MUST_EXIST);
        $this->execute('behat_general::i_visit', [(new \moodle_url('/local/catquizlab/runs.php', [
            'experimentid' => $id,
        ]))->out_as_local_url(false)]);
        $this->execute('behat_general::i_click_on', ["[data-action='catquizlab-continueexperiment']", 'css_element']);
    }

    /**
     * Send the Continue of an experiment straight to the page (#186 DoD04): a POST from the logged-in browser, with or
     * without its session key, confirmed — as a forged form would, not through the page's button.
     *
     * @When /^I send the continue of "(?P<name_string>(?:[^"]|\\")*)" (with the|without the|with a wrong) sesskey$/
     * @param string $name The experiment.
     * @param string $with "with the", "without the" or "with a wrong".
     * @return void
     */
    public function i_send_the_continue_of(string $name, string $with): void {
        global $DB;

        $id = (int) $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name], MUST_EXIST);
        $body = 'action=continueexperiment&confirm=1&experimentid=' . $id;
        $script = 'return (function() {'
            . 'var x = new XMLHttpRequest();'
            . 'x.open("POST", M.cfg.wwwroot + "/local/catquizlab/runs.php", false);'
            . 'x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");'
            . 'x.send(' . json_encode($body) . self::sesskey_part($with) . ');'
            . self::ANSWER_TEXT
            . '})();';
        self::$lastdirect = (string) $this->getSession()->evaluateScript($script);
    }

    /**
     * A batch start of experiments sent directly — the confirmation's POST, not through its form — with the session key,
     * without it or with a wrong one (#195 AK05/DoD01: a forged start changes nothing).
     *
     * @When /^I send the batch start of "(?P<names_string>(?:[^"]|\\")*)" (with the|without the|with a wrong) sesskey$/
     * @param string $names The experiments, comma-separated, in order.
     * @param string $with "with the", "without the" or "with a wrong".
     * @return void
     */
    public function i_send_the_batch_start_of(string $names, string $with): void {
        global $DB;

        $body = 'confirm=1';
        foreach (array_map('trim', explode(',', $names)) as $name) {
            $body .= '&ids%5B%5D=' . (int) $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name], MUST_EXIST);
        }
        $script = 'return (function() {'
            . 'var x = new XMLHttpRequest();'
            . 'x.open("POST", M.cfg.wwwroot + "/local/catquizlab/batch.php", false);'
            . 'x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");'
            . 'x.send(' . json_encode($body) . self::sesskey_part($with) . ');'
            . self::ANSWER_TEXT
            . '})();';
        self::$lastdirect = (string) $this->getSession()->evaluateScript($script);
    }

    /**
     * How many experiments have this name (#195: a forged import stores nothing).
     *
     * @Then /^there should be (?P<count_number>\d+) experiments? named "(?P<name_string>(?:[^"]|\\")*)"$/
     * @param int $count The count.
     * @param string $name The name.
     * @return void
     * @throws \coding_exception If another.
     */
    public function there_should_be_experiments_named(int $count, string $name): void {
        global $DB;

        $actual = $DB->count_records('local_catquizlab_experiment', ['name' => $name]);
        if ($actual !== $count) {
            throw new \coding_exception($actual . ' experiment(s) named "' . $name . '", not ' . $count . '.');
        }
    }

    /**
     * An archive import sent directly — the store step's POST — with the session key, without it or with a wrong one
     * (#195 AK05/DoD01). Nothing is uploaded: a request that passes the session key fails on its missing draft area.
     *
     * @When /^I send an archive import (with the|without the|with a wrong) sesskey$/
     * @param string $with "with the", "without the" or "with a wrong".
     * @return void
     */
    public function i_send_an_archive_import(string $with): void {
        $body = 'action=storearchive&draftitemid=1&token=forged&entry%5Bstudy%2Falpha.json%5D=new';
        $script = 'return (function() {'
            . 'var x = new XMLHttpRequest();'
            . 'x.open("POST", M.cfg.wwwroot + "/local/catquizlab/import.php", false);'
            . 'x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");'
            . 'x.send(' . json_encode($body) . self::sesskey_part($with) . ');'
            . self::ANSWER_TEXT
            . '})();';
        self::$lastdirect = (string) $this->getSession()->evaluateScript($script);
    }

    /**
     * What the page answered to the last direct request says this (#186 DoD04).
     *
     * @Then /^the last direct request should say "(?P<text_string>(?:[^"]|\\")*)"$/
     * @param string $text The text.
     * @return void
     * @throws \coding_exception If it does not.
     */
    public function the_last_direct_request_should_say(string $text): void {
        $page = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(self::$lastdirect), ENT_QUOTES));
        if (strpos($page, $text) === false) {
            throw new \coding_exception('The answer does not say "' . $text . '": ' . substr($page, 0, 400));
        }
    }
    /**
     * Pause the first run of an experiment on its own (a person's pause), so that a Continue has something to take back
     * (#186 AK01: a run paused by a person goes on with the Continue).
     *
     * @Given /^the first run of "(?P<name_string>(?:[^"]|\\")*)" is paused on its own$/
     * @param string $name The experiment.
     * @return void
     */
    public function the_first_run_is_paused_on_its_own(string $name): void {
        global $DB;

        $id = (int) $DB->get_field('local_catquizlab_experiment', 'id', ['name' => $name], MUST_EXIST);
        $runid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$id]);
        \local_catquizlab\local\run_lifecycle::set_paused($runid, true, 'behat');
    }
}
