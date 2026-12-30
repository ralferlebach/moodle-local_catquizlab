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
 * Tests for what the history and the log of a run say to their reader.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\run_log;
use local_catquizlab\local\stored_text;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\stored_text::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\reason_catalog::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_log::class)]
/**
 * A run's page in English showed sentences in German and bare codes (CLARA, 29.12.2026): what background tasks had
 * stored in their own language, and codes nobody had words for.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\stored_text
 * @covers     \local_catquizlab\local\reason_catalog
 * @covers     \local_catquizlab\local\run_log
 */
final class stored_text_test extends \advanced_testcase {
    /**
     * German as an installed language: Moodle reads a plugin's German only where the site has the language.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        make_writable_directory($CFG->langotherroot . '/de');
        file_put_contents($CFG->langotherroot . '/de/langconfig.php', "<?php\n\$string['thislanguage'] = 'Deutsch';\n");
        get_string_manager(true);
    }

    /**
     * The site as it was.
     *
     * @return void
     */
    protected function tearDown(): void {
        global $CFG;

        force_current_language('');
        remove_dir($CFG->langotherroot . '/de');
        get_string_manager(true);
        parent::tearDown();
    }

    /**
     * The sentences of the page the problem was reported with, for a reader in English and one in German.
     *
     * @return void
     */
    public function test_the_reported_sentences(): void {
        $this->setTimezone('UTC');
        $at = userdate(strtotime('2026-12-11T06:05:27+00:00'));
        $sentences = [
            '[submit:connect_failed] abgeglichen: stored — Usage 29335 Slot 92, vorher 91 beantwortet; Server inprogress, '
                . '92 beantwortet, 92 vorgelegt'
                => 'reconciled: the answer was stored — usage 29335 slot 92, 91 answered before; server in progress, '
                . '92 answered, 92 presented',
            'failed; neuer Versuch nach 190 s (Wartezeit 60 s + Streuung 130 s), um 2026-12-11T06:05:27+00:00'
                => 'failed; retry after 190 s (backoff 60 s + spread 130 s), at ' . $at,
            'failed; keine Versuche mehr nach 3' => 'failed; no tries left after 3',
            'bound: usage 29335, 0 answered, 1 presented' => 'bound: usage 29335, 0 answered, 1 presented',
            'engine person parameters after the stored trace: done' => 'engine person parameters after the stored trace: removed',
            'engine person parameters after the stored trace: deferred:claim-lock-busy'
                => 'engine person parameters after the stored trace: put off: sittings were just being handed out',
        ];
        foreach ($sentences as $stored => $english) {
            $this->assertSame($english, stored_text::say($stored));
        }

        force_current_language('de');
        $this->assertSame(
            'bestätigt: Fragennutzung 29344, 78 beantwortet, 79 vorgelegt',
            stored_text::say('confirmed: usage 29344, 78 answered, 79 presented')
        );
        $this->assertStringStartsWith(
            'fehlgeschlagen; neuer Versuch nach 341 s',
            stored_text::say('failed; retry after 341 s (backoff 60 s + spread 281 s), at 2026-12-11T06:07:18+00:00')
        );
        $this->assertStringContainsString('Sitzung verloren', stored_text::say('[submit:cdp_timeout] reconciled: storedlate — '
            . 'usage 1 slot 2, 1 answered before; server inprogress, 2 answered, 3 presented; session lost, signed in again'));
        $this->assertStringContainsString('Reservierung abgelaufen (', stored_text::say('lease_expired (worker w-1; '
            . 'engine attempt inprogress, 3 answered, 4 presented); retry after 5 s (backoff 4 s + spread 1 s), at now'));
    }

    /**
     * Every sentence of the history, stored in either language, is said in the other with its values.
     *
     * @return void
     */
    public function test_every_sentence_is_known_in_both_languages(): void {
        $manager = get_string_manager();
        $count = 0;
        foreach (array_keys($manager->load_component_strings('local_catquizlab', 'en')) as $key) {
            if (strpos($key, 'history:') !== 0 || $key === 'history:sessionlost') {
                continue;
            }
            preg_match_all('/\{\$a(?:->([a-z]+))?\}/', $manager->load_component_strings('local_catquizlab', 'en')[$key], $names);
            $a = null;
            foreach ($names[1] as $i => $name) {
                if ($name === '') {
                    $a = 'X' . $i;
                } else {
                    $a = $a ?? new \stdClass();
                    $a->$name = 'X' . $i;
                }
            }
            foreach (['de' => 'en', 'en' => 'de'] as $stored => $reader) {
                force_current_language($reader);
                $this->assertSame(
                    $manager->get_string($key, 'local_catquizlab', $a, $reader),
                    stored_text::say($manager->get_string($key, 'local_catquizlab', $a, $stored)),
                    $key
                );
            }
            $count++;
        }
        $this->assertGreaterThan(40, $count);
        $this->assertSame(
            'auf Entwurf zurückgesetzt',
            $manager->get_string('history:resettodraft', 'local_catquizlab', null, 'de')
        );
    }

    /**
     * A worker's own report, and what somebody wrote, stay word for word.
     *
     * @return void
     */
    public function test_what_others_wrote_is_left_alone(): void {
        $report = 'No expected state (question, finish page or error page) within 30000 ms after continue attempt; url=x';
        $this->assertSame($report, stored_text::say($report));
        $this->assertSame('', stored_text::say(''));
        $this->assertStringEndsWith('Why: done', stored_text::say(
            get_string('history:decided_keep', 'local_catquizlab', (object) ['note' => 'done'])
        ));
    }

    /**
     * Every code the history keeps with a line has words in both languages.
     *
     * @return void
     */
    public function test_every_code_of_the_history_has_words(): void {
        $refusals = (new \ReflectionClass(\local_catquizlab\local\engine_identity::class))->getConstants();
        $hygiene = (new \ReflectionClass(\local_catquizlab\local\engine_hygiene::class))->getConstants();
        $fences = (new \ReflectionClass(\local_catquizlab\local\lease_fence::class))->getConstants();
        $codes = array_merge(
            array_filter($refusals, static fn($v) => is_string($v) && preg_match('/^[a-z]+(-[a-z]+)+$/', $v)),
            array_map(static fn($v) => 'hygiene_' . $v, array_filter($hygiene, static fn($v) => is_string($v)
                && preg_match('/^[a-z-]+$/', $v))),
            ['hygiene_kept_initialising', 'hygiene_kept_not-played', 'hygiene_gone', 'hygiene_generation', 'hygiene_state',
                'hygiene_notfailed', 'hygiene_young', 'hygiene_busy', 'hygiene_questions'],
            ['done', 'deferred:claim-lock-busy', 'deferred:account-sitting-open', 'blocked:no-account', 'blocked:no-scope',
                'blocked:no-engine', 'blocked:params-remain', 'artefact:not-written'],
            array_values(\local_catquizlab\local\sitting_recovery::CODES),
            array_values(\local_catquizlab\local\resume_integrity::MARKS),
            ['bind_fenced', 'report_fenced', 'recovery_restart', 'worker_gone', 'late-report', 'reconcile-cli',
                'reconcile-sweep', 'reconcile-before-hold:submit_unexpected_',
                \local_catquizlab\local\global_control::REASON, \local_catquizlab\local\experiment_stop::REASON,
                \local_catquizlab\local\experiment_resume::REASON, \local_catquizlab\local\experiment_continue::REASON,
                \local_catquizlab\local\completion_contract::HOST_TIMEOUT,
                \local_catquizlab\local\completion_contract::ENGINE_ERROR,
                \local_catquizlab\local\completion_contract::CLOSED_BY_SOMEBODY],
            reason_catalog::OUTCOMES,
            reason_catalog::FAILURES
        );
        foreach (['en', 'de'] as $language) {
            force_current_language($language);
            foreach (array_unique($codes) as $code) {
                $label = reason_catalog::label($code);
                $this->assertDoesNotMatchRegularExpression('/^[a-z0-9_:-]+$/', $label, "{$language}: {$code}");
                $this->assertStringNotContainsString($code, $code === 'done' ? '' : $label, "{$language}: {$code}");
            }
            foreach (array_filter($fences, static fn($v) => is_string($v) && $v !== '') as $code) {
                $this->assertNotSame($code, stored_text::value($code), "{$language}: {$code}");
            }
        }
        $this->assertSame('something_new', reason_catalog::label('something_new'), 'unknown: shown, not hidden');
    }

    /**
     * The run's log: status changes, steps and their causes in words; reasons stored in the language of a task.
     *
     * @return void
     */
    public function test_the_log_of_a_run_in_words(): void {
        $runid = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_run()->id;
        $details = [
            [['from' => 'aggregating', 'to' => 'finished', 'why' => 'aggregated'],
                'Aggregating results → Finished: results computed'],
            [['from' => 'running', 'to' => 'aggregating', 'why' => 'all_sittings_done'],
                'Running → Aggregating results: every sitting is done'],
            [['from' => 'scheduled', 'to' => 'failed', 'why' => 'failed: stage:test (test-not-created)'],
                'Scheduled → Failed: setup failed: Step "test activity" did not complete: the test activity was not created'],
            [['reason' => 'stage:container (experiment-section-busy)'],
                'Step "course section" did not complete: another run is adding its section or activity to the course right now'],
            [['why' => 'wird gerade von anderswo eingerichtet'], 'why: wird gerade von anderswo eingerichtet'],
            [['why' => get_string_manager()->get_string('reasontext:already_set_up', 'local_catquizlab', null, 'de')],
                'why: already set up'],
            [['resume' => 'refused', 'released' => 3, 'share' => 0.25], 'continue: refused, released: 3, share: 0.25'],
            [['why' => 'circuit_breaker:http_error'], 'why: Paused by the circuit breaker: Transport: HTTP error'],
        ];
        foreach ($details as [$detail, $said]) {
            run_log::record($runid, run_log::STATUS_CHANGED, $detail);
            $entries = run_log::entries($runid);
            $this->assertSame($said, end($entries)['summary']);
        }
        foreach (\local_catquizlab\local\run_orchestrator::plan_stages() as $stage) {
            $this->assertTrue(get_string_manager()->string_exists('stage:' . $stage, 'local_catquizlab'), $stage);
        }
        $this->assertSame('elsewhere', run_log::stage_label('elsewhere'));
    }

    /**
     * What the history of a sitting hands to a page: the record as stored, and its text for the reader.
     *
     * @return void
     */
    public function test_a_sitting_keeps_its_record_and_is_read_in_words(): void {
        global $DB;

        $person = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_person();
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $person->runid,
            'personid' => $person->id, 'status' => 0, 'timecreated' => 1, 'timemodified' => 1]);
        attempt_history::record($sitting, attempt_history::ABANDONED, ['detail' => 'failed; keine Versuche mehr nach 3']);

        $entry = attempt_history::of_attempt($sitting)[0];
        $this->assertSame('failed; keine Versuche mehr nach 3', $entry['detail']);
        $this->assertSame('failed; no tries left after 3', $entry['text']);
    }
}
